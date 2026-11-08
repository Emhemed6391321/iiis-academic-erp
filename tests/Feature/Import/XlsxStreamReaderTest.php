<?php

namespace Tests\Feature\Import;

use App\Services\Import\SpoolFile;
use App\Services\Import\XlsxStreamReader;
use Tests\Support\BuildsXlsx;
use Tests\TestCase;

/** T008: streaming xlsx/CSV reader that writes a normalised CSV spool (bounded memory, resumable by byte offset). */
class XlsxStreamReaderTest extends TestCase
{
    use BuildsXlsx;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'imp007_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** @return array<int, array<int, string>> row_no => cells */
    private function spoolRows(SpoolFile $spool): array
    {
        $out = [];
        foreach ($spool->rows() as $row) {
            $out[$row['row']] = $row['cells'];
        }

        return $out;
    }

    private function read(string $xlsx): array
    {
        $spool = new SpoolFile($this->dir . DIRECTORY_SEPARATOR . 'spool_' . bin2hex(random_bytes(3)) . '.csv');
        $result = (new XlsxStreamReader())->toSpool($xlsx, $spool);

        return [$result, $spool];
    }

    public function test_a_large_workbook_streams_to_the_spool_within_64_mb(): void
    {
        $names = array_map(fn ($i) => 'اسم' . $i, range(1, 200));
        $gen = (function () use ($names) {
            yield ['الاسم', 'الرقم', 'الدرجة', 'المقرر', 'ملاحظة', 'العام'];
            for ($i = 1; $i <= 40000; $i++) {
                yield [$names[$i % 200], 100000 + $i, $i % 100, $names[($i * 7) % 200], ['i' => 'x' . ($i % 50)], 2018];
            }
        })();
        $file = $this->makeXlsx($this->dir . DIRECTORY_SEPARATOR . 'big.xlsx', $gen);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $base = memory_get_usage();

        [$result, $spool] = $this->read($file);

        $this->assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $base);
        $this->assertSame(40001, $result->rows);
        $count = 0;
        $last = null;
        foreach ($spool->rows() as $row) {
            $count++;
            $last = $row;
        }
        $this->assertSame(40001, $count);
        $this->assertSame(40001, $last['row']);
        $this->assertSame('140000', $last['cells'][1]);
    }

    public function test_shared_strings_numbers_and_inline_strings_come_out_as_text(): void
    {
        $file = $this->makeXlsx($this->dir . '/a.xlsx', [
            ['name', 'n', 'inline'],
            ['أحمد', 12, ['i' => 'مضمّن']],
            ['أحمد', 3.5, 'علي'],
        ]);
        [, $spool] = $this->read($file);

        $this->assertSame([1 => ['name', 'n', 'inline'], 2 => ['أحمد', '12', 'مضمّن'], 3 => ['أحمد', '3.5', 'علي']], $this->spoolRows($spool));
    }

    public function test_dates_follow_the_1900_and_1904_systems(): void
    {
        $f1900 = $this->makeXlsx($this->dir . '/d1900.xlsx', [['birth'], [['d' => 43831]]]);
        $f1904 = $this->makeXlsx($this->dir . '/d1904.xlsx', [['birth'], [['d' => 42369]]], true);

        $this->assertSame('2020-01-01', $this->spoolRows($this->read($f1900)[1])[2][0]);
        $this->assertSame('2020-01-01', $this->spoolRows($this->read($f1904)[1])[2][0]);
    }

    public function test_long_numbers_stay_text_and_scientific_notation_is_flagged(): void
    {
        $file = $this->makeXlsx($this->dir . '/n.xlsx', [
            ['nid', 'x'],
            [['n' => '218012345678'], 'ok'],
            [['n' => '2.18012345678E+11'], '1.5E+10'],
        ]);
        [$result, $spool] = $this->read($file);
        $rows = $this->spoolRows($spool);

        $this->assertSame('218012345678', $rows[2][0]);
        $codes = collect($result->flags)->map(fn ($f) => [$f['row'], $f['column'], $f['code']])->all();
        $this->assertContains([3, 0, 'E_SCI_NOTATION'], $codes);
        $this->assertContains([3, 1, 'E_SCI_NOTATION'], $codes);
        $this->assertCount(2, $codes, 'plain long numbers are not flagged');
    }

    public function test_arabic_digits_and_invisible_characters_are_normalised(): void
    {
        $file = $this->makeXlsx($this->dir . '/z.xlsx', [
            ['a', 'b', 'c'],
            ['٢٠١٨', "أحمد\u{200B}", "  ۱۲\u{00A0}٣  "],
        ]);
        $row = $this->spoolRows($this->read($file)[1])[2];

        $this->assertSame(['2018', 'أحمد', '12 3'], $row);
    }

    public function test_empty_rows_are_skipped_and_original_row_numbers_are_kept(): void
    {
        $file = $this->makeXlsx($this->dir . '/e.xlsx', [['h'], null, ['x'], ['', null], ['y']]);
        [$result, $spool] = $this->read($file);

        $this->assertSame([1 => ['h'], 3 => ['x'], 5 => ['y']], $this->spoolRows($spool));
        $this->assertSame(3, $result->rows);
    }

    public function test_the_spool_resumes_from_a_byte_offset(): void
    {
        $rows = [['h']];
        for ($i = 1; $i <= 10; $i++) {
            $rows[] = ["سطر{$i}"];
        }
        [, $spool] = $this->read($this->makeXlsx($this->dir . '/r.xlsx', $rows));

        $offset = 0;
        $seen = [];
        foreach ($spool->rows() as $next => $row) {
            $seen[] = $row['row'];
            $offset = $next;
            if ($row['row'] === 4) {
                break;
            }
        }
        $this->assertSame([1, 2, 3, 4], $seen);

        $rest = [];
        foreach ($spool->rows($offset) as $row) {
            $rest[] = $row['row'];
        }
        $this->assertSame(range(5, 11), $rest);
        $this->assertSame([], iterator_to_array($spool->rows($spool->size()), false));
    }

    public function test_a_utf8_csv_with_the_same_headers_is_accepted(): void
    {
        $csv = $this->dir . '/c.csv';
        file_put_contents($csv, "\xEF\xBB\xBFالاسم,الرقم\r\nأحمد,٢٠١٨\r\n\r\nعلي,\"1,5\"\r\n");
        [$result, $spool] = $this->read($csv);

        $this->assertSame([1 => ['الاسم', 'الرقم'], 2 => ['أحمد', '2018'], 4 => ['علي', '1,5']], $this->spoolRows($spool));
        $this->assertSame(3, $result->rows);
    }
}
