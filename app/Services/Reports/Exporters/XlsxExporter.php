<?php

namespace App\Services\Reports\Exporters;

use App\Models\User;
use App\Services\Reports\ReportResult;
use Shuchkin\SimpleXLSXGen;

/**
 * Excel (.xlsx) export of ANY report, built from the same ReportResult as the screen. Layout (contracts/export-format.md): rows 1-5
 * are the title, the filters, the generation time, the executor and the freshness / approval line; one blank row; the table header;
 * the data (real numbers; percentages with two decimals; «لا ينطبق» as text); the totals row. Right-to-left sheet, name <= 31 chars.
 * Notes (tie rule, preliminary, formula) follow the table so they travel with the numbers.
 */
class XlsxExporter
{
    public function build(ReportResult $result, User $user): string
    {
        $rows = [];
        foreach (ReportTable::metaLines($result, $user) as $line) {
            $rows[] = [$line];
        }
        $rows[] = [];
        $rows[] = ReportTable::header($result);
        foreach (ReportTable::rows($result) as $row) {
            $rows[] = $row;
        }
        if (($totals = ReportTable::totals($result)) !== null) {
            $rows[] = $totals;
        }
        foreach (ReportTable::notes($result) as $note) {
            $rows[] = [];
            $rows[] = [$note];
        }

        $gen = SimpleXLSXGen::fromArray($rows, $this->sheetName($result->title));
        $gen->rightToLeft(true);

        return (string) $gen;
    }

    public function sheetName(string $title): string
    {
        $clean = trim(preg_replace('/[\\\\\/?*\[\]:]+/u', ' ', $title));

        return mb_substr($clean === '' ? 'تقرير' : $clean, 0, 31);
    }
}
