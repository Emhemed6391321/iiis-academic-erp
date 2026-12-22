<?php

namespace App\Console\Commands;

use App\Models\Marks\MarkSheet;
use App\Models\Marks\UnlockRequest;
use App\Models\Results\EnrollmentResult;
use App\Models\User;
use App\Services\Results\AppealService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;

/**
 * results:recompute-corrections: finishes unlock cycles (appeal corrections) whose results were left STALE before 2.25.1, when
 * a corrected sheet needed central approval or a first-round correction left the FINAL row stale. Only final sheets are read
 * and only STALE results are recomputed; an approved release keeps them approved. Idempotent: a second run changes nothing.
 */
class ResultsRecomputeCorrections extends Command
{
    protected $signature = 'results:recompute-corrections {--branch= : one branch id} {--dry-run : count only}
        {--by= : id or email of the general manager the audit records name; required to write}';

    protected $description = 'Recompute results left stale by finished unlock cycles (appeal corrections)';

    public function handle(AppealService $appeals): int
    {
        $sheets = MarkSheet::withoutGlobalScopes()
            ->whereIn('id', UnlockRequest::withoutGlobalScopes()->where('status', UnlockRequest::CONSUMED)->select('mark_sheet_id'))
            ->when($this->option('branch'), fn ($q, $b) => $q->where('branch_id', (int) $b))
            ->orderBy('id')->get()->filter(fn (MarkSheet $s) => $s->isApproved());

        if ($this->option('dry-run')) {
            $stale = EnrollmentResult::withoutGlobalScopes()->where('state', EnrollmentResult::STATE_STALE)
                ->whereIn('enrollment_id', UnlockRequest::withoutGlobalScopes()->where('status', UnlockRequest::CONSUMED)
                    ->whereIn('mark_sheet_id', $sheets->pluck('id'))->select('enrollment_id'))
                ->distinct()->count('enrollment_id');
            $this->info("كشوف معتمدة فيها تصحيحات: {$sheets->count()}؛ قيود نتائجها بحاجة إلى إعادة احتساب: {$stale}.");

            return self::SUCCESS;
        }

        $by = User::where('id', (int) $this->option('by'))->orWhere('email', (string) $this->option('by'))->first();
        if ($by === null || ! $by->isSuperAdmin()) {
            $this->error('حدّد --by بمعرّف المدير العام أو بريده.');

            return self::FAILURE;
        }
        Auth::setUser($by);

        $done = $sheets->sum(fn (MarkSheet $s) => $appeals->onSheetCentralApproved((int) $s->id));
        $this->info("أُعيد احتساب نتائج {$done} قيداً في {$sheets->count()} كشفاً.");

        return self::SUCCESS;
    }
}
