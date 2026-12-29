<?php

namespace App\Services\Academic;

use App\Models\AcademicReviewItem;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Builds the enrollment ledger rows for students that existed before the ledger (SC-006) and, nightly with --since,
 * for students created while the registration hook was off (K-9).
 *
 * Insert-only: it writes ONLY student_enrollments (and review items / one summary audit entry); it never updates or
 * deletes a student or any other existing table. Repeat-safe: a student that already has a row for the year (live or
 * voided) is left alone. Batches of at most 200 students, each in its own short transaction.
 */
final class EnrollmentBackfillService
{
    public const BATCH_SIZE = 200;

    /** legacy students.academic_status => annual_status of the backfilled row; anything else is skipped and reported. */
    private const STATUS_MAP = [
        'ENROLLED_ACTIVE' => 'ENROLLED',
        'APPROVED' => 'ENROLLED',
        'SUSPENDED' => 'SUSPENDED',
        'DISCONTINUED' => 'DISCONTINUED',
    ];

    public function __construct(
        private readonly EnrollmentLedger $ledger,
        private readonly AcademicAudit $audit,
        private readonly ReviewItemRecorder $review,
    ) {}

    /**
     * @param  ?string  $since  any date expression Carbon understands ("2026-11-01", "3 days ago"); limits the scope to
     *                          students created at or after it
     * @return array{dry_run: bool, scanned: int, created: int, would_create: int, already: int, exceptions: int, new_exceptions: int, skipped: array<string, int>, skipped_total: int, batches: int, batch_sizes: int[], since: ?string, seconds: float}
     */
    public function run(bool $dryRun = false, ?string $since = null): array
    {
        $sinceAt = null;
        if ($since !== null && $since !== '') {
            try {
                $sinceAt = Carbon::parse($since);
            } catch (\Throwable) {
                throw new InvalidArgumentException("قيمة --since غير صالحة: {$since}");
            }
        }

        $started = microtime(true);
        $currentYearId = $this->ledger->currentYearId();
        $stats = [
            'dry_run' => $dryRun, 'scanned' => 0, 'created' => 0, 'would_create' => 0, 'already' => 0,
            'exceptions' => 0, 'new_exceptions' => 0, 'skipped' => [], 'skipped_total' => 0,
            'batches' => 0, 'batch_sizes' => [], 'since' => $sinceAt?->toDateTimeString(), 'seconds' => 0.0,
        ];

        $known = [];
        foreach (['branches', 'study_years', 'academic_years'] as $table) {
            $known[$table] = array_fill_keys(DB::table($table)->pluck('id')->map(fn ($id) => (int) $id)->all(), true);
        }

        $query = DB::table('students')->when($sinceAt, fn ($q) => $q->where('created_at', '>=', $sinceAt));
        $query->orderBy('id')->chunkById(self::BATCH_SIZE, function ($students) use (&$stats, $dryRun, $currentYearId, $known): void {
            $stats['batches']++;
            $stats['batch_sizes'][] = $students->count();
            if ($dryRun) {
                $this->processBatch($students, $stats, true, $currentYearId, $known);
            } else {
                // not an arrow function: it would capture $stats by value and lose the counters
                DB::transaction(function () use ($students, &$stats, $currentYearId, $known): void {
                    $this->processBatch($students, $stats, false, $currentYearId, $known);
                });
            }
        });

        if (! $dryRun && ($stats['created'] > 0 || $stats['new_exceptions'] > 0)) {
            $this->audit->record(new AcademicAuditEvent(
                eventType: 'ENROLLMENT_BACKFILL_RUN',
                entityType: 'enrollment_backfill',
                new: [
                    'created' => $stats['created'], 'already' => $stats['already'], 'skipped' => $stats['skipped_total'],
                    'skipped_by_status' => $stats['skipped'], 'exceptions' => $stats['exceptions'],
                    'batches' => $stats['batches'], 'since' => $stats['since'],
                ],
                description: 'تعبئة سجل القيد السنوي من بيانات الطلاب الحالية',
            ), allowSystemActor: true);
        }

        $stats['seconds'] = round(microtime(true) - $started, 3);

        return $stats;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $students
     * @param  array<string, mixed>  $stats
     */
    private function processBatch($students, array &$stats, bool $dryRun, ?int $currentYearId, array $known): void
    {
        $existing = [];
        foreach (DB::table('student_enrollments')->whereIn('student_id', $students->pluck('id'))->get(['student_id', 'academic_year_id']) as $row) {
            $existing[$row->student_id . ':' . $row->academic_year_id] = true;
        }

        foreach ($students as $student) {
            $stats['scanned']++;
            $skipKey = $this->skipKey($student);
            if ($skipKey !== null) {
                $stats['skipped'][$skipKey] = ($stats['skipped'][$skipKey] ?? 0) + 1;
                $stats['skipped_total']++;

                continue;
            }

            $yearId = (int) ($student->enrolled_academic_year_id ?: $currentYearId);
            $missing = $this->ledger->missingData($student, $yearId, $known);
            if ($missing !== []) {
                $stats['exceptions']++;
                if (! $dryRun && ! $this->exceptionKnown((int) $student->id)) {
                    $this->review->record('BACKFILL_EXCEPTION', 'student', (int) $student->id, [
                        'missing' => $missing, 'academic_status' => $student->academic_status, 'context' => 'backfill',
                    ]);
                    $stats['new_exceptions']++;
                }

                continue;
            }

            if (isset($existing[$student->id . ':' . $yearId])) {
                $stats['already']++;

                continue;
            }
            if ($dryRun) {
                $stats['would_create']++;

                continue;
            }

            $attrs = $this->ledger->attributesFromStudent($student, 'BACKFILL', $yearId);
            $attrs['annual_status'] = self::STATUS_MAP[$student->academic_status];
            $this->ledger->create($attrs, audit: false);
            $existing[$student->id . ':' . $yearId] = true;
            $stats['created']++;
        }
    }

    /** Why a student is not backfilled (null = eligible). Archived files and non-enrolled statuses are reported by name. */
    private function skipKey(object $student): ?string
    {
        if (! empty($student->is_archived)) {
            return 'ARCHIVED';
        }
        $status = (string) ($student->academic_status ?? '');
        if (! isset(self::STATUS_MAP[$status])) {
            return $status === '' ? 'NO_STATUS' : $status;
        }

        return null;
    }

    private function exceptionKnown(int $studentId): bool
    {
        return AcademicReviewItem::query()
            ->where('kind', 'BACKFILL_EXCEPTION')->where('entity_type', 'student')->where('entity_id', $studentId)
            ->exists();
    }
}
