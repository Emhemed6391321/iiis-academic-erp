<?php

namespace Tests\Feature\Results;

use App\Contracts\Marks\SheetRosterResolver;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Services\Marks\DefaultSheetRosterResolver;
use App\Services\Results\RoundSheetRosterResolver;
use App\Support\Marks\MarkSheetKey;
use Tests\Feature\Marks\BuildsSheets;

/**
 * T040: the roster of a second-round / special / supplementary sheet is exactly the confirmed (enrollment, subject) pairs, so
 * 004 creates marks only for the subjects a student has to sit (004 FR-010) and no special case lives in 004.
 */
class RoundSheetRosterTest extends ResultsTestCase
{
    use BuildsRounds;
    use BuildsSheets;

    private function key(int $code, string $round, int $yearId = null): MarkSheetKey
    {
        return new MarkSheetKey($this->branchA->id, $yearId ?? $this->yearId, $this->level(1)->id, $this->subjectByCode($code), 'SECOND_ROUND', $round);
    }

    private function openRoundPeriod(int $yearId): void
    {
        $this->openMarksModule();
        $this->openPeriod('SECOND_ROUND', $yearId);
    }

    public function test_the_container_binds_the_round_resolver_over_004s_interface(): void
    {
        $this->assertInstanceOf(RoundSheetRosterResolver::class, app(SheetRosterResolver::class));
    }

    public function test_first_round_sheets_keep_the_default_roster(): void
    {
        $this->publishBothYears();
        $set = $this->firstRound($this->branchA, ['pass' => 'pass', 'fail' => 'fail1']);
        $key = new MarkSheetKey($this->branchA->id, $this->yearId, $this->level(1)->id, $this->subjectByCode(1101), 'S1_EXAM', 'FIRST');

        $this->assertEquals(
            (new DefaultSheetRosterResolver)->enrollmentsFor($key)->pluck('id')->all(),
            app(SheetRosterResolver::class)->enrollmentsFor($key)->pluck('id')->all(),
        );
        $this->assertCount(2, app(SheetRosterResolver::class)->enrollmentsFor($key));
        $this->assertNotEmpty($set);
    }

    public function test_only_confirmed_pairs_are_on_a_round_sheet(): void
    {
        $this->publishBothYears();
        $set = $this->firstRound($this->branchA, ['one' => 'fail1', 'three' => 'fail3', 'pass' => 'pass', 'proposed' => 'fail1']);
        $this->rounds()->propose($this->branchA->id, $this->yearId);
        $this->rounds()->confirm($this->branchA->id, $this->yearId, null, [$this->assignment($set['one'])->id, $this->assignment($set['three'])->id]);

        $resolver = app(SheetRosterResolver::class);
        $this->assertEqualsCanonicalizing([$set['one']->id, $set['three']->id], $resolver->enrollmentsFor($this->key(1101, 'SECOND'))->pluck('id')->all(), 'a PROPOSED assignment is not on the sheet');
        $this->assertSame([$set['three']->id], $resolver->enrollmentsFor($this->key(1102, 'SECOND'))->pluck('id')->all());
        $this->assertSame([], $resolver->enrollmentsFor($this->key(1105, 'SECOND'))->pluck('id')->all(), 'a subject nobody failed has an empty roster');
        $this->assertSame([], $resolver->enrollmentsFor($this->key(1101, 'SPECIAL'))->pluck('id')->all(), 'the round of the assignment matters');

        $this->assignment($set['three'])->forceFill(['status' => 'CANCELLED', 'cancelled_reason' => 'x'])->save();
        $this->assertSame([], $resolver->enrollmentsFor($this->key(1102, 'SECOND'))->pluck('id')->all(), 'a cancelled assignment leaves the sheet');
    }

    public function test_a_sheet_opened_through_004_has_marks_only_for_the_confirmed_subjects(): void
    {
        $this->publishBothYears();
        $set = $this->firstRound($this->branchA, ['one' => 'fail1', 'three' => 'fail3', 'pass' => 'pass']);
        $this->confirmAll($this->branchA);
        $this->openRoundPeriod($this->yearId);
        $user = $this->branchUser('branch_manager');

        $s1101 = $this->sheetFor($user, $this->sheetPayload('SECOND_ROUND', 1, 1101, ['round' => 'SECOND']));
        $s1102 = $this->sheetFor($user, $this->sheetPayload('SECOND_ROUND', 1, 1102, ['round' => 'SECOND']));

        $this->assertEqualsCanonicalizing([$set['one']->id, $set['three']->id], Mark::withoutGlobalScopes()->where('mark_sheet_id', $s1101->id)->pluck('enrollment_id')->all());
        $this->assertSame([$set['three']->id], Mark::withoutGlobalScopes()->where('mark_sheet_id', $s1102->id)->pluck('enrollment_id')->all());
    }

    public function test_a_special_exam_sheet_follows_the_central_approval_path_of_the_rules(): void
    {
        $this->publishBothYears();
        $set = $this->firstRound($this->branchA, ['x' => 'absent_excused'], $this->yearBId); // year B sends excused absence to the special exam
        $this->confirmAll($this->branchA, $this->yearBId);
        $this->openRoundPeriod($this->yearId);
        $this->openPeriod('SECOND_ROUND', $this->yearBId);
        $user = $this->branchUser('branch_manager');

        $sheet = $this->sheetFor($user, $this->sheetPayload('SECOND_ROUND', 1, 1101, ['round' => 'SPECIAL', 'academic_year_id' => $this->yearBId]));

        $this->assertSame('SPECIAL', $sheet->round);
        $this->assertTrue((bool) $sheet->requires_central);
        $this->assertSame([$set['x']->id], Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->pluck('enrollment_id')->all());
    }

    public function test_a_supplementary_sheet_is_impossible_while_the_round_is_disabled(): void
    {
        $this->publishBothYears(); // supplementary.enabled = false in the seeded policy
        $this->firstRound($this->branchA, ['fail' => 'fail1']);
        $this->openRoundPeriod($this->yearId);
        $user = $this->branchUser('branch_manager');

        $response = $this->createSheet($user, $this->sheetPayload('SECOND_ROUND', 1, 1101, ['round' => 'SUPPLEMENTARY']));

        $response->assertStatus(422);
        $this->assertSame(0, MarkSheet::withoutGlobalScopes()->where('round', 'SUPPLEMENTARY')->count());
    }

    public function test_an_enabled_supplementary_round_respects_the_subject_limit(): void
    {
        $year = $this->yearWithPolicy('2034-2035', function (array $raw): array {
            $raw['policy']['supplementary'] = ['enabled' => true, 'max_subjects' => 1];

            return $raw;
        });
        $set = $this->firstRound($this->branchA, ['two' => 'fail3'], $year);
        $this->confirmAll($this->branchA, $year);
        $e = $set['two'];
        // second round: fails two subjects (1101, 1102) and passes the third
        $this->roundMark($this->branchA, $e, 1101, 1.0);
        $this->roundMark($this->branchA, $e, 1102, 1.0);
        $this->roundMark($this->branchA, $e, 1103, $this->examMax(1103, $year) * 0.8);
        app(\App\Services\Results\ResultComputationService::class)->computeBranch($this->branchA->id, $year, 'SECOND');
        $report = $this->rounds()->propose($this->branchA->id, $year);

        $this->assertNull($this->assignment($e, 'SUPPLEMENTARY'), 'two failed subjects exceed supplementary.max_subjects = 1');
        $this->assertSame(0, $report['created']);
    }

    public function test_an_enabled_supplementary_round_takes_a_student_within_the_limit(): void
    {
        $year = $this->yearWithPolicy('2034-2035', function (array $raw): array {
            $raw['policy']['supplementary'] = ['enabled' => true, 'max_subjects' => 1];

            return $raw;
        });
        $set = $this->firstRound($this->branchA, ['one' => 'fail1'], $year);
        $this->confirmAll($this->branchA, $year);
        $e = $set['one'];
        $this->roundMark($this->branchA, $e, 1101, 1.0);
        app(\App\Services\Results\ResultComputationService::class)->computeBranch($this->branchA->id, $year, 'SECOND');
        $this->rounds()->propose($this->branchA->id, $year);
        $this->rounds()->confirm($this->branchA->id, $year);

        $a = $this->assignment($e, 'SUPPLEMENTARY');
        $this->assertSame(['POLICY_SUPPLEMENTARY', 'CONFIRMED', [1101]], [$a->reason, $a->status, $this->assignedCodes($a)]);
        $this->assertSame([$e->id], app(SheetRosterResolver::class)->enrollmentsFor($this->key(1101, 'SUPPLEMENTARY', $year))->pluck('id')->all());
    }
}
