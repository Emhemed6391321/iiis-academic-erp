<?php

namespace Tests\Support;

use XMLWriter;
use ZipArchive;

/**
 * Writes a minimal but valid .xlsx without holding the sheet in memory (feature 007 fixtures).
 * Cell specs: scalar string => shared string; int|float => number; ['n' => '1.2E+17'] raw number text;
 * ['d' => 43831] date-styled number; ['i' => 'text'] inline string; null/'' => empty cell.
 */
trait BuildsXlsx
{
    /**
     * @param  iterable<int, array<int, mixed>>  $rows  row index starts at $firstRow, a null row leaves a gap
     */
    protected function makeXlsx(string $path, iterable $rows, bool $date1904 = false, int $firstRow = 1): string
    {
        $dir = dirname($path);
        $sheetTmp = tempnam($dir, 'sheet');
        $strings = [];
        $stringIndex = [];

        $w = new XMLWriter();
        $w->openUri($sheetTmp);
        $w->startDocument('1.0', 'UTF-8');
        $w->startElement('worksheet');
        $w->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $w->startElement('sheetData');
        $r = $firstRow;
        foreach ($rows as $row) {
            if ($row !== null) {
                $w->startElement('row');
                $w->writeAttribute('r', (string) $r);
                foreach (array_values($row) as $c => $spec) {
                    if ($spec === null || $spec === '') {
                        continue;
                    }
                    $ref = $this->colName($c) . $r;
                    $w->startElement('c');
                    $w->writeAttribute('r', $ref);
                    if (is_array($spec) && isset($spec['d'])) {
                        $w->writeAttribute('s', '1');
                        $w->writeElement('v', (string) $spec['d']);
                    } elseif (is_array($spec) && isset($spec['n'])) {
                        $w->writeElement('v', (string) $spec['n']);
                    } elseif (is_array($spec) && isset($spec['i'])) {
                        $w->writeAttribute('t', 'inlineStr');
                        $w->startElement('is');
                        $w->writeElement('t', (string) $spec['i']);
                        $w->endElement();
                    } elseif (is_int($spec) || is_float($spec)) {
                        $w->writeElement('v', (string) $spec);
                    } else {
                        $text = (string) $spec;
                        $stringIndex[$text] ??= array_push($strings, $text) - 1;
                        $w->writeAttribute('t', 's');
                        $w->writeElement('v', (string) $stringIndex[$text]);
                    }
                    $w->endElement();
                }
                $w->endElement();
            }
            $r++;
        }
        $w->endElement();
        $w->endElement();
        $w->endDocument();
        $w->flush();

        $sst = new XMLWriter();
        $sst->openMemory();
        $sst->startDocument('1.0', 'UTF-8');
        $sst->startElement('sst');
        $sst->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        foreach ($strings as $s) {
            $sst->startElement('si');
            $sst->startElement('t');
            $sst->writeAttribute('xml:space', 'preserve');
            $sst->text($s);
            $sst->endElement();
            $sst->endElement();
        }
        $sst->endElement();

        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' . ($date1904 ? '<workbookPr date1904="1"/>' : '<workbookPr/>') . '<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><cellXfs count="2"><xf numFmtId="0"/><xf numFmtId="14" applyNumberFormat="1"/></cellXfs></styleSheet>');
        $zip->addFromString('xl/sharedStrings.xml', $sst->outputMemory());
        $zip->addFile($sheetTmp, 'xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($sheetTmp);

        return $path;
    }

    private function colName(int $index): string
    {
        $name = '';
        for ($i = $index + 1; $i > 0; $i = intdiv($i - 1, 26)) {
            $name = chr(65 + (($i - 1) % 26)) . $name;
        }

        return $name;
    }
}
