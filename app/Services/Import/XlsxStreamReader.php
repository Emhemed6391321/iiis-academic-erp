<?php

namespace App\Services\Import;

use InvalidArgumentException;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Streams an .xlsx (ZipArchive + XMLReader, never the whole sheet in memory) or a UTF-8 CSV into a SpoolFile.
 *
 * Every cell leaves as text, normalised the same way for both formats: Arabic-Indic digits become ASCII, zero-width and
 * direction marks disappear, no-break spaces become spaces, ends are trimmed. Numbers keep the exact text Excel stored
 * (a 12-digit national id is never turned into a float); numeric dates become Y-m-d for the 1900 and 1904 systems.
 * A number written in scientific notation has already lost digits, so it is FLAGGED (E_SCI_NOTATION), not repaired.
 * Empty rows are skipped; the original row number travels with every spooled row.
 */
class XlsxStreamReader
{
    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** More shared strings than this move to a temporary SQLite file instead of PHP memory. */
    private const SHARED_STRING_CAP = 200000;

    private const DIGITS = ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9'];

    public function __construct(private readonly int $sharedStringCap = self::SHARED_STRING_CAP) {}

    public function toSpool(string $source, SpoolFile $spool): ReadResult
    {
        if (! is_file($source)) {
            throw new InvalidArgumentException("ملف الاستيراد غير موجود: {$source}");
        }
        $result = match (strtolower(pathinfo($source, PATHINFO_EXTENSION))) {
            'xlsx' => $this->readXlsx($source, $spool),
            'csv' => $this->readCsv($source, $spool),
            default => throw new InvalidArgumentException('صيغة ملف الاستيراد غير مدعومة: المسموح xlsx أو csv.'),
        };
        $spool->close();

        return $result;
    }

    /**
     * A cheap upper estimate of the number of sheet rows BEFORE any conversion: the last row of the first sheet's
     * <dimension> for an xlsx (no cell is read), the number of lines for a CSV. Null when it cannot be told.
     */
    public function estimateRows(string $source): ?int
    {
        if (! is_file($source)) {
            return null;
        }
        if (strtolower(pathinfo($source, PATHINFO_EXTENSION)) === 'csv') {
            $h = fopen($source, 'rb');
            $lines = 0;
            $last = "\n";
            while (! feof($h)) {
                $block = fread($h, 1048576);
                if ($block === '' || $block === false) {
                    break;
                }
                $lines += substr_count($block, "\n");
                $last = substr($block, -1);
            }
            fclose($h);

            return $lines + ($last === "\n" ? 0 : 1);
        }
        try {
            $zip = new ZipArchive();
            if ($zip->open($source) !== true) {
                return null;
            }
            $names = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $names[$zip->getNameIndex($i)] = true;
            }
            $zip->close();
            [$entry] = $this->locateFirstSheet($source, $names);
            $x = $this->open($source, $entry);
            $rows = null;
            while ($x->read()) {
                if ($x->nodeType === XMLReader::ELEMENT && $x->localName === 'dimension') {
                    if (preg_match('/(\d+)$/', (string) $x->getAttribute('ref'), $m) === 1) {
                        $rows = (int) $m[1];
                    }
                    break;
                }
                if ($x->nodeType === XMLReader::ELEMENT && $x->localName === 'sheetData') {
                    break;
                }
            }
            $x->close();
            if ($rows === null) { // no <dimension> element: count the row tags, a plain scan with no XML parsing
                $zip = new ZipArchive();
                $zip->open($source);
                $stream = $zip->getStream($entry);
                $rows = 0;
                $carry = '';
                while ($stream !== false && ! feof($stream)) {
                    $block = $carry . (string) fread($stream, 1048576);
                    $rows += preg_match_all('/<row[\s>]/', $block);
                    $carry = substr($block, -4); // shorter than the 5-char tag, so no tag is counted twice
                    $block = null;
                }
                if (is_resource($stream)) {
                    fclose($stream);
                }
                $zip->close();
            }

            return $rows;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Normalisation shared by every cell of both formats. */
    public static function clean(string $value): string
    {
        if ($value === '') {
            return '';
        }
        if (! mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'Windows-1256');
        }
        $value = strtr($value, self::DIGITS);
        $value = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}\x{FEFF}]/u', '', $value) ?? $value;
        $value = preg_replace('/[\x{00A0}\x{2007}\x{202F}]/u', ' ', $value) ?? $value;

        return trim($value);
    }

    public static function isScientific(string $value): bool
    {
        return preg_match('/^[+-]?\d+(\.\d+)?[eE][+-]?\d+$/', $value) === 1;
    }

    // ---- CSV -------------------------------------------------------------------------------------------------

    private function readCsv(string $path, SpoolFile $spool): ReadResult
    {
        $result = new ReadResult();
        $h = fopen($path, 'rb');
        if ($h === false) {
            throw new RuntimeException('تعذّرت قراءة ملف CSV.');
        }
        if (fread($h, 3) !== "\xEF\xBB\xBF") {
            rewind($h);
        }
        $rowNo = 0;
        while (($line = fgetcsv($h, null, ',', '"', '')) !== false) {
            $rowNo++;
            $this->emit($spool, $result, $rowNo, array_map(static fn ($v) => (string) $v, $line));
        }
        fclose($h);

        return $result;
    }

    // ---- XLSX ------------------------------------------------------------------------------------------------

    private function readXlsx(string $path, SpoolFile $spool): ReadResult
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('الملف ليس مصنّف xlsx صالحاً.');
        }
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[$zip->getNameIndex($i)] = true;
        }
        $zip->close();

        [$sheetEntry, $date1904] = $this->locateFirstSheet($path, $names);
        $dateStyles = isset($names['xl/styles.xml']) ? $this->dateStyles($path) : [];
        $strings = isset($names['xl/sharedStrings.xml']) ? $this->loadSharedStrings($path) : null;

        try {
            return $this->streamSheet($path, $sheetEntry, $strings, $dateStyles, $date1904, $spool);
        } finally {
            $strings?->dispose();
        }
    }

    /** @return array{0: string, 1: bool} sheet entry name, date1904 flag */
    private function locateFirstSheet(string $path, array $names): array
    {
        $date1904 = false;
        $rid = null;
        if (isset($names['xl/workbook.xml'])) {
            $x = $this->open($path, 'xl/workbook.xml');
            while ($x->read()) {
                if ($x->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }
                if ($x->localName === 'workbookPr') {
                    $date1904 = in_array(strtolower((string) $x->getAttribute('date1904')), ['1', 'true'], true);
                } elseif ($x->localName === 'sheet' && $rid === null) {
                    $rid = $x->getAttributeNs('id', self::NS_REL);
                }
            }
            $x->close();
        }
        $entry = 'xl/worksheets/sheet1.xml';
        if ($rid !== null && isset($names['xl/_rels/workbook.xml.rels'])) {
            $x = $this->open($path, 'xl/_rels/workbook.xml.rels');
            while ($x->read()) {
                if ($x->nodeType === XMLReader::ELEMENT && $x->localName === 'Relationship' && $x->getAttribute('Id') === $rid) {
                    $target = (string) $x->getAttribute('Target');
                    $entry = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target;
                    break;
                }
            }
            $x->close();
        }
        if (! isset($names[$entry])) {
            throw new RuntimeException('لم يُعثر على ورقة البيانات الأولى في المصنّف.');
        }

        return [$entry, $date1904];
    }

    /** @return array<int, bool> cellXfs index => is a date format */
    private function dateStyles(string $path): array
    {
        $custom = [];
        $xfs = [];
        $x = $this->open($path, 'xl/styles.xml');
        $inXfs = false;
        while ($x->read()) {
            if ($x->nodeType === XMLReader::ELEMENT && $x->localName === 'numFmt') {
                $custom[(int) $x->getAttribute('numFmtId')] = (string) $x->getAttribute('formatCode');
            } elseif ($x->nodeType === XMLReader::ELEMENT && $x->localName === 'cellXfs') {
                $inXfs = true;
            } elseif ($x->nodeType === XMLReader::END_ELEMENT && $x->localName === 'cellXfs') {
                $inXfs = false;
            } elseif ($inXfs && $x->nodeType === XMLReader::ELEMENT && $x->localName === 'xf') {
                $xfs[] = (int) $x->getAttribute('numFmtId');
            }
        }
        $x->close();

        $out = [];
        foreach ($xfs as $index => $id) {
            $out[$index] = $this->isDateFormat($id, $custom[$id] ?? null);
        }

        return $out;
    }

    private function isDateFormat(int $id, ?string $code): bool
    {
        if (($id >= 14 && $id <= 22) || ($id >= 27 && $id <= 36) || ($id >= 45 && $id <= 47) || ($id >= 50 && $id <= 58)) {
            return true;
        }
        if ($code === null) {
            return false;
        }
        $code = preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\./', '', $code) ?? $code;

        return preg_match('/[dmyhs]/i', $code) === 1;
    }

    private function loadSharedStrings(string $path): SharedStrings
    {
        $strings = new SharedStrings($this->sharedStringCap);
        $x = $this->open($path, 'xl/sharedStrings.xml');
        while ($x->read()) {
            if ($x->nodeType === XMLReader::ELEMENT && $x->localName === 'si') {
                $strings->add($this->siText($x));
            }
        }
        $x->close();

        return $strings;
    }

    /** Text of one <si> or <is>: every <t> except phonetic runs (rPh). */
    private function siText(XMLReader $x): string
    {
        if ($x->isEmptyElement) {
            return '';
        }
        $text = '';
        $depth = $x->depth;
        $name = $x->localName; // 'si' (shared string) or 'is' (inline string)
        $skip = 0;
        while ($x->read()) {
            if ($x->nodeType === XMLReader::END_ELEMENT && $x->localName === $name && $x->depth === $depth) {
                break;
            }
            if ($x->localName === 'rPh') {
                $skip += $x->nodeType === XMLReader::ELEMENT ? ($x->isEmptyElement ? 0 : 1) : -1;

                continue;
            }
            if ($skip === 0 && $x->nodeType === XMLReader::ELEMENT && $x->localName === 't' && ! $x->isEmptyElement) {
                $text .= $x->readString();
            }
        }

        return $text;
    }

    /** @param  array<int, bool>  $dateStyles */
    private function streamSheet(string $path, string $entry, ?SharedStrings $strings, array $dateStyles, bool $date1904, SpoolFile $spool): ReadResult
    {
        $result = new ReadResult();
        $x = $this->open($path, $entry);
        $implicitRow = 0;
        while ($x->read()) {
            if ($x->nodeType !== XMLReader::ELEMENT || $x->localName !== 'row') {
                continue;
            }
            $implicitRow++;
            $rowNo = (int) $x->getAttribute('r') ?: $implicitRow;
            $implicitRow = $rowNo;
            if ($x->isEmptyElement) {
                continue;
            }
            $cells = [];
            $next = 0;
            $rowDepth = $x->depth;
            while ($x->read()) {
                if ($x->nodeType === XMLReader::END_ELEMENT && $x->localName === 'row' && $x->depth === $rowDepth) {
                    break;
                }
                if ($x->nodeType !== XMLReader::ELEMENT || $x->localName !== 'c') {
                    continue;
                }
                $col = $this->columnIndex((string) $x->getAttribute('r'), $next);
                $next = $col + 1;
                $type = (string) $x->getAttribute('t');
                $style = $x->getAttribute('s');
                $raw = '';
                $inline = null;
                if (! $x->isEmptyElement) {
                    $cellDepth = $x->depth;
                    while ($x->read()) {
                        if ($x->nodeType === XMLReader::END_ELEMENT && $x->localName === 'c' && $x->depth === $cellDepth) {
                            break;
                        }
                        if ($x->nodeType === XMLReader::ELEMENT && $x->localName === 'v') {
                            $raw = $x->readString();
                        } elseif ($x->nodeType === XMLReader::ELEMENT && $x->localName === 'is') {
                            $inline = $this->siText($x);
                        }
                    }
                }
                $cells[$col] = match (true) {
                    $inline !== null => $inline,
                    $type === 's' => $strings?->get((int) $raw) ?? '',
                    $type === 'b' => $raw === '1' ? '1' : '0',
                    in_array($type, ['str', 'e', 'inlineStr', 'd'], true) => $raw,
                    default => ($style !== null && $style !== '' && ($dateStyles[(int) $style] ?? false) && is_numeric($raw))
                        ? $this->serialToDate((float) $raw, $date1904)
                        : $raw,
                };
            }
            if ($cells !== []) {
                $line = array_fill(0, max(array_keys($cells)) + 1, '');
                foreach ($cells as $i => $v) {
                    $line[$i] = $v;
                }
                $this->emit($spool, $result, $rowNo, $line);
            }
        }
        $x->close();

        return $result;
    }

    // ---- shared ----------------------------------------------------------------------------------------------

    /** @param  array<int, string>  $cells */
    private function emit(SpoolFile $spool, ReadResult $result, int $rowNo, array $cells): void
    {
        $cells = array_map(static fn ($v) => self::clean((string) $v), $cells);
        while ($cells !== [] && end($cells) === '') {
            array_pop($cells);
        }
        if ($cells === []) {
            return;
        }
        foreach ($cells as $i => $v) {
            if ($v !== '' && self::isScientific($v)) {
                $result->flags[] = ['row' => $rowNo, 'column' => $i, 'code' => 'E_SCI_NOTATION', 'value' => $v];
            }
        }
        $spool->append($rowNo, $cells);
        $result->rows++;
        $result->maxColumns = max($result->maxColumns, count($cells));
    }

    private function columnIndex(string $ref, int $fallback): int
    {
        if (preg_match('/^([A-Za-z]+)/', $ref, $m) !== 1) {
            return $fallback;
        }
        $n = 0;
        foreach (str_split(strtoupper($m[1])) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }

    private function serialToDate(float $serial, bool $date1904): string
    {
        $days = (int) floor($serial);
        $seconds = (int) round(($serial - $days) * 86400);
        if ($seconds >= 86400) {
            $days++;
            $seconds = 0;
        }
        if ($date1904) {
            $base = gmmktime(0, 0, 0, 1, 1, 1904);
        } else {
            $base = gmmktime(0, 0, 0, 12, 30, 1899);
            if ($days < 61) {
                $base += 86400; // Excel's phantom 29 Feb 1900: serials below 61 are one day later
            }
        }
        $ts = $base + $days * 86400 + $seconds;

        return $seconds === 0 ? gmdate('Y-m-d', $ts) : gmdate('Y-m-d H:i:s', $ts);
    }

    private function open(string $path, string $entry): XMLReader
    {
        $x = new XMLReader();
        if (! $x->open('zip://' . $path . '#' . $entry, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new RuntimeException("تعذّر فتح الجزء {$entry} من المصنّف.");
        }

        return $x;
    }
}
