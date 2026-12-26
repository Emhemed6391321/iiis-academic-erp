<?php

namespace App\Services\Reports;

use App\Models\ReportRun;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * FR-022: exporting or printing a NAMED list (passed, failed, top students, zeros, absence with names) always leaves a
 * `report_runs` row (is_named_list) and a protected AuditLedger entry (actor, filters, row count, format) BEFORE any byte of the
 * file exists. If the audit cannot be written the whole call fails and no file is produced; the run row rolls back with it
 * (the ledger's exception propagates, Constitution IV: an audit failure fails the action). The exporters and the print views call
 * `export()`, never produce the file first.
 */
class NamedListAuditor
{
    public const NAMED_CODES = ['lists.passed', 'lists.failed', 'lists.branch-marks', 'top-students', 'admin.zeros', 'admin.absence', 'admin.outliers', 'admin.struggling', 'admin.dropout-risk', 'lists.failed-subjects', 'lists.exhausted-years', 'lists.suspended', 'lists.exceptional-year'];

    public function __construct(private readonly AuditLedger $ledger) {}

    /** @param  array<string, mixed>  $filters */
    public function record(User $user, string $reportCode, array $filters, int $rowCount, string $format, int $durationMs = 0): ReportRun
    {
        if (! in_array($reportCode, self::NAMED_CODES, true)) {
            throw new InvalidArgumentException("التقرير {$reportCode} ليس قائمة اسمية.");
        }

        return DB::transaction(function () use ($user, $reportCode, $filters, $rowCount, $format, $durationMs) {
            $run = ReportRun::create([
                'user_id' => $user->id, 'report_code' => $reportCode, 'filters' => $filters, 'format' => $format,
                'row_count' => $rowCount, 'duration_ms' => $durationMs, 'is_named_list' => true,
            ]);
            $entryId = $this->ledger->record(new AuditRecord(
                eventType: 'REPORT_NAMED_LIST_EXPORTED', entityType: 'report_run', entityId: $run->id,
                new: ['report' => $reportCode, 'filters' => $filters, 'row_count' => $rowCount, 'format' => $format],
                actorId: $user->id, branchId: isset($filters['branch_id']) ? (int) $filters['branch_id'] : null,
                description: 'تصدير أو طباعة قائمة اسمية',
            ));
            DB::table('report_runs')->where('id', $run->id)->update(['audit_entry_id' => $entryId]); // the run row is append-only for models; this link is set once, inside the same transaction

            return $run->refresh();
        });
    }

    /**
     * Audit first, then produce the file.
     *
     * @template T
     *
     * @param  array<string, mixed>  $filters
     * @param  callable(): T  $produce
     * @return T
     */
    public function export(User $user, string $reportCode, array $filters, int $rowCount, string $format, callable $produce): mixed
    {
        $this->record($user, $reportCode, $filters, $rowCount, $format);

        return $produce();
    }
}
