<?php

namespace App\Console\Commands;

use App\Models\AcademicReviewItem;
use App\Models\AcademicYear;
use App\Models\Branch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * academic:review-report (feature 003): read-only summary for the manual review after the migrations - open review
 * items grouped by kind, years without a label, courses not linked to a subject, branches without an exam code.
 * Always exits 0; it reports, it does not judge.
 */
class AcademicReviewReport extends Command
{
    protected $signature = 'academic:review-report';

    protected $description = 'تقرير المراجعة: عناصر المراجعة المفتوحة بالنوع، أعوام بلا تسمية، مقررات بلا ربط، فروع بلا رمز (للقراءة فقط)';

    public function handle(): int
    {
        $this->info('عناصر المراجعة المفتوحة:');
        $byKind = AcademicReviewItem::query()->whereNull('resolved_at')->selectRaw('kind, count(*) as n')->groupBy('kind')->orderBy('kind')->pluck('n', 'kind');
        if ($byKind->isEmpty()) {
            $this->line('  لا شيء.');
        }
        foreach ($byKind as $kind => $n) {
            $this->line("  {$kind}: {$n}");
        }

        $noLabel = AcademicYear::query()->where(fn ($q) => $q->whereNull('label_gregorian')->orWhere('label_gregorian', ''))->count();
        $unlinked = DB::table('courses')->whereNull('subject_id')->count();
        $noCode = Branch::query()->whereNull('exam_center_code')->count();

        $this->info('ملخص:');
        $this->line("  أعوام بلا تسمية ميلادية: {$noLabel}");
        $this->line("  مقررات بلا ربط بمادة: {$unlinked}");
        $this->line("  فروع بلا رمز مركز امتحان: {$noCode}");

        return self::SUCCESS;
    }
}
