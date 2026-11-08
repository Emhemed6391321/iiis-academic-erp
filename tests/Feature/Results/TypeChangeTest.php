<?php

namespace Tests\Feature\Results;

use App\Models\Results\EnrollmentChangeRequest as Change;
use App\Models\Results\RolloverItem;
use App\Models\StudentEnrollment;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Academic\EnrollmentLedger;
use App\Services\Rollover\RolloverPlanner;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fingerprint;

/**
 * T069: the planner proposes REGULAR -> INTISAB after two failed years / two dropouts / a fail and a dropout (no age check, nothing changes
 * until the branch submits and HQ approves); manual conversions in both directions need approval + an AD- number and keep the previous type
 * in history; refused while the previous year is not rolled over; the Intisab enrollment is created anew each year by the rollover.
 */
class TypeChangeTest extends EnrollmentChangeTestCase
{
    /** A student whose previous year ($prev) and current year ($cur) were each FAIL or DROPOUT, born so young that no Intisab age could be met. */
    private function twoYears(string $prev, string $cur): StudentEnrollment
    {
        $ledger = app(EnrollmentLedger::class);
        $oldYear = (int) DB::table('academic_years')->where('code', '2030-2031')->value('id')
            ?: $this->yearWithPolicy('2030-2031', fn (array $raw) => $this->withRepeatLimit(($this->policyA())($raw)));
        $this->actingAs($this->superAdmin());
        $student = $this->enrollStudent($this->branchA, ['birth_date' => '2017-01-01']);
        $make = function (int $yearId, ?StudentEnrollment $previous, string $kind) use ($ledger, $student): StudentEnrollment {
            $e = $ledger->create([
                'student_id' => $student->id, 'academic_year_id' => $yearId, 'study_year_id' => $this->level(1)->id, 'branch_id' => $this->branchA->id,
                'enrollment_type' => 'REGULAR', 'source' => 'MANUAL', 'previous_enrollment_id' => $previous?->id,
            ]);
            if ($kind === 'DROPOUT') {
                $ledger->changeStatus($e, 'DISCONTINUED', 'انقطاع الطالب عن الدراسة طوال العام');
            } else {
                $this->storeResult($e, 'REPEAT', 'FINAL');
            }

            return $e;
        };

        return $make($this->yearId, $make($oldYear, null, $prev), $cur);
    }

    private function suggestions(): \Illuminate\Support\Collection
    {
        return Change::withoutGlobalScopes()->where('type', 'TYPE_CHANGE')->where('origin', 'AUTO_SUGGESTED')->get();
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function patterns(): array
    {
        return [
            'two fails' => ['FAIL', 'FAIL'], 'two dropouts' => ['DROPOUT', 'DROPOUT'],
            'fail then dropout' => ['FAIL', 'DROPOUT'], 'dropout then fail' => ['DROPOUT', 'FAIL'],
        ];
    }

    /** @dataProvider patterns */
    #[\PHPUnit\Framework\Attributes\DataProvider('patterns')]
    public function test_the_planner_proposes_the_conversion_without_an_age_check_and_changes_nothing(string $prev, string $cur): void
    {
        $e = $this->twoYears($prev, $cur);
        $this->release($this->branchA);
        $before = Fingerprint::take(['students', 'student_enrollments', 'enrollment_status_changes', 'administrative_requests']);

        $this->plan();

        $rows = $this->suggestions();
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame('SUGGESTED', $row->status);
        $this->assertSame((int) $e->id, (int) $row->enrollment_id);
        $this->assertSame('INTISAB', $row->payload['target_type']);
        $this->assertNull($row->administrative_request_id, 'no central request exists before the branch submits');
        $this->assertSame($before, Fingerprint::take(['students', 'student_enrollments', 'enrollment_status_changes', 'administrative_requests']), 'a proposal changes nothing');
        $this->assertSame('REGULAR', $e->fresh()->enrollment_type);
    }

    public function test_a_single_fail_or_a_pass_is_not_proposed_and_replanning_adds_no_duplicate(): void
    {
        $this->enrolledAfter(['PROMOTED'], 'REPEAT');
        $this->enrolledAfter(['REPEAT'], 'PROMOTED');
        $both = $this->twoYears('FAIL', 'FAIL');
        $this->release($this->branchA);

        $run = $this->plan();
        $this->assertCount(1, $this->suggestions());
        app(RolloverPlanner::class)->plan($run);
        $this->assertCount(1, $this->suggestions(), 'idempotent');
        $this->assertSame((int) $both->id, (int) $this->suggestions()->first()->enrollment_id);
    }

    public function test_a_preview_proposes_nothing(): void
    {
        $this->twoYears('FAIL', 'FAIL');
        $this->release($this->branchA);

        app(RolloverPlanner::class)->preview($this->branchA->id, $this->yearId, $this->yearBId);

        $this->assertCount(0, $this->suggestions());
    }

    public function test_the_branch_submits_the_proposal_hq_approves_and_the_next_year_row_has_the_new_type(): void
    {
        $e = $this->twoYears('FAIL', 'FAIL');
        $this->release($this->branchA);
        $this->plan();
        $proposal = $this->suggestions()->first();

        $listed = $this->actingAs($this->manager())->getJson('/api/v1/enrollment-changes/suggested')->assertOk()->json('data.rows');
        $this->assertSame([(int) $proposal->id], array_column($listed, 'id'));
        $this->assertSame('رسوب عامين متتاليين', $listed[0]['suggestion_label']);

        $id = (int) $this->submit('TYPE_CHANGE', $e)->assertStatus(201)->json('data.id');
        $this->assertSame((int) $proposal->id, $id, 'the proposal itself is submitted, not a second row');
        $this->assertSame('PENDING_HQ', $this->change($id)->status);
        $this->assertNull(StudentEnrollment::withoutGlobalScopes()->where('student_id', $e->student_id)->where('academic_year_id', $this->yearBId)->first());

        $decision = (string) $this->decideChange($id)->assertOk()->json('data.decision_number');
        $this->assertMatchesRegularExpression('/^AD-\d{4}-\d{6}$/', $decision);
        $this->assertNull(StudentEnrollment::withoutGlobalScopes()->where('student_id', $e->student_id)->where('academic_year_id', $this->yearBId)->first(), 'approval alone has no effect');

        $this->applyChange($id)->assertOk();
        $new = StudentEnrollment::withoutGlobalScopes()->where('student_id', $e->student_id)->where('academic_year_id', $this->yearBId)->firstOrFail();
        $this->assertSame('INTISAB', $new->enrollment_type);
        $this->assertSame((int) $e->id, (int) $new->previous_enrollment_id);
        $this->assertSame('ENROLLED', $new->annual_status);
        $this->assertSame('REGULAR', $e->fresh()->enrollment_type, 'the previous type stays in history');
        $this->assertSame((int) $new->id, (int) $this->change($id)->resulting_enrollment_id);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function directions(): array
    {
        return ['regular to intisab' => ['REGULAR', 'INTISAB'], 'intisab to regular' => ['INTISAB', 'REGULAR']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('directions')]
    public function test_a_manual_conversion_needs_approval_and_keeps_the_previous_type(string $from, string $to): void
    {
        $e = $this->fresh($from);
        $old = $e->fresh()->only(['enrollment_type', 'annual_status', 'study_year_id']);

        $id = (int) $this->submit('TYPE_CHANGE', $e, ['target_type' => $to])->assertStatus(201)->json('data.id');
        $this->assertNull($this->change($id)->resulting_enrollment_id);
        $this->applyChange($id)->assertStatus(409); // not approved yet

        $this->decideChange($id)->assertOk();
        $this->applyChange($id)->assertOk();

        $new = StudentEnrollment::withoutGlobalScopes()->findOrFail($this->change($id)->resulting_enrollment_id);
        $this->assertSame($to, $new->enrollment_type);
        $this->assertSame((int) $this->yearBId, (int) $new->academic_year_id);
        $this->assertSame($old, $e->fresh()->only(['enrollment_type', 'annual_status', 'study_year_id']), 'the old row is history');
        $this->assertSame($from, $e->fresh()->enrollment_type);
        $this->assertSame(1, DB::table('administrative_decisions')->where('decision_type', 'NEXT_YEAR_TYPE_CHANGE')->count());
    }

    public function test_the_target_type_must_differ_from_the_current_one(): void
    {
        $this->submit('TYPE_CHANGE', $this->fresh('REGULAR'), ['target_type' => 'REGULAR'])->assertStatus(422);
        $this->submit('TYPE_CHANGE', $this->fresh('REGULAR'), [])->assertStatus(422);
    }

    public function test_a_student_who_passed_is_converted_into_the_next_level_by_default(): void
    {
        $e = $this->enrolled('PROMOTED', 1);
        $id = $this->approved('TYPE_CHANGE', $e, ['target_type' => 'INTISAB', 'age_exception_note' => 'استثناء بعد دراسة الحالة']);
        $this->applyChange($id)->assertOk();

        $new = StudentEnrollment::withoutGlobalScopes()->findOrFail($this->change($id)->resulting_enrollment_id);
        $this->assertSame((int) $this->level(2)->id, (int) $new->study_year_id);
    }

    public function test_the_request_is_refused_while_the_previous_year_rollover_is_incomplete(): void
    {
        $e = $this->fresh();
        app(AcademicYearLifecycleService::class)->activate($this->yearB());

        $this->submit('TYPE_CHANGE', $e, ['target_type' => 'INTISAB'])->assertStatus(422)->assertJsonPath('code', 'blocked');
        $this->assertSame(0, Change::withoutGlobalScopes()->count());
    }

    public function test_the_rollover_keeps_the_converted_row_and_does_not_block_the_student(): void
    {
        $e = $this->twoYears('FAIL', 'FAIL');
        $this->release($this->branchA);
        $run = $this->plan();
        $this->assertSame('BLOCKED', $this->item($e)->outcome, 'two failed years block the rollover until the conversion (FR-032)');

        $this->applyChange($this->approved('TYPE_CHANGE', $e))->assertOk();
        app(RolloverPlanner::class)->plan($run);
        $this->assertSame(RolloverItem::OUTCOME_REPEAT, $this->item($e)->outcome);
        $this->finish($this->startRun($run));

        $rows = StudentEnrollment::withoutGlobalScopes()->where('student_id', $e->student_id)->where('academic_year_id', $this->yearBId)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('INTISAB', $rows->first()->enrollment_type);
        $this->assertSame('DONE', $this->item($e)->status);
        $this->assertSame((int) $rows->first()->id, (int) $this->item($e)->target_enrollment_id);
    }

    public function test_an_intisab_enrollment_is_created_anew_each_year_by_the_rollover(): void
    {
        $e = $this->enrolled('PROMOTED', 1, 'INTISAB');
        $this->release($this->branchA);

        $this->finish($this->startRun($this->plan()));

        $next = StudentEnrollment::withoutGlobalScopes()->where('student_id', $e->student_id)->where('academic_year_id', $this->yearBId)->firstOrFail();
        $this->assertSame('INTISAB', $next->enrollment_type);
        $this->assertSame('PROVISIONAL', $next->annual_status, 'renewal is confirmed by the branch (FR-029)');
        $this->assertNotSame((int) $e->id, (int) $next->id);
    }
}
