<?php

namespace Tests\Feature\Rollover;

use App\Models\Results\EnrollmentResult;
use App\Models\StudentEnrollment;
use App\Services\Results\ResultHistoryReader;
use Illuminate\Support\Facades\DB;

/** Years imported from the old records (no previous_enrollment_id link) count towards "failed two years in a row". */
class ImportedHistoryFailsTest extends RolloverTestCase
{
    private function unlinked(StudentEnrollment $e): StudentEnrollment
    {
        DB::table('student_enrollments')->where('id', $e->id)->update(['previous_enrollment_id' => null]);

        return $e->fresh();
    }

    private function previousOf(StudentEnrollment $e): ?StudentEnrollment
    {
        return StudentEnrollment::withoutGlobalScopes()->where('student_id', $e->student_id)->where('id', '!=', $e->id)->first();
    }

    public function test_an_imported_failed_year_then_a_live_fail_is_two_in_a_row_and_blocks_the_rollover(): void
    {
        $e = $this->unlinked($this->enrolledAfter(['REPEAT'], 'REPEAT'));
        DB::table('student_enrollments')->where('student_id', $e->student_id)->update(['source' => 'IMPORT']);
        $this->release($this->branchA);

        $this->assertSame(2, app(ResultHistoryReader::class)->consecutiveFails($e, 'REPEAT'));
        $rows = collect($this->actingAs($this->director())->getJson("/api/v1/rollover/preview?branch={$this->branchA->id}&from_year={$this->yearId}&to_year={$this->yearBId}")->assertOk()->json('data.rows'))->keyBy('source_enrollment_id');
        $this->assertSame('TWO_CONSECUTIVE_FAILS', $rows[$e->id]['block_reason']);
        $this->assertFalse($rows[$e->id]['history_unknown']);
    }

    public function test_an_imported_pass_then_a_live_fail_is_one(): void
    {
        $e = $this->unlinked($this->enrolledAfter(['PROMOTED'], 'REPEAT'));

        $this->assertSame(1, app(ResultHistoryReader::class)->consecutiveFails($e, 'REPEAT'));
    }

    public function test_a_voided_or_rolled_back_imported_year_is_ignored(): void
    {
        $e = $this->unlinked($this->enrolledAfter(['REPEAT'], 'REPEAT'));
        $old = $this->previousOf($e);
        $reader = app(ResultHistoryReader::class);
        $this->assertSame(2, $reader->consecutiveFails($e, 'REPEAT'));

        DB::table('enrollment_results')->where('enrollment_id', $old->id)->update(['import_voided_at' => now()]);
        $this->assertSame(1, $reader->consecutiveFails($e, 'REPEAT'));

        DB::table('enrollment_results')->where('enrollment_id', $old->id)->update(['import_voided_at' => null]);
        DB::table('student_enrollments')->where('id', $old->id)->update(['voided_at' => now()]);
        $this->assertSame(1, $reader->consecutiveFails($e, 'REPEAT'));
    }

    public function test_a_branch_transfer_between_years_is_still_counted(): void
    {
        $e = $this->unlinked($this->enrolledAfter(['REPEAT'], 'REPEAT'));
        $old = $this->previousOf($e);
        DB::table('student_enrollments')->where('id', $old->id)->update(['branch_id' => $this->branchB->id]);
        DB::table('enrollment_results')->where('enrollment_id', $old->id)->update(['branch_id' => $this->branchB->id]);

        $this->assertSame(2, app(ResultHistoryReader::class)->consecutiveFails($e, 'REPEAT'));
    }
}
