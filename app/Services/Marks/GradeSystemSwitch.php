<?php

namespace App\Services\Marks;

use App\Models\AcademicYear;
use App\Models\Marks\AcademicYearGradeSystem;
use App\Models\Marks\MarkSheet;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Decision M-5 / legacy-ownership-plan section 4: the one audited way to change which grade system owns an academic year.
 *  - LEGACY -> MARKS is refused while the year holds a legacy grade batch that is still in flight (DRAFT, SUBMITTED_TO_HQ, HQ_REJECTED);
 *  - MARKS -> LEGACY is refused once any mark_sheets row exists for the year;
 *  - legacy rows (grade_batches, student_grades, grade_logs) are only READ here, never copied, changed or deleted;
 *  - the year row and the protected ledger entry (with the mandatory reason) are written in one transaction.
 * Not exposed through HTTP: the operator runs `marks:set-grade-system` (a super_admin is named with --by).
 */
class GradeSystemSwitch
{
    public const EVENT = 'ACADEMIC_YEAR_GRADE_SYSTEM_SET';

    /** Legacy batch statuses that mean "work in flight" (everything before the central approval). */
    public const IN_FLIGHT_STATUSES = ['DRAFT', 'SUBMITTED_TO_HQ', 'HQ_REJECTED'];

    public function __construct(private readonly AuditLedger $ledger) {}

    public function resolveYear(string $idOrCode): ?AcademicYear
    {
        $query = AcademicYear::query();

        return ctype_digit($idOrCode)
            ? $query->whereKey((int) $idOrCode)->first()
            : $query->where('code', $idOrCode)->first();
    }

    /** The stored system, or MARKS when the year has no row (the reader's own fallback). */
    public function currentSystem(int $yearId): string
    {
        $system = DB::table('academic_year_grade_systems')->where('academic_year_id', $yearId)->value('system');

        return $system === AcademicYearGradeSystem::LEGACY ? AcademicYearGradeSystem::LEGACY : AcademicYearGradeSystem::MARKS;
    }

    /**
     * What a switch would do, without writing.
     *
     * @return array{from: string, to: string, has_row: bool, noop: bool, blockers: string[], batches: array<int, array{id: int, batch_code: string, status: string, branch_id: int}>}
     */
    public function plan(AcademicYear $year, string $target): array
    {
        if (! in_array($target, AcademicYearGradeSystem::SYSTEMS, true)) {
            throw new InvalidArgumentException('النظام يجب أن يكون MARKS أو LEGACY.');
        }
        $from = $this->currentSystem($year->id);
        $hasRow = DB::table('academic_year_grade_systems')->where('academic_year_id', $year->id)->exists();
        $blockers = [];
        $batches = [];

        if ($from === AcademicYearGradeSystem::LEGACY && $target === AcademicYearGradeSystem::MARKS && Schema::hasTable('grade_batches')) {
            $batches = DB::table('grade_batches')
                ->where('academic_year_id', $year->id)->whereIn('status', self::IN_FLIGHT_STATUSES)
                ->orderBy('id')->get(['id', 'batch_code', 'status', 'branch_id'])
                ->map(fn ($b) => ['id' => (int) $b->id, 'batch_code' => (string) $b->batch_code, 'status' => (string) $b->status, 'branch_id' => (int) $b->branch_id])->all();
            if ($batches !== []) {
                $blockers[] = 'توجد دفعات درجات قديمة قيد العمل (مسودة أو مرفوعة أو مرفوضة) في هذا العام؛ يجب إنهاؤها أولاً.';
            }
        }
        if ($from === AcademicYearGradeSystem::MARKS && $target === AcademicYearGradeSystem::LEGACY
            && MarkSheet::withoutGlobalScopes()->importVisible()->where('academic_year_id', $year->id)->exists()) {
            $blockers[] = 'لا يمكن الرجوع إلى النظام القديم بعد وجود كشوف رصد لهذا العام (كانت ستُترك كشوف معتمدة يتيمة).';
        }

        return [
            'from' => $from, 'to' => $target, 'has_row' => $hasRow,
            'noop' => $from === $target && ($hasRow || $target === AcademicYearGradeSystem::LEGACY),
            'blockers' => $blockers, 'batches' => $batches,
        ];
    }

    /**
     * @return array{from: string, to: string}
     *
     * @throws InvalidArgumentException when a rule refuses the switch or the reason is too short
     */
    public function apply(AcademicYear $year, string $target, string $reason, User $actor): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < (int) config('audit.min_reason_length', 5)) {
            throw new InvalidArgumentException('السبب إلزامي ولا يقل عن ' . (int) config('audit.min_reason_length', 5) . ' أحرف.');
        }
        if (! $actor->isSuperAdmin()) {
            throw new InvalidArgumentException('تغيير نظام الدرجات للعام للمدير العام (super_admin) فقط.');
        }

        return DB::transaction(function () use ($year, $target, $reason, $actor): array {
            $plan = $this->plan($year, $target); // re-evaluated inside the transaction
            if ($plan['blockers'] !== []) {
                throw new InvalidArgumentException(implode(' ', $plan['blockers']));
            }
            if ($plan['noop']) {
                return ['from' => $plan['from'], 'to' => $plan['to']];
            }

            $now = now();
            DB::table('academic_year_grade_systems')->updateOrInsert(
                ['academic_year_id' => $year->id],
                ['system' => $target, 'decided_by' => $actor->id, 'decided_at' => $now, 'note' => $reason, 'updated_at' => $now]
                + ($plan['has_row'] ? [] : ['created_at' => $now]),
            );

            $this->ledger->record(new AuditRecord(
                eventType: self::EVENT,
                entityType: 'academic_year',
                entityId: $year->id,
                old: ['system' => $plan['from']],
                new: ['system' => $target, 'year_code' => $year->code],
                reason: $reason,
                actorId: $actor->id,
                description: "تغيير نظام درجات العام {$year->code} من {$plan['from']} إلى {$target}",
            ));

            return ['from' => $plan['from'], 'to' => $target];
        });
    }
}
