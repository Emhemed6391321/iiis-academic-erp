<?php

namespace Tests\Feature\Reports;

use App\Models\Results\ResultRelease;

/** The enrollment type filter reaches the lists, the struggling report and the student counts. */
class EnrollmentTypeFilterTest extends ReportsTestCase
{
    private function fetch(string $path, array $q = [])
    {
        return $this->actingAs($this->hq())->getJson('/api/v1/reports/' . $path . '?' . http_build_query($q + ['academic_year_id' => $this->yearId, 'branch_id' => $this->branchA->id]));
    }

    public function test_student_counts_follow_the_enrollment_type(): void
    {
        $this->makeResult($this->branchA, ['type' => 'REGULAR']);
        $this->makeResult($this->branchA, ['type' => 'REGULAR']);
        $this->makeResult($this->branchA, ['type' => 'INTISAB']);

        $this->assertSame(3, $this->fetch('admin/student-counts')->json('data.totals.total'));
        $this->assertSame(2, $this->fetch('admin/student-counts', ['enrollment_type' => 'REGULAR'])->json('data.totals.total'));
        $this->assertSame(1, $this->fetch('admin/student-counts', ['enrollment_type' => 'INTISAB'])->json('data.totals.total'));
    }

    public function test_the_passed_list_follows_the_enrollment_type(): void
    {
        $this->makeResult($this->branchA, ['type' => 'REGULAR', 'name' => 'نظامي']);
        $this->makeResult($this->branchA, ['type' => 'INTISAB', 'name' => 'منتسب']);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);

        $this->assertCount(2, $this->fetch('lists/passed')->assertOk()->json('data.rows'));
        $rows = $this->fetch('lists/passed', ['enrollment_type' => 'INTISAB'])->assertOk()->json('data.rows');
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('منتسب', $rows[0]['student_name']);
    }

    public function test_struggling_follows_the_enrollment_type(): void
    {
        [$s1, $s2] = $this->subjectIds(2);
        $this->makeResult($this->branchA, ['stat' => 'FAILED', 'type' => 'REGULAR', 'subjects' => [$s1 => 'FAIL', $s2 => 'FAIL']]);
        $this->makeResult($this->branchA, ['stat' => 'FAILED', 'type' => 'INTISAB', 'subjects' => [$s1 => 'FAIL', $s2 => 'FAIL']]);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);

        $this->assertCount(2, $this->fetch('admin/struggling')->assertOk()->json('data.rows'));
        $this->assertCount(1, $this->fetch('admin/struggling', ['enrollment_type' => 'REGULAR'])->assertOk()->json('data.rows'));
    }
}
