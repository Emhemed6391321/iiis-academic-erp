<?php

namespace Tests\Feature\Marks;

use App\Domain\Rules\Snapshot\RuleSetSnapshot;
use App\Domain\Rules\Validation\RuleSetValidator;
use App\Domain\Rules\Validation\Violation;
use App\Models\Marks\Mark;
use App\Models\RuleSetVersion;
use App\Services\Academic\RuleSetResolver;
use App\Services\Academic\RuleSetVersionService;
use App\Services\Marks\SheetFactory;
use Tests\Unit\Rules\RuleFixtures;

/** Grade 3: a period can hold an exam mark on its own sheet (P1_EXAM, P2_EXAM), opt-in per rule through max_exam. */
class PeriodExamSheetTest extends MarksTestCase
{
    use BuildsSheets;

    private const CODE = 3101;

    private function term(string $key, string $kind, mixed $cw, mixed $exam): array
    {
        return ['key' => $key, 'kind' => $kind, 'label' => $key, 'max_coursework' => $cw, 'max_exam' => $exam, 'min_total' => null, 'min_exam' => null];
    }

    /** @return callable(array<string,mixed>):array<string,mixed> */
    private function splitting(array $p1 = [8, 8], array $p2 = [8, 8]): callable
    {
        return function (array $raw) use ($p1, $p2): array {
            foreach ($raw['rules'] as $i => $rule) {
                if ((int) $rule['subject_id'] === self::CODE && $rule['enrollment_type'] === 'REGULAR') {
                    $raw['rules'][$i]['terms'] = [
                        $this->term('P1', 'PERIOD', $p1[0], $p1[1]),
                        $this->term('P2', 'PERIOD', $p2[0], $p2[1]),
                        $this->term('FINAL', 'EXAM', null, 48),
                    ];
                }
            }

            return $raw;
        };
    }

    private function publishSplit(): void
    {
        $this->actingAs($this->superAdmin());
        $this->version = app(RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($this->draftFromFixture($this->yearId, 'y2018_plus', $this->splitting())));
        $this->openMarksModule();
        $this->openPeriod('P1_EXAM');
        $this->openPeriod('P1_COURSEWORK');
        $this->enrollmentFor($this->branchA, 'REGULAR', 3);
    }

    /** @return string[] */
    private function codesOf(callable $mutate): array
    {
        $snapshot = RuleFixtures::snapshot('y2018_plus', $mutate);

        return array_map(fn (Violation $v) => $v->severity . ':' . $v->code, (new RuleSetValidator())->validate($snapshot));
    }

    public function test_without_the_split_a_period_exam_sheet_is_refused(): void
    {
        $this->readyMarks(['P1_COURSEWORK', 'P1_EXAM']);
        $this->enrollmentFor($this->branchA, 'REGULAR', 3);

        $r = $this->createSheet($this->branchUser('branch_manager'), $this->sheetPayload('P1_EXAM', 3, self::CODE));

        $r->assertStatus(422)->assertJson(['success' => false, 'code' => 'validation', 'message' => SheetFactory::NO_PERIOD_EXAM]);
        $this->assertSame('missing', $r->json('errors.period_exam'));
    }

    public function test_with_the_split_the_exam_and_coursework_sheets_open_with_their_own_caps(): void
    {
        $this->publishSplit();
        $user = $this->branchUser('branch_manager');

        $exam = $this->sheetFor($user, $this->sheetPayload('P1_EXAM', 3, self::CODE));
        $this->assertSame('PERIOD_EXAM', $exam->component);
        $examMarks = Mark::withoutGlobalScopes()->where('mark_sheet_id', $exam->id)->get();
        $this->assertNotEmpty($examMarks);
        foreach ($examMarks as $m) {
            $this->assertEquals(8.0, (float) $m->max_value);
        }

        $cw = $this->sheetFor($user, $this->sheetPayload('P1_COURSEWORK', 3, self::CODE));
        $this->assertSame('PERIOD', $cw->component);
        foreach (Mark::withoutGlobalScopes()->where('mark_sheet_id', $cw->id)->get() as $m) {
            $this->assertEquals(8.0, (float) $m->max_value);
        }
    }

    public function test_limits_for_the_period_exam_component(): void
    {
        $resolver = app(RuleSetResolver::class);
        $this->publishSplit();
        $snapshot = $resolver->effectiveFor($this->yearId);
        $split = $this->subjectByCode(self::CODE);
        $other = $this->subjectByCode(3102);

        $this->assertSame(800, $resolver->limitsFor($snapshot, $split, 'REGULAR', 'PERIOD_EXAM', false, 'P1_EXAM')->max);
        $this->assertSame(800, $resolver->limitsFor($snapshot, $split, 'REGULAR', 'PERIOD_EXAM', false, 'P2_EXAM')->max);
        $this->assertSame(800, $resolver->limitsFor($snapshot, $split, 'REGULAR', 'PERIOD', false, 'P1_COURSEWORK')->max);
        $this->assertSame(0, $resolver->limitsFor($snapshot, $other, 'REGULAR', 'PERIOD_EXAM', false, 'P1_EXAM')->max, 'an un-split rule has no period exam');
    }

    public function test_the_validator_checks_the_period_split(): void
    {
        $correct = $this->codesOf($this->splitting());
        $this->assertNotContains('ERROR:PERIODS_SUM_MISMATCH', $correct);
        $this->assertNotContains('ERROR:PERIOD_COURSEWORK_REQUIRED', $correct);
        $this->assertNotContains('ERROR:TERMS_SUM_MISMATCH', $correct);
        $paths = array_map(fn (Violation $v) => $v->code . "@" . $v->path, (new RuleSetValidator())->validate(RuleFixtures::snapshot("y2018_plus", $this->splitting())));
        $this->assertNotContains('PERIOD_CAP_MISSING@rules.3.3101.REGULAR.max_period', $paths, "period caps stand in for the missing period cap");
        $this->assertContains('PERIOD_CAP_MISSING@rules.3.3102.REGULAR.max_period', $paths, "an un-split subject still warns");

        $this->assertContains('ERROR:PERIODS_SUM_MISMATCH', $this->codesOf($this->splitting([8, 8], [8, 7])));

        $this->assertContains('ERROR:PERIOD_COURSEWORK_REQUIRED', $this->codesOf($this->splitting([null, 8], [8, 8])));
    }

    /** A work sheet opened before the split: version 1 without the split (cap 32), then version 2 with it (work 8, exam 8). */
    private function workSheetOpenedBeforeTheSplit(): \App\Models\Marks\MarkSheet
    {
        $this->readyMarks(['P1_COURSEWORK', 'P1_EXAM']);
        $this->enrollmentFor($this->branchA, 'REGULAR', 3);
        $work = $this->sheetFor($this->branchUser('branch_manager'), $this->sheetPayload('P1_COURSEWORK', 3, self::CODE));
        $this->assertSame(32.0, (float) Mark::withoutGlobalScopes()->where('mark_sheet_id', $work->id)->value('max_value'));

        $this->actingAs($this->superAdmin());
        $v1 = $this->version->id;
        $this->version = app(RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($this->draftFromFixture($this->yearId, 'y2018_plus', $this->splitting(), 2)));
        $this->assertSame(8.0, (float) Mark::withoutGlobalScopes()->where('mark_sheet_id', $work->id)->value('max_value'), 'since 2.45.0 publishing moves the sheet');
        // a sheet left on version 1 by a publish before 2.45.0
        \Illuminate\Support\Facades\DB::table('mark_sheets')->where('id', $work->id)->update(['rule_set_version_id' => $v1]);
        \Illuminate\Support\Facades\DB::table('marks')->where('mark_sheet_id', $work->id)->update(['max_value' => 32]);

        return $work->fresh();
    }

    public function test_an_untouched_work_sheet_takes_the_split_limits_when_the_exam_sheet_opens(): void
    {
        $work = $this->workSheetOpenedBeforeTheSplit();

        $exam = $this->sheetFor($this->branchUser('branch_manager'), $this->sheetPayload('P1_EXAM', 3, self::CODE));

        $this->assertSame(8.0, (float) Mark::withoutGlobalScopes()->where('mark_sheet_id', $exam->id)->value('max_value'));
        $this->assertSame(8.0, (float) Mark::withoutGlobalScopes()->where('mark_sheet_id', $work->id)->value('max_value'));
        $this->assertSame((int) $this->version->id, (int) $work->fresh()->rule_set_version_id);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('system_audit_trails')->where('event_type', 'SHEET_LIMITS_REFRESHED')->count());
    }

    public function test_a_work_sheet_with_marks_keeps_its_limits_and_the_exam_sheet_is_refused(): void
    {
        $work = $this->workSheetOpenedBeforeTheSplit();
        \Illuminate\Support\Facades\DB::table('marks')->where('mark_sheet_id', $work->id)->update(['raw_value' => 30, 'entry_status' => Mark::VALUE]);

        $r = $this->createSheet($this->branchUser('branch_manager'), $this->sheetPayload('P1_EXAM', 3, self::CODE));

        $r->assertStatus(422)->assertJson(['message' => SheetFactory::WORK_SHEET_OLD_LIMITS]);
        $this->assertSame(32.0, (float) Mark::withoutGlobalScopes()->where('mark_sheet_id', $work->id)->value('max_value'));
        $this->assertSame(30.0, (float) Mark::withoutGlobalScopes()->where('mark_sheet_id', $work->id)->value('raw_value'));
        $this->assertSame(0, \App\Models\Marks\MarkSheet::withoutGlobalScopes()->where('period_key', 'P1_EXAM')->count());

        // emptied again, it follows the split and the exam sheet opens
        \Illuminate\Support\Facades\DB::table('marks')->where('mark_sheet_id', $work->id)->update(['raw_value' => null, 'entry_status' => Mark::EMPTY]);
        $this->sheetFor($this->branchUser('branch_manager'), $this->sheetPayload('P1_EXAM', 3, self::CODE));
        $this->assertSame(8.0, (float) Mark::withoutGlobalScopes()->where('mark_sheet_id', $work->id)->value('max_value'));
    }
}
