<?php

namespace Tests\Feature\Results;

use App\Models\Marks\MarkSheet;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\SubjectResult;
use App\Services\Results\Dto\Incomplete;
use App\Services\Results\ResultComputationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * T026: results are derived from APPROVED marks only, through the pure RuleEngine, and stored with the rule version, engine
 * version and inputs hash. Nothing is typed by a person.
 */
class ResultComputationTest extends ResultsTestCase
{
    private function service(): ResultComputationService
    {
        return app(ResultComputationService::class);
    }

    public function test_a_passing_enrollment_is_computed_from_approved_marks_with_full_provenance(): void
    {
        $this->publishBothYears();
        $e = $this->enrollIn($this->yearId, $this->branchA);
        $this->approveLevelMarks($this->branchA, 1, [$e->id => 'pass']);

        $result = $this->service()->computeForEnrollment($e->id, 'FIRST');

        $this->assertInstanceOf(EnrollmentResult::class, $result);
        $this->assertSame('PROMOTED', $result->outcome);
        $this->assertSame('COMPUTED', $result->state);
        $this->assertSame('COMPUTED', $result->source);
        $this->assertSame(app(\App\Services\Academic\RuleSetResolver::class)->effectiveVersion($this->yearId)->id, (int) $result->rule_set_version_id);
        $this->assertSame(ResultComputationService::ENGINE_VERSION, $result->engine_version);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $result->inputs_hash);
        $this->assertGreaterThan(0, (float) $result->percentage);
        $this->assertNotNull($result->grade_band);
        $this->assertSame(0, $result->unexcused_absences);

        $subjects = SubjectResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->get();
        $this->assertCount(12, $subjects, 'level 1 has twelve subjects');
        $this->assertSame(['PASS'], $subjects->pluck('outcome')->unique()->values()->all());
        $first = $subjects->first();
        $this->assertArrayHasKey('percentage', $first->detail);
        $this->assertArrayHasKey('grade_band', $first->detail);
        $this->assertSame($result->inputs_hash, $first->inputs_hash);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'RESULT_COMPUTED')->count());
    }

    public function test_the_applied_raise_is_recorded_in_the_subject_detail(): void
    {
        $this->publishBothYears();
        $e = $this->enrollIn($this->yearId, $this->branchA);
        // subject 1101 (max 80, min 40): coursework 8 + 9, exam 11 + 11 = 39 -> raised by one point to 40
        $this->approveLevelMarks($this->branchA, 1, [$e->id => function (int $code, string $field, float $cap): float {
            if ($code !== 1101) {
                return round($cap * 0.8, 2);
            }

            return $field === 'exam' ? 11.0 : 8.5;
        }]);

        $this->service()->computeForEnrollment($e->id, 'FIRST');

        $row = SubjectResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('subject_id', $this->subjectByCode(1101))->firstOrFail();
        $this->assertSame('PASS', $row->outcome);
        $this->assertTrue($row->detail['raised']);
        $this->assertNotNull($row->detail['raise_detail']);
        $this->assertSame(4000, $row->detail['mark']);
    }

    public function test_an_old_year_is_recomputed_with_its_own_rule_set(): void
    {
        $this->publishBothYears();
        $a = $this->enrollIn($this->yearId, $this->branchA);
        $b = $this->enrollIn($this->yearBId, $this->branchA);
        $this->approveLevelMarks($this->branchA, 1, [$a->id => 'pass']);
        $this->approveLevelMarks($this->branchA, 1, [$b->id => 'pass'], 'REGULAR', $this->yearBId);

        $resolver = app(\App\Services\Academic\RuleSetResolver::class);
        $ra = $this->service()->computeForEnrollment($a->id, 'FIRST');
        $rb = $this->service()->computeForEnrollment($b->id, 'FIRST');

        $this->assertSame($resolver->effectiveVersion($this->yearId)->id, (int) $ra->rule_set_version_id);
        $this->assertSame($resolver->effectiveVersion($this->yearBId)->id, (int) $rb->rule_set_version_id);
        $this->assertNotSame($ra->rule_set_version_id, $rb->rule_set_version_id);

        $before = $ra->fresh()->toArray();
        $this->service()->computeBranch($this->branchA->id, $this->yearBId, 'FIRST'); // recomputing year B leaves year A alone
        $this->assertSame($before, $ra->fresh()->toArray());
    }

    public function test_an_unapproved_sheet_gives_no_final_row_and_names_the_missing_subjects(): void
    {
        $this->publishBothYears();
        $e = $this->enrollIn($this->yearId, $this->branchA);
        $sheets = $this->approveLevelMarks($this->branchA, 1, [$e->id => 'pass']);
        $this->assertNotEmpty($sheets);
        // one sheet goes back to draft: its marks are no longer readable
        $draft = $sheets['1105:S2_EXAM'];
        $draft->forceFill(['status' => MarkSheet::STATUS_DRAFT])->save();

        $result = $this->service()->computeForEnrollment($e->id, 'FIRST');

        $this->assertInstanceOf(Incomplete::class, $result);
        $this->assertSame([$this->subjectByCode(1105)], $result->missingSubjects);
        $this->assertSame(0, EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->count());
        $this->assertSame(0, SubjectResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->count());

        $report = $this->service()->computeBranch($this->branchA->id, $this->yearId, 'FIRST');
        $this->assertSame([], $report->computed);
        $this->assertSame([['enrollment_id' => $e->id, 'missing_subjects' => [$this->subjectByCode(1105)]]], $report->incompleteAsArray());
    }

    public function test_a_blind_student_is_computed_on_eleven_subjects(): void
    {
        $this->publishBothYears();
        $e = $this->enrollIn($this->yearId, $this->branchA);
        DB::table('students')->where('id', $e->student_id)->update(['computer_exempt' => true]);
        $this->approveLevelMarks($this->branchA, 1, [$e->id => 'blind']);

        $result = $this->service()->computeForEnrollment($e->id, 'FIRST');

        $this->assertInstanceOf(EnrollmentResult::class, $result);
        $this->assertSame('PROMOTED', $result->outcome);
        $computer = SubjectResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('subject_id', $this->subjectByCode(1111))->firstOrFail();
        $this->assertSame('EXEMPT', $computer->outcome);
        $this->assertSame(11, SubjectResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('outcome', 'PASS')->count());
        // the exempt subject (80 marks) is out of the total: 880 - 80 = 800 marks, in hundredths
        $this->assertSame(80000, $result->detail['total_max']);
    }

    public function test_computing_twice_is_idempotent_and_a_changed_input_audits_old_to_new(): void
    {
        $this->publishBothYears();
        $e = $this->enrollIn($this->yearId, $this->branchA);
        $sheets = $this->approveLevelMarks($this->branchA, 1, [$e->id => 'pass']);

        $first = $this->service()->computeForEnrollment($e->id, 'FIRST');
        $computedAt = $first->computed_at;
        $auditAfterFirst = DB::table('system_audit_trails')->whereIn('event_type', ['RESULT_COMPUTED', 'RESULT_RECOMPUTED'])->count();

        $this->travel(5)->minutes();
        $again = $this->service()->computeForEnrollment($e->id, 'FIRST');
        $this->assertSame($first->id, $again->id);
        $this->assertEquals($computedAt, $again->fresh()->computed_at, 'an unchanged recomputation writes nothing');
        $this->assertSame($auditAfterFirst, DB::table('system_audit_trails')->whereIn('event_type', ['RESULT_COMPUTED', 'RESULT_RECOMPUTED'])->count());
        $this->assertSame(1, EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->count());
        $this->assertSame(12, SubjectResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->count());

        // a mark of an approved sheet changes (the unlock cycle) -> the recomputation records old -> new
        $oldHash = $first->inputs_hash;
        DB::table('marks')->where('mark_sheet_id', $sheets['1101:S2_EXAM']->id)->where('enrollment_id', $e->id)->update(['raw_value' => 1.0]);
        $changed = $this->service()->computeForEnrollment($e->id, 'FIRST');

        $this->assertNotSame($oldHash, $changed->inputs_hash);
        $entry = DB::table('system_audit_trails')->where('event_type', 'RESULT_RECOMPUTED')->latest('id')->first();
        $this->assertNotNull($entry);
        $payload = json_encode($entry, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString($oldHash, $payload);
        $this->assertStringContainsString($changed->inputs_hash, $payload);
    }

    public function test_the_consolidated_final_round_is_never_computed_on_its_own(): void
    {
        $this->publishBothYears();
        $e = $this->enrollIn($this->yearId, $this->branchA);

        $this->expectException(\InvalidArgumentException::class);
        $this->service()->computeForEnrollment($e->id, 'FINAL');
    }

    public function test_no_endpoint_accepts_a_result_value(): void
    {
        $writes = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if (! preg_match('#^api/v1/(results|rounds|recompute-runs)(/|$)#', $uri)) {
                continue;
            }
            foreach (array_diff($route->methods(), ['GET', 'HEAD']) as $method) {
                $writes[] = "{$method} {$uri}";
            }
        }
        sort($writes);

        // the only writers: compute (system derives everything) and the recompute-run workflow (preview / approve / apply)
        $this->assertSame([
            'POST api/v1/recompute-runs',
            'POST api/v1/recompute-runs/{id}/apply',
            'POST api/v1/recompute-runs/{id}/approve',
            'POST api/v1/results/compute',
        ], array_values(array_filter($writes, fn ($w) => ! str_contains($w, '/rounds/'))));
        foreach ($writes as $w) {
            $this->assertDoesNotMatchRegularExpression('#(set|store|update|edit|override|manual)#i', $w);
        }
    }

    public function test_a_value_posted_to_compute_is_ignored(): void
    {
        $this->publishBothYears();
        $this->openResultsModule();
        $e = $this->enrollIn($this->yearId, $this->branchA);
        $this->approveLevelMarks($this->branchA, 1, [$e->id => 'fail3']);

        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'))
            ->postJson('/api/v1/results/compute', ['year' => $this->yearId, 'round' => 'FIRST', 'branch' => $this->branchA->id, 'outcome' => 'PROMOTED', 'percentage' => 99, 'enrollment_id' => $e->id])
            ->assertOk()->assertJsonPath('data.computed', 1);

        $this->assertSame('SECOND_ROUND', EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->value('outcome'));
    }
}
