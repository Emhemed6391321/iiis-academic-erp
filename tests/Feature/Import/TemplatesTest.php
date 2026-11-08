<?php

namespace Tests\Feature\Import;

use App\Models\Import\ImportCodeMap;
use App\Services\Import\TemplateSpec;
use App\Support\Modules\FeatureSwitch;
use Shuchkin\SimpleXLSX;
use Tests\Support\AcademicTestCase;
use ZipArchive;

/** T021: the three official templates and their live code sheet (contracts/templates.md). */
class TemplatesTest extends AcademicTestCase
{
    private function it()
    {
        FeatureSwitch::set('historical_import', true);

        return $this->userWithRole('hq_it_office');
    }

    /** @return array{xlsx: SimpleXLSX, path: string} */
    private function download(string $type): array
    {
        $response = $this->actingAs($this->it())->get("/api/v1/import/templates/{$type}/download");
        $response->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $response->headers->get('Content-Type'));
        $path = tempnam(sys_get_temp_dir(), 'tpl') . '.xlsx';
        file_put_contents($path, $response->getContent());
        $xlsx = SimpleXLSX::parse($path);
        $this->assertNotFalse($xlsx, SimpleXLSX::parseError());

        return ['xlsx' => $xlsx, 'path' => $path];
    }

    public function test_the_template_list_names_the_three_types_with_their_version(): void
    {
        $r = $this->actingAs($this->it())->getJson('/api/v1/import/templates')->assertOk();
        $this->assertSame(['students', 'enrollments', 'marks'], array_column($r->json('data.items'), 'type'));
        $this->assertSame([1, 1, 1], array_column($r->json('data.items'), 'version'));
    }

    public function test_every_template_has_the_three_sheets_and_the_exact_header_row(): void
    {
        foreach (['students', 'enrollments', 'marks'] as $type) {
            ['xlsx' => $xlsx, 'path' => $path] = $this->download($type);
            $this->assertSame(['البيانات', 'تعليمات', 'الرموز'], $xlsx->sheetNames() ? array_values($xlsx->sheetNames()) : []);
            $this->assertSame(TemplateSpec::headers($type), array_map('trim', $xlsx->rows(0)[0]), $type);
            $this->assertSame(['type' => $type, 'version' => 1], TemplateSpec::probe($path));
            // the version is also printed on the instructions sheet
            $flat = json_encode($xlsx->rows(1), JSON_UNESCAPED_UNICODE);
            $this->assertStringContainsString('إصدار القالب', $flat);
            @unlink($path);
        }
    }

    public function test_the_arabic_description_row_is_hidden_and_long_number_columns_are_text(): void
    {
        ['path' => $path] = $this->download('students');
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $styles = $zip->getFromName('xl/styles.xml');
        $zip->close();
        $this->assertMatchesRegularExpression('/<row r="2" hidden="1"/', $sheet);
        $this->assertStringNotContainsString('hidden="1"', substr($sheet, strpos($sheet, '<row r="1"'), strpos($sheet, '<row r="2"') - strpos($sheet, '<row r="1"')));
        $this->assertStringContainsString('formatCode="@"', $styles, 'a text number format exists for the long-number columns');
        @unlink($path);
    }

    public function test_no_total_or_percentage_column_exists_in_the_marks_template(): void
    {
        foreach (TemplateSpec::headers('marks') as $header) {
            $this->assertDoesNotMatchRegularExpression('/total|percent|sum|average/i', $header);
        }
        $this->assertSame(['coursework_mark', 'exam_mark'], array_values(array_filter(TemplateSpec::headers('marks'), fn ($h) => str_ends_with($h, '_mark') && $h !== 'subject_max_mark')));
    }

    public function test_the_code_sheet_is_live_a_new_branch_code_shows_in_the_next_download(): void
    {
        ['xlsx' => $before, 'path' => $p1] = $this->download('enrollments');
        $this->assertStringNotContainsString('999', json_encode($before->rows(2), JSON_UNESCAPED_UNICODE));
        ImportCodeMap::create(['map_type' => 'branch', 'external_code' => '999', 'target_type' => 'branch', 'target_id' => $this->branchA->id, 'is_active' => true]);

        ['xlsx' => $after, 'path' => $p2] = $this->download('enrollments');
        $rows = $after->rows(2);
        $match = array_values(array_filter($rows, fn ($r) => (string) ($r[1] ?? '') === '999'));
        $this->assertCount(1, $match);
        $this->assertSame($this->branchA->name, $match[0][2]);
        @unlink($p1);
        @unlink($p2);
    }

    public function test_an_unknown_template_type_is_a_404(): void
    {
        $this->actingAs($this->it())->getJson('/api/v1/import/templates/nope/download')->assertNotFound();
    }
}
