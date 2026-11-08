<?php

namespace App\Services\Import;

use App\Models\Import\ImportBatch;
use Illuminate\Support\Facades\DB;
use Shuchkin\SimpleXLSXGen;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The downloadable error and warning report of one batch: one line per validation finding, naming the row of the ORIGINAL
 * file (not the position in the staging table), the column, the code, the Arabic message and the severity, in file-row order.
 * Rows are read in pages of 2000 (keyset on the issue id), so reading never holds the whole table. Up to
 * import.report_xlsx_max findings come as a sortable xlsx; beyond that the same report is STREAMED as CSV (xlsx writers
 * keep every cell in memory).
 */
class ErrorReportBuilder
{
    public const HEADERS = ['رقم الصف في الملف الأصلي', 'العمود', 'رمز الملاحظة', 'الشدة', 'القيمة', 'الوصف'];

    public function count(ImportBatch $batch): int
    {
        return (int) DB::table('import_issues')->where('import_batch_id', $batch->id)->count();
    }

    public function fileName(ImportBatch $batch, string $ext): string
    {
        return "import-report-{$batch->public_no}.{$ext}";
    }

    public function useCsv(ImportBatch $batch): bool
    {
        return $this->count($batch) > (int) config('import.report_xlsx_max', 50000);
    }

    /** @return \Generator<int, array<int, string|int>> */
    public function lines(ImportBatch $batch): \Generator
    {
        $last = 0;
        while (true) {
            $page = DB::table('import_issues as i')->leftJoin('import_rows as r', 'r.id', '=', 'i.import_row_id')
                ->where('i.import_batch_id', $batch->id)->where('i.id', '>', $last)->orderBy('i.id')->limit(2000)
                ->get(['i.id', 'r.file_row_no', 'i.column_name', 'i.code', 'i.severity', 'i.value', 'i.message_ar']);
            if ($page->isEmpty()) {
                return;
            }
            foreach ($page as $p) {
                $last = $p->id;
                yield [(int) ($p->file_row_no ?? 0), (string) $p->column_name, $p->code, ValidationCatalog::severityLabel($p->severity), (string) $p->value, (string) $p->message_ar];
            }
        }
    }

    /** All findings sorted by original file row, as an xlsx binary (the caller checked useCsv()). */
    public function xlsx(ImportBatch $batch): string
    {
        $rows = [array_map(static fn (string $h) => '<b><style bgcolor="#DCE6F5">' . $h . '</style></b>', self::HEADERS)];
        $body = [];
        foreach ($this->lines($batch) as $line) {
            $body[] = $line;
        }
        usort($body, static fn (array $a, array $b) => [$a[0], $a[2]] <=> [$b[0], $b[2]]);
        foreach ($body as $line) {
            $rows[] = [$line[0] === 0 ? 'الملف كله' : $line[0], $line[1], $line[2], $line[3], $line[4], $line[5]];
        }
        $xlsx = SimpleXLSXGen::fromArray($rows, 'التقرير')->rightToLeft()->setTitle('تقرير التحقق ' . $batch->public_no);
        $xlsx->autoFilter('A1:F' . count($rows));

        return (string) $xlsx;
    }

    public function csv(ImportBatch $batch): StreamedResponse
    {
        return response()->streamDownload(function () use ($batch) {
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, self::HEADERS, ',', '"', '');
            foreach ($this->lines($batch) as $line) {
                fputcsv($out, $line, ',', '"', '');
            }
            fclose($out);
        }, $this->fileName($batch, 'csv'), ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
