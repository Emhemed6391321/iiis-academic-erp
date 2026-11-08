<?php

namespace App\Services\Import;

use App\Models\Import\ImportBatch;
use Illuminate\Support\Facades\DB;
use Shuchkin\SimpleXLSXGen;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The comparison report of a batch (SC-012): one line per discrepancy flag, 100% of them, official versus computed, with the
 * student, the year, the rule version used and the review state. Up to import.report_xlsx_max lines come as an xlsx; beyond that the
 * same report is streamed as CSV. Read only.
 */
class DiscrepancyReportBuilder
{
    public const HEADERS = ['الرقم الدراسي القديم', 'اسم الطالب', 'العام الدراسي', 'نوع الفرق', 'المقرر', 'القيمة الرسمية', 'القيمة المحسوبة', 'إصدار القواعد', 'حالة المراجعة', 'ملاحظة المراجع'];

    public const REVIEW_LABELS = ['open' => 'مفتوح', 'accepted_official' => 'اعتماد الرسمي', 'escalated' => 'مُصعَّد'];

    public function count(ImportBatch $batch): int
    {
        return (int) DB::table('import_discrepancies')->where('import_batch_id', $batch->id)->count();
    }

    public function useCsv(ImportBatch $batch): bool
    {
        return $this->count($batch) > (int) config('import.report_xlsx_max', 50000);
    }

    public function fileName(ImportBatch $batch, string $ext): string
    {
        return "import-discrepancies-{$batch->public_no}.{$ext}";
    }

    /** @return \Generator<int, array<int, string>> */
    public function lines(ImportBatch $batch): \Generator
    {
        $last = 0;
        while (true) {
            $page = DB::table('import_discrepancies as d')
                ->join('student_enrollments as e', 'e.id', '=', 'd.student_enrollment_id')
                ->join('students as s', 's.id', '=', 'e.student_id')
                ->join('academic_years as y', 'y.id', '=', 'e.academic_year_id')
                ->leftJoin('subjects as sub', 'sub.id', '=', 'd.subject_id')
                ->leftJoin('rule_set_versions as v', 'v.id', '=', 'd.rule_set_version_id')
                ->where('d.import_batch_id', $batch->id)->where('d.id', '>', $last)->orderBy('d.id')->limit(2000)
                ->get(['d.id', 'd.kind', 'd.official_value', 'd.computed_value', 'd.review_status', 'd.note', 'e.student_id', 's.first_name', 's.father_name', 's.grandfather_name', 's.family_name', 'y.name as year_name', 'sub.default_name as subject_name', 'v.version_no']);
            if ($page->isEmpty()) {
                return;
            }
            $legacy = DB::table('legacy_study_numbers')->whereIn('student_id', $page->pluck('student_id')->unique())->whereNull('import_voided_at')->orderBy('id')->pluck('number', 'student_id');
            foreach ($page as $p) {
                $last = $p->id;
                yield [
                    (string) ($legacy[$p->student_id] ?? ''), trim("{$p->first_name} {$p->father_name} {$p->grandfather_name} {$p->family_name}"), (string) $p->year_name,
                    DiscrepancyAnalyzer::KIND_LABELS[$p->kind] ?? $p->kind, (string) $p->subject_name, (string) $p->official_value, (string) $p->computed_value,
                    $p->version_no === null ? '' : 'الإصدار ' . $p->version_no, self::REVIEW_LABELS[$p->review_status] ?? $p->review_status, (string) $p->note,
                ];
            }
        }
    }

    public function xlsx(ImportBatch $batch): string
    {
        $rows = [array_map(static fn (string $h) => '<b><style bgcolor="#DCE6F5">' . $h . '</style></b>', self::HEADERS)];
        foreach ($this->lines($batch) as $line) {
            $rows[] = $line;
        }
        $xlsx = SimpleXLSXGen::fromArray($rows, 'الفروق')->rightToLeft()->setTitle('تقرير مقارنة النتائج ' . $batch->public_no);
        $xlsx->autoFilter('A1:J' . count($rows));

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
