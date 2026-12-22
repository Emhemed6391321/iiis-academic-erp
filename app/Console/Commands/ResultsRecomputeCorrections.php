<?php

namespace App\Console\Commands;

use App\Models\Marks\MarkSheet;
use App\Models\Marks\UnlockRequest;
use App\Models\Results\Appeal;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\RoundAssignment;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\Results\AppealService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;

/**
 * results:recompute-corrections: finishes unlock cycles (appeal corrections) whose results were left STALE before 2.25.1, when
 * a corrected sheet needed central approval or a first-round correction left the FINAL row stale. Only final sheets are read
 * and only STALE results are recomputed; an approved release keeps them approved. Since 2.25.2 it also cancels the later-round
 * referral of a student a first-round correction made pass (AppealService::dropLaterRounds). Idempotent: a second run changes nothing.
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

        // 2.25.2: a first-round correction that made the student pass still left the later-round referral standing
        $passed = EnrollmentResult::withoutGlobalScopes()->where('round', EnrollmentResult::ROUND_FIRST)
            ->where('state', '!=', EnrollmentResult::STATE_STALE)
            ->whereNotIn('outcome', [EnrollmentResult::OUTCOME_SECOND_ROUND, EnrollmentResult::OUTCOME_SPECIAL_EXAM])
            ->whereIn('enrollment_id', UnlockRequest::withoutGlobalScopes()->where('status', UnlockRequest::CONSUMED)
                ->whereIn('mark_sheet_id', $sheets->where('round', EnrollmentResult::ROUND_FIRST)->pluck('id'))->select('enrollment_id'))
            ->whereIn('enrollment_id', RoundAssignment::withoutGlobalScopes()->where('status', '!=', RoundAssignment::STATUS_CANCELLED)->select('enrollment_id'))
            ->pluck('enrollment_id');

        if ($this->option('dry-run')) {
            $stale = EnrollmentResult::withoutGlobalScopes()->where('state', EnrollmentResult::STATE_STALE)
                ->whereIn('enrollment_id', UnlockRequest::withoutGlobalScopes()->where('status', UnlockRequest::CONSUMED)
                    ->whereIn('mark_sheet_id', $sheets->pluck('id'))->select('enrollment_id'))
                ->distinct()->count('enrollment_id');
            $this->info("كشوف معتمدة فيها تصحيحات: {$sheets->count()}؛ قيود نتائجها بحاجة إلى إعادة احتساب: {$stale}؛ طلبة نجحوا بالتصحيح وما زالت إحالتهم قائمة: {$passed->count()}.");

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
        $dropped = $passed->filter(fn ($id) => ($e = StudentEnrollment::withoutGlobalScopes()->find($id)) !== null && $appeals->dropLaterRounds(
            $e, Appeal::withoutGlobalScopes()->where('enrollment_id', $id)->where('round', EnrollmentResult::ROUND_FIRST)->where('status', Appeal::STATUS_DECIDED)->latest('id')->first(),
        ) > 0)->count();
        $this->info("أُلغيت إحالة {$dropped} طالباً إلى دور لاحق بعد نجاحهم بالتصحيح.");

        return self::SUCCESS;
    }
}
