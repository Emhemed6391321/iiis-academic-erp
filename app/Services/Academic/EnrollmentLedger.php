<?php

namespace App\Services\Academic;

use App\Exceptions\Academic\EnrollmentLedgerException;
use App\Models\EnrollmentStatusChange;
use App\Models\Marks\SeatNumber;
use App\Models\Results\EnrollmentResult;
use App\Models\Student;
use App\Models\StudentEnrollment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The only writer of the yearly enrollment ledger (feature 003, INTEGRATION 4.1). Every change is insert-only or a
 * status/void transition, goes through AcademicAudit (a failed audit write rolls the change back) and joins the
 * caller's transaction (nested = savepoint). Enrollments are voided, never deleted.
 *
 * Audit entries are recorded with the system-actor allowance: the nightly backfill, migrations and the progression
 * run by a console job have no signed-in user; a signed-in user is always recorded as the actor.
 */
class EnrollmentLedger
{
    /** system_central_settings key; absent or not '1' = the legacy progression is left exactly as it was. */
    public const FLAG = 'academic.enrollment_ledger_on_promotion';

    public function __construct(
        private readonly AcademicAudit $audit,
        private readonly ReviewItemRecorder $review,
    ) {}

    // ------------------------------------------------------------------ flag

    public function promotionHookEnabled(): bool
    {
        if (! Schema::hasTable('student_enrollments') || ! Schema::hasTable('system_central_settings')) {
            return false;
        }

        $value = DB::table('system_central_settings')->where('setting_key', self::FLAG)->value('setting_value');
        if ($value === null) {
            return true; // decision M-12: ON by default; only an explicit value turns the hook off
        }

        return in_array(strtolower((string) $value), ['1', 'true', 'on'], true);
    }

    // ----------------------------------------------------------------- create

    /**
     * @param  array<string, mixed>  $attrs  student_id, academic_year_id, study_year_id, branch_id, enrollment_type, source
     *                                       (+ optional department_id, annual_status, previous_enrollment_id,
     *                                       is_exceptional_year, created_by_decision_id, actor_id)
     * @param  bool  $audit  false only for the bulk backfill, which records ONE summary entry instead of one per row
     *
     * @throws EnrollmentLedgerException
     */
    public function create(array $attrs, bool $audit = true): StudentEnrollment
    {
        $status = (string) ($attrs['annual_status'] ?? 'ENROLLED');
        $source = (string) ($attrs['source'] ?? '');
        $type = (string) ($attrs['enrollment_type'] ?? '');
        if (! in_array($status, StudentEnrollment::STATUSES, true)) {
            throw new EnrollmentLedgerException('STATUS_UNKNOWN', 'حالة القيد السنوي غير معروفة.');
        }
        if (! in_array($source, StudentEnrollment::SOURCES, true)) {
            throw new EnrollmentLedgerException('SOURCE_UNKNOWN', 'مصدر سجل القيد غير معروف.');
        }
        if (! in_array($type, StudentEnrollment::TYPES, true)) {
            throw new EnrollmentLedgerException('TYPE_UNKNOWN', 'صفة القيد يجب أن تكون نظامي أو انتساب.');
        }
        foreach (['student_id', 'academic_year_id', 'study_year_id', 'branch_id'] as $required) {
            if (empty($attrs[$required])) {
                throw new EnrollmentLedgerException('INCOMPLETE', 'بيانات القيد ناقصة: ' . $required);
            }
        }

        return DB::transaction(function () use ($attrs, $status, $source, $type, $audit): StudentEnrollment {
            if ($this->liveRow((int) $attrs['student_id'], (int) $attrs['academic_year_id']) !== null) {
                throw new EnrollmentLedgerException('ENROLLMENT_EXISTS', 'للطالب قيد قائم في هذا العام الدراسي؛ يُلغى القيد الخاطئ أولاً ثم يُنشأ بديله.');
            }

            $enrollment = new StudentEnrollment([
                'student_id' => (int) $attrs['student_id'],
                'academic_year_id' => (int) $attrs['academic_year_id'],
                'study_year_id' => (int) $attrs['study_year_id'],
                'branch_id' => (int) $attrs['branch_id'],
                'enrollment_type' => $type,
                'department_id' => $attrs['department_id'] ?? null,
                'annual_status' => $status,
                'source' => $source,
                'previous_enrollment_id' => $attrs['previous_enrollment_id'] ?? null,
                'active_slot' => 1,
                'status_changed_at' => now(),
                'is_exceptional_year' => (bool) ($attrs['is_exceptional_year'] ?? false),
                'created_by_decision_id' => $attrs['created_by_decision_id'] ?? null,
            ]);
            $enrollment->save();

            if ($audit) {
                $this->audit->record(new AcademicAuditEvent(
                    eventType: 'ENROLLMENT_CREATED',
                    entityType: 'student_enrollment',
                    entityId: $enrollment->id,
                    new: $this->snapshot($enrollment),
                    actorId: isset($attrs['actor_id']) ? (int) $attrs['actor_id'] : null,
                    branchId: $enrollment->branch_id,
                ), allowSystemActor: true);
            }

            return $enrollment;
        });
    }

    /**
     * Missing pieces that stop a ledger row from being derived from the legacy student columns (empty = complete).
     * A reference that points at a row that no longer exists counts as missing.
     *
     * @param  ?int  $yearId  the academic year the row is for (default: the student's registered year, else the current year)
     * @param  ?array<string, array<int, true>>  $known  id sets of branches / study_years / academic_years (bulk callers)
     * @return string[]
     */
    public function missingData(object $student, ?int $yearId = null, ?array $known = null): array
    {
        $exists = fn (string $table, mixed $id): bool => ! empty($id)
            && ($known !== null ? isset($known[$table][(int) $id]) : DB::table($table)->where('id', (int) $id)->exists());

        $year = $yearId ?? ($student->enrolled_academic_year_id ?: $this->currentYearId());
        $missing = [];
        if (! $exists('branches', $student->branch_id ?? null)) {
            $missing[] = 'branch_id';
        }
        if (! $exists('study_years', $student->current_study_year_id ?? null)) {
            $missing[] = 'current_study_year_id';
        }
        if (! $exists('academic_years', $year)) {
            $missing[] = 'academic_year';
        }
        if (! in_array((string) ($student->study_type ?? ''), StudentEnrollment::TYPES, true)) {
            $missing[] = 'study_type';
        }

        return $missing;
    }

    /**
     * Attributes of the enrollment a student currently holds (level, branch, type as recorded on the student).
     *
     * @return array<string, mixed>
     */
    public function attributesFromStudent(object $student, string $source, ?int $yearId = null): array
    {
        return [
            'student_id' => (int) $student->id,
            'academic_year_id' => $yearId ?? (int) ($student->enrolled_academic_year_id ?: $this->currentYearId()),
            'study_year_id' => (int) $student->current_study_year_id,
            'branch_id' => (int) $student->branch_id,
            'enrollment_type' => (string) $student->study_type,
            'department_id' => $student->department_id ?: null,
            'source' => $source,
        ];
    }

    /**
     * Registration hook (K-9): idempotent, joins the registration transaction. A repeat call returns the live row.
     *
     * @throws EnrollmentLedgerException when the student lacks level, branch, year or type
     */
    public function createForRegistration(Student $student): StudentEnrollment
    {
        $missing = $this->missingData($student);
        if ($missing !== []) {
            throw new EnrollmentLedgerException('STUDENT_INCOMPLETE', 'بيانات الطالب لا تكفي لإنشاء سجل القيد السنوي: ' . implode('، ', $missing));
        }

        return DB::transaction(function () use ($student): StudentEnrollment {
            $attrs = $this->attributesFromStudent($student, 'REGISTRATION');
            $live = $this->liveRow($attrs['student_id'], $attrs['academic_year_id']);

            return $live ?? $this->create($attrs);
        });
    }

    /** Records the open question for a student the ledger cannot be derived for (never blocks the caller). */
    public function reportIncomplete(object $student, array $missing, string $context): void
    {
        $this->review->record('BACKFILL_EXCEPTION', 'student', (int) $student->id, ['missing' => $missing, 'context' => $context]);
    }

    /**
     * INTEGRATION 4.1: insert-only follow-up of $source in $toAcademicYearId. Sets previous_enrollment_id and
     * source=PROMOTION; the source row is left untouched. Syncs the legacy student columns only behind FLAG.
     * Idempotent: if the student already has a live row in the target year it is returned unchanged.
     *
     * @param  array<string, mixed>  $opts  annual_status (ENROLLED|PROVISIONAL), department_id, branch_id,
     *                                      is_exceptional_year, created_by_decision_id, actor_id
     *
     * @throws EnrollmentLedgerException
     */
    public function createFollowUp(StudentEnrollment $source, int $studyYearId, string $enrollmentType, int $toAcademicYearId, array $opts = []): StudentEnrollment
    {
        $status = (string) ($opts['annual_status'] ?? 'ENROLLED');
        if (! in_array($status, ['ENROLLED', 'PROVISIONAL'], true)) {
            throw new EnrollmentLedgerException('STATUS_UNKNOWN', 'القيد التابع يُنشأ بحالة مقيد أو مؤقت فقط.');
        }
        if ($source->isVoided()) {
            throw new EnrollmentLedgerException('SOURCE_VOIDED', 'لا يمكن البناء على قيد ملغى.');
        }

        return DB::transaction(function () use ($source, $studyYearId, $enrollmentType, $toAcademicYearId, $opts, $status): StudentEnrollment {
            $live = $this->liveRow((int) $source->student_id, $toAcademicYearId);
            if ($live !== null) {
                return $live;
            }

            $next = $this->create([
                'student_id' => $source->student_id,
                'academic_year_id' => $toAcademicYearId,
                'study_year_id' => $studyYearId,
                'branch_id' => $opts['branch_id'] ?? $source->branch_id,
                'enrollment_type' => $enrollmentType,
                'department_id' => $opts['department_id'] ?? $source->department_id,
                'annual_status' => $status,
                'source' => 'PROMOTION',
                'previous_enrollment_id' => $source->id,
                'is_exceptional_year' => $opts['is_exceptional_year'] ?? false,
                'created_by_decision_id' => $opts['created_by_decision_id'] ?? null,
                'actor_id' => $opts['actor_id'] ?? null,
            ]);

            if ($status === 'ENROLLED' && $this->promotionHookEnabled()) {
                $this->syncLegacyStudent((int) $source->student_id, $studyYearId, $toAcademicYearId);
            }

            return $next;
        });
    }

    /**
     * The enrollment a student is promoted FROM: its live row in $fromYearId, or (when none exists yet) a BACKFILL row
     * built from the student as it is BEFORE the progression changes it. Null (+ review item) when that is impossible.
     */
    public function sourceForProgression(Student $student, int $fromYearId): ?StudentEnrollment
    {
        $live = $this->liveRow((int) $student->id, $fromYearId);
        if ($live !== null) {
            return $live;
        }
        $missing = $this->missingData($student, $fromYearId);
        if ($missing !== []) {
            $this->reportIncomplete($student, $missing, 'progression');

            return null;
        }

        return $this->create($this->attributesFromStudent($student, 'BACKFILL', $fromYearId));
    }

    // ----------------------------------------------------------------- change

    /** @throws EnrollmentLedgerException */
    public function changeStatus(StudentEnrollment $enrollment, string $to, string $reason, ?int $actorId = null): StudentEnrollment
    {
        $reason = $this->requireReason($reason);
        if (! in_array($to, StudentEnrollment::STATUSES, true)) {
            throw new EnrollmentLedgerException('STATUS_UNKNOWN', 'حالة القيد السنوي غير معروفة.');
        }
        if ($enrollment->isVoided()) {
            throw new EnrollmentLedgerException('ENROLLMENT_VOIDED', 'القيد ملغى ولا تتغير حالته.');
        }
        if ($enrollment->annual_status === $to) {
            throw new EnrollmentLedgerException('NO_CHANGE', 'الحالة المطلوبة هي الحالة الحالية.');
        }

        return DB::transaction(function () use ($enrollment, $to, $reason, $actorId): StudentEnrollment {
            $from = $enrollment->annual_status;
            $actor = $actorId ?? Auth::id();
            $enrollment->forceFill(['annual_status' => $to, 'status_changed_at' => now()])->save();
            EnrollmentStatusChange::create([
                'enrollment_id' => $enrollment->id,
                'from_status' => $from,
                'to_status' => $to,
                'reason' => $reason,
                'changed_by' => $actor,
                'created_at' => now(),
            ]);
            $this->audit->record(new AcademicAuditEvent(
                eventType: 'ENROLLMENT_STATUS_CHANGED',
                entityType: 'student_enrollment',
                entityId: $enrollment->id,
                old: ['annual_status' => $from],
                new: ['annual_status' => $to],
                reason: $reason,
                actorId: $actorId,
                branchId: $enrollment->branch_id,
            ), allowSystemActor: true);

            return $enrollment;
        });
    }

    /** The student's newest live row in a year that is not locked. */
    public function currentRow(int $studentId): ?StudentEnrollment
    {
        return $this->openRowsOf($studentId)->first();
    }

    /** Voids a wrong row (frees the active slot so it can be recreated). Never deletes. */
    public function void(StudentEnrollment $enrollment, string $reason, ?int $actorId = null): StudentEnrollment
    {
        $reason = $this->requireReason($reason);
        if ($enrollment->isVoided()) {
            throw new EnrollmentLedgerException('ENROLLMENT_VOIDED', 'القيد ملغى مسبقاً.');
        }

        return DB::transaction(function () use ($enrollment, $reason, $actorId): StudentEnrollment {
            $enrollment->forceFill([
                'voided_at' => now(),
                'voided_by' => $actorId ?? Auth::id(),
                'void_reason' => $reason,
                'active_slot' => null,
            ])->save();
            $this->audit->record(new AcademicAuditEvent(
                eventType: 'ENROLLMENT_VOIDED',
                entityType: 'student_enrollment',
                entityId: $enrollment->id,
                old: $this->snapshot($enrollment),
                new: ['voided' => true],
                reason: $reason,
                actorId: $actorId,
                branchId: $enrollment->branch_id,
            ), allowSystemActor: true);

            return $enrollment;
        });
    }

    /** Annual statuses an enrollment may still be corrected from (nothing final has been decided on the year yet). */
    public const CORRECTABLE_STATUSES = ['ENROLLED', 'PROVISIONAL'];

    /**
     * The student's newest live row in a year that is not locked, when it no longer matches the level or the enrollment type
     * written on the student record (null when there is no such row or it already matches). A locked year is never touched.
     * Read-only; followStudent() acts on it.
     */
    public function staleRowFor(Student $student): ?StudentEnrollment
    {
        $live = $this->openRowsOf((int) $student->id)->first();
        if ($live === null) {
            return null;
        }
        $sameLevel = (int) $live->study_year_id === (int) $student->current_study_year_id;
        $sameType = (string) $live->enrollment_type === (string) $student->study_type;

        return $sameLevel && $sameType ? null : $live;
    }

    /**
     * Owner decision 2026-12-09: when the student's level or enrollment type is changed on the student record during the year, the
     * current year's enrollment follows it: the old row is voided (never edited or deleted) and a corrected row is created with the
     * new level and type, the same branch, department, annual status and history links. The mark sheets pick the change up at their
     * next roster sync (the student leaves the old level's sheets and joins the new ones). Joins the caller's transaction.
     *
     * @throws EnrollmentLedgerException when the year's enrollment already has a final status (pass, fail, transfer...)
     */
    public function followStudent(Student $student, string $reason, ?int $actorId = null): ?StudentEnrollment
    {
        $stale = $this->staleRowFor($student);
        if ($stale === null) {
            return null;
        }
        if (! in_array((string) $stale->annual_status, self::CORRECTABLE_STATUSES, true)) {
            throw new EnrollmentLedgerException('ENROLLMENT_FINAL', 'قيد الطالب لهذا العام له حالة نهائية؛ لا يُغيَّر صفّه أو صفة قيده من سجل الطالب، بل بطلب تغيير القيد.');
        }
        if (! in_array((string) $student->study_type, StudentEnrollment::TYPES, true) || empty($student->current_study_year_id)) {
            throw new EnrollmentLedgerException('STUDENT_INCOMPLETE', 'السنة الدراسية أو صفة القيد في سجل الطالب غير مكتملة.');
        }

        return DB::transaction(function () use ($student, $stale, $reason, $actorId): StudentEnrollment {
            $this->void($stale, $reason, $actorId);

            return $this->create([
                'student_id' => (int) $student->id,
                'academic_year_id' => (int) $stale->academic_year_id,
                'study_year_id' => (int) $student->current_study_year_id,
                'branch_id' => (int) $stale->branch_id,
                'enrollment_type' => (string) $student->study_type,
                'department_id' => $student->department_id ?: $stale->department_id,
                'annual_status' => (string) $stale->annual_status,
                'previous_enrollment_id' => $stale->previous_enrollment_id,
                'is_exceptional_year' => (bool) $stale->is_exceptional_year,
                'created_by_decision_id' => $stale->created_by_decision_id,
                'source' => 'MANUAL',
                'actor_id' => $actorId,
            ]);
        });
    }

    /**
     * Owner decision 2026-12-15: a student who moves to another branch takes the year's enrollment along. The SAME row moves
     * (no void + recreate as in followStudent), because the marks, results and documents hang on its id and the marks entered
     * in the old branch must keep counting; the new branch enters the rest (SheetFactory::rosterOf). The old branch's seat
     * number is retired, never reused, and the new branch issues its own. Rows of earlier years keep their branch.
     * Joins the caller's transaction. Null = the student has no enrollment to move.
     *
     * @throws EnrollmentLedgerException when the year's result is already approved
     */
    public function moveToBranch(Student $student, int $toBranchId, string $reason, ?int $actorId = null): ?StudentEnrollment
    {
        $currentStart = DB::table('academic_years')->where('id', $this->currentYearId())->value('start_date');
        $row = $this->openRowsOf((int) $student->id)
            ->when($currentStart !== null, fn ($q) => $q->where('academic_years.start_date', '>=', $currentStart))
            ->first();
        if ($row === null || (int) $row->branch_id === $toBranchId || in_array((string) $row->annual_status, ['GRADUATED', 'DISCONTINUED', 'TRANSFERRED'], true)) {
            return null;
        }
        $reason = $this->requireReason($reason);
        $results = fn (string $table) => DB::table($table)->where('enrollment_id', $row->id)->whereNull('import_voided_at');
        if (in_array((string) $row->annual_status, ['PROMOTED', 'HELD_BACK', 'FAILED'], true) || $results('enrollment_results')->where('state', EnrollmentResult::STATE_APPROVED)->exists()) {
            throw new EnrollmentLedgerException('RESULT_APPROVED', 'نتيجة الطالب لهذا العام معتمدة في فرعه الحالي. يُنقل بعد ترحيل قيده إلى العام الجديد.');
        }

        return DB::transaction(function () use ($row, $toBranchId, $reason, $actorId, $results): StudentEnrollment {
            $from = (int) $row->branch_id;
            $seats = fn () => DB::table('seat_numbers')->where('enrollment_id', $row->id);
            $oldSeat = $seats()->where('scope', SeatNumber::SCOPE_BRANCH)->first(['id', 'seat_number']);
            if ($oldSeat !== null) {
                $seats()->where('id', $oldSeat->id)->update(['scope' => SeatNumber::RETIRED_PREFIX . $oldSeat->id, 'updated_at' => now()]);
            }
            $seats()->where('scope', SeatNumber::SCOPE_CENTRAL)->update(['branch_id' => $toBranchId, 'updated_at' => now()]);

            // a query update on purpose: the model refuses any change of branch_id, and this is its only allowed writer
            DB::table('student_enrollments')->where('id', $row->id)->update([
                'branch_id' => $toBranchId,
                'seat_number' => $seats()->where('scope', SeatNumber::SCOPE_CENTRAL)->value('seat_number'),
                'updated_at' => now(),
            ]);
            // a computed (not approved) result moves too and is recomputed by the new branch
            foreach (['enrollment_results', 'subject_results'] as $table) {
                $results($table)->update(['branch_id' => $toBranchId, 'state' => EnrollmentResult::STATE_STALE, 'updated_at' => now()]);
            }

            $this->audit->record(new AcademicAuditEvent(
                eventType: 'ENROLLMENT_BRANCH_CHANGED',
                entityType: 'student_enrollment',
                entityId: $row->id,
                old: ['branch_id' => $from, 'seat_number' => $oldSeat?->seat_number],
                new: ['branch_id' => $toBranchId, 'seat_number' => null],
                reason: $reason,
                actorId: $actorId,
                branchId: $from,
            ), allowSystemActor: true);

            return StudentEnrollment::withoutGlobalScopes()->findOrFail($row->id);
        });
    }

    // ---------------------------------------------------------------- helpers

    /** The student's live rows in years that are not locked, newest year first. */
    private function openRowsOf(int $studentId): Builder
    {
        return StudentEnrollment::withoutGlobalScopes()
            ->select('student_enrollments.*')
            ->join('academic_years', 'academic_years.id', '=', 'student_enrollments.academic_year_id')
            ->where('student_enrollments.student_id', $studentId)
            ->where('student_enrollments.active_slot', 1)
            ->where('academic_years.is_locked', false)
            ->orderByDesc('academic_years.start_date')->orderByDesc('student_enrollments.id');
    }

    /** The live (not voided) row of a student in a year, ignoring the branch scope. */
    public function liveRow(int $studentId, int $academicYearId): ?StudentEnrollment
    {
        return StudentEnrollment::withoutGlobalScopes()
            ->where('student_id', $studentId)
            ->where('academic_year_id', $academicYearId)
            ->where('active_slot', 1)
            ->first();
    }

    public function currentYearId(): ?int
    {
        $id = DB::table('academic_years')->where('is_current', true)->orderBy('id')->value('id');

        return $id === null ? null : (int) $id;
    }

    private function requireReason(string $reason): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < (int) config('audit.min_reason_length', 5)) {
            throw new EnrollmentLedgerException('REASON_REQUIRED', 'يجب كتابة سبب واضح (٥ أحرف على الأقل).');
        }

        return $reason;
    }

    /** @return array<string, mixed> */
    private function snapshot(StudentEnrollment $e): array
    {
        return $e->only(['student_id', 'academic_year_id', 'study_year_id', 'branch_id', 'enrollment_type', 'annual_status', 'source', 'previous_enrollment_id']);
    }

    /** Behind FLAG only: keep the two legacy student columns equal to the newest enrollment. Writes only when they differ. */
    private function syncLegacyStudent(int $studentId, int $studyYearId, int $academicYearId): void
    {
        $student = DB::table('students')->where('id', $studentId)->first(['current_study_year_id', 'enrolled_academic_year_id']);
        if ($student === null) {
            return;
        }
        if ((int) $student->current_study_year_id !== $studyYearId || (int) $student->enrolled_academic_year_id !== $academicYearId) {
            DB::table('students')->where('id', $studentId)->update([
                'current_study_year_id' => $studyYearId,
                'enrolled_academic_year_id' => $academicYearId,
            ]);
        }
    }
}
