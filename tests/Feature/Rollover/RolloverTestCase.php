<?php

namespace Tests\Feature\Rollover;

use App\Models\BackupLedger;
use App\Models\Branch;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Models\Results\RolloverItem;
use App\Models\Results\RolloverRun;
use App\Models\RuleSetVersion;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\Academic\EnrollmentLedger;
use App\Services\Rollover\RolloverExecutor;
use App\Services\Rollover\RolloverRunService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Results\ResultsTestCase;

/**
 * Feature 005 US7 fixtures. Year A ($this->yearId, policy A) rolls into year B ($this->yearBId). Results are stored rows (the factory),
 * not computed ones: the rollover only READS centrally approved results, so the fixtures start from there. Both years' policies tolerate
 * two failed years in a row for REGULAR (the limit is data of the year, never of the code under test).
 */
abstract class RolloverTestCase extends ResultsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->publishRulesFor($this->yearId, fn (array $raw) => $this->withRepeatLimit(($this->policyA())($raw)));
        $this->publishRulesFor($this->yearBId, fn (array $raw) => $this->withRepeatLimit(($this->policyB())($raw)));
        $this->openResultsModule();
    }

    /** @param array<string, mixed> $raw @return array<string, mixed> */
    protected function withRepeatLimit(array $raw): array
    {
        $raw['policy']['repeat']['max_consecutive_by_type'] = ['REGULAR' => 2, 'INTISAB' => null];

        return $raw;
    }

    private ?User $cachedDirector = null;

    protected function director(): User
    {
        return $this->cachedDirector ??= $this->hqDirector();
    }

    // ------------------------------------------------------------------ results and releases

    protected function storeResult(StudentEnrollment $e, string $outcome, string $round = 'FIRST', string $state = 'APPROVED'): EnrollmentResult
    {
        return EnrollmentResult::factory()->create([
            'enrollment_id' => $e->id, 'branch_id' => $e->branch_id, 'academic_year_id' => $e->academic_year_id, 'round' => $round,
            'outcome' => $outcome, 'state' => $state,
            'rule_set_version_id' => RuleSetVersion::query()->whereHas('ruleSet', fn ($q) => $q->where('academic_year_id', $e->academic_year_id))->orderByDesc('version_no')->value('id'),
        ]);
    }

    protected function release(Branch $branch, ?int $yearId = null, string $round = 'FIRST', string $state = 'CENTRAL_APPROVED'): ResultRelease
    {
        return ResultRelease::withoutGlobalScopes()->create([
            'branch_id' => $branch->id, 'academic_year_id' => $yearId ?? $this->yearId, 'round' => $round, 'state' => $state,
        ]);
    }

    /** A verified backup ledger row: a real file whose SHA-256 matches. */
    protected function backup(?Carbon $at = null, string $content = 'backup-fixture'): BackupLedger
    {
        $dir = storage_path('app/testing-backups');
        File::ensureDirectoryExists($dir);
        $path = $dir . '/rollover-' . bin2hex(random_bytes(4)) . '.bak';
        file_put_contents($path, $content . $at);

        return BackupLedger::create([
            'disk' => 'local', 'file_name' => basename($path), 'file_path' => $path, 'file_size_bytes' => filesize($path),
            'sha256_checksum' => hash_file('sha256', $path), 'type' => 'manual', 'status' => 'completed',
            'completed_at' => $at ?? now(), 'created_at' => $at ?? now(),
        ]);
    }

    // ------------------------------------------------------------------ enrollments

    /** A student's enrollment in $yearId at $level with a stored FIRST-round result and (optionally) an earlier year chained to it. */
    protected function enrolled(string $outcome, int $level = 1, string $type = 'REGULAR', ?Branch $branch = null, ?int $yearId = null): StudentEnrollment
    {
        $e = $this->enrollIn($yearId ?? $this->yearId, $branch ?? $this->branchA, $type, $level);
        $this->storeResult($e, $outcome);

        return $e;
    }

    /**
     * An enrollment whose student FAILED the $previous years before it (oldest first), each year with a stored FINAL-style result.
     *
     * @param  string[]  $previous  outcomes of earlier years
     */
    protected function enrolledAfter(array $previous, string $outcome, int $level = 1, string $type = 'REGULAR'): StudentEnrollment
    {
        $ledger = app(EnrollmentLedger::class);
        $student = null;
        $prev = null;
        $startYear = 2031 - count($previous);
        foreach ($previous as $i => $prevOutcome) {
            $code = ($startYear + $i) . '-' . ($startYear + $i + 1);
            $yearId = (int) DB::table('academic_years')->where('code', $code)->value('id') ?: $this->yearWithPolicy($code, fn (array $raw) => $this->withRepeatLimit(($this->policyA())($raw)));
            $this->actingAs($this->superAdmin());
            $student ??= $this->enrollStudent($this->branchA, ['study_type' => $type]);
            $prev = $ledger->create([
                'student_id' => $student->id, 'academic_year_id' => $yearId, 'study_year_id' => $this->level($level)->id,
                'branch_id' => $this->branchA->id, 'enrollment_type' => $type, 'source' => 'MANUAL', 'previous_enrollment_id' => $prev?->id,
            ]);
            $this->storeResult($prev, $prevOutcome, 'FINAL');
        }
        $this->actingAs($this->superAdmin());
        $student ??= $this->enrollStudent($this->branchA, ['study_type' => $type]);
        $e = $ledger->create([
            'student_id' => $student->id, 'academic_year_id' => $this->yearId, 'study_year_id' => $this->level($level)->id,
            'branch_id' => $this->branchA->id, 'enrollment_type' => $type, 'source' => 'MANUAL', 'previous_enrollment_id' => $prev?->id,
        ]);
        $this->storeResult($e, $outcome);

        return $e;
    }

    // ------------------------------------------------------------------ run helpers

    protected function runs(): RolloverRunService
    {
        return app(RolloverRunService::class);
    }

    protected function plan(?Branch $branch = null): RolloverRun
    {
        return $this->runs()->create($this->director(), ($branch ?? $this->branchA)->id, $this->yearId, $this->yearBId, null, null);
    }

    protected function startRun(RolloverRun $run, ?User $by = null): RolloverRun
    {
        $this->backup();

        return $this->runs()->start($by ?? $this->director(), $run, 'قرار ترحيل الفرع إلى العام الجديد');
    }

    /** Advances until nothing is pending. */
    protected function finish(RolloverRun $run): RolloverRun
    {
        $guard = 0;
        do {
            $progress = app(RolloverExecutor::class)->advance($run, 4000);
        } while ($progress['pending'] > 0 && ++$guard < 200);

        return $run->fresh();
    }

    protected function item(StudentEnrollment $source): RolloverItem
    {
        return RolloverItem::withoutGlobalScopes()->where('source_enrollment_id', $source->id)->firstOrFail();
    }

    /** The standard cohort: promoted, repeater, graduate, all approved. */
    protected function cohortWorld(): array
    {
        $w = [
            'promoted' => $this->enrolled('PROMOTED', 1),
            'repeat' => $this->enrolled('REPEAT', 1),
            'graduate' => $this->enrolled('GRADUATED', 3),
        ];
        $this->release($this->branchA);

        return $w;
    }
}
