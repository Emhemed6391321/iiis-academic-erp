<?php

namespace Tests\Feature\Results;

use App\Domain\Rules\Support\Decimal;
use App\Models\Results\SubjectResult;
use App\Services\Results\EloquentResultsReadModel;
use App\Services\Results\ResultComputationService;

/** Client decision M-13: a re-sat subject totals coursework + second-round exam; the first-round exam is excluded but kept and displayed. */
class ResitExcludesFirstExamTest extends ResultsTestCase
{
    use BuildsRounds;

    // detail figures are stored as mark x 100 (Decimal::MARK_SCALE), so the expected values are scaled the same way

    private function row(int $enrollmentId, string $round, int $code): SubjectResult
    {
        return SubjectResult::withoutGlobalScopes()->where('enrollment_id', $enrollmentId)->where('round', $round)->where('subject_id', $this->subjectByCode($code))->firstOrFail();
    }

    private function resat(): array
    {
        $this->publishBothYears();
        $e = $this->firstRound($this->branchA, ['fail' => 'fail1'])['fail'];
        $this->confirmAll($this->branchA);
        $mark = $this->examMax(1101, $this->yearId) * 0.8;
        $this->roundMark($this->branchA, $e, 1101, $mark);
        app(ResultComputationService::class)->computeForEnrollment($e->id, 'SECOND');

        return [$e, $mark];
    }

    /** Client decision 2026-11-10: the rule's second-round pass mark judges the re-sat subject; the other subjects keep the first-round one. */
    public function test_the_second_round_pass_mark_of_the_rule_judges_the_resat_subject_only(): void
    {
        [$e] = $this->resat();
        $resat = $this->subjectByCode(1101);
        $this->assertSame('PASS', $this->row($e->id, 'SECOND', 1101)->outcome);

        $version = \App\Models\RuleSetVersion::query()->whereHas('ruleSet', fn ($q) => $q->where('academic_year_id', $this->yearId))->where('status', 'PUBLISHED')->firstOrFail();
        $raw = $version->snapshot;
        foreach ($raw['rules'] as $i => $rule) {
            if ($rule['enrollment_type'] === 'REGULAR' && in_array((int) $rule['subject_id'], [$resat, $this->subjectByCode(1102)], true)) {
                $raw['rules'][$i]['second_round_min_mark'] = $rule['max_mark'];
            }
        }
        app(ResultComputationService::class)->computeForEnrollment($e->id, 'SECOND', app(\App\Services\Academic\RuleSetSnapshotBuilder::class)->hydrate($version, $raw, 'test'));

        $this->assertSame('FAIL', $this->row($e->id, 'SECOND', 1101)->outcome);
        $this->assertSame('PASS', $this->row($e->id, 'SECOND', 1102)->outcome, 'a subject not re-sat keeps the first-round pass mark');
    }

    public function test_total_is_coursework_plus_round_exam_and_the_first_exam_contributes_nothing(): void
    {
        [$e, $mark] = $this->resat();
        $first = $this->row($e->id, 'FIRST', 1101)->detail;
        $second = $this->row($e->id, 'SECOND', 1101)->detail;

        $this->assertEqualsWithDelta($first['coursework'], $second['coursework'], 0.001, 'coursework is kept');
        $sum = $second['coursework'] + $mark * Decimal::MARK_SCALE;
        $this->assertEqualsWithDelta($sum, $second['coursework'] + $second['exam'], 0.001, 'coursework + second-round exam');
        $this->assertEqualsWithDelta($sum, $second['mark'], $second['max'] * 0.01, 'total = that sum (only the rule rounding may differ)');
        $this->assertEqualsWithDelta($mark * Decimal::MARK_SCALE, $second['exam'], 0.001);
        $this->assertGreaterThan($first['exam'], $second['exam'], 'the first exam (failed) is not part of the total');
        $this->assertLessThan($first['coursework'] + $first['exam'] + $second['exam'], $second['mark'], 'first and second exams are never added');
    }

    public function test_the_first_round_exam_is_kept_and_marked_excluded_on_the_resat_subject_only(): void
    {
        [$e, $mark] = $this->resat();
        $first = $this->row($e->id, 'FIRST', 1101)->detail;

        foreach (['SECOND', 'FINAL'] as $round) {
            $x = $this->row($e->id, $round, 1101)->detail['first_round_exam'] ?? null;
            $this->assertNotNull($x, "$round row exposes the excluded first exam");
            $this->assertEqualsWithDelta($first['exam'], $x['value'], 0.001);
            $this->assertTrue($x['excluded']);
            $this->assertSame('FIRST', $x['round']);
            $this->assertEqualsWithDelta($mark * Decimal::MARK_SCALE, $x['replaced_by'], 0.001);
            $this->assertArrayNotHasKey('first_round_exam', $this->row($e->id, $round, 1102)->detail, 'other subjects unchanged');
        }
        $this->assertArrayNotHasKey('first_round_exam', $first, 'the first round row stays untouched');
    }

    public function test_the_read_model_exposes_the_excluded_first_exam_for_documents(): void
    {
        [$e] = $this->resat();
        $rows = collect(iterator_to_array(app(EloquentResultsReadModel::class)->subjectRows($e->id, 'SECOND'), false));
        $resat = $rows->firstWhere('subject_id', $this->subjectByCode(1101));
        $this->assertTrue($resat['first_round_exam']['excluded']);
        $this->assertNotNull($resat['first_round_exam']['value']);
        $this->assertNull($rows->firstWhere('subject_id', $this->subjectByCode(1102))['first_round_exam']);
    }

    public function test_api_and_page_show_the_excluded_first_exam_beside_the_counted_second_round_exam(): void
    {
        [$e] = $this->resat();
        $this->openResultsModule();
        $officer = $this->resultsUser('branch_exams_officer', $this->branchA);

        $rounds = collect($this->actingAs($officer)->getJson("/api/v1/results/enrollments/{$e->id}")->assertOk()->json('data.results'));
        $second = collect($rounds->firstWhere('round', 'SECOND')['subjects'])->firstWhere('subject_id', $this->subjectByCode(1101));
        $this->assertTrue($second['detail']['first_round_exam']['excluded']);

        $this->actingAs($officer)->get("/results/enrollments/{$e->id}")->assertOk()->assertSee('مُلغى من الاحتساب');
    }
}
