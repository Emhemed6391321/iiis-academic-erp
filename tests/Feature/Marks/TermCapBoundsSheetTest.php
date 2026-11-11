<?php

namespace Tests\Feature\Marks;

use App\Services\Academic\RuleSetResolver;
use Tests\TestCase;
use Tests\Unit\Rules\RuleFixtures;

/**
 * Local rehearsal 2026-11-11: a semester sheet accepted marks up to the whole-year cap, the result engine then
 * refused them (MARK_EXCEEDS_MAX). The cell of a term sheet is bounded by that term's cap.
 */
class TermCapBoundsSheetTest extends TestCase
{
    private const SUBJECT = 1101;

    private function snapshot()
    {
        return RuleFixtures::snapshot('y2018_plus', fn (array $raw): array => $raw);
    }

    private function rule()
    {
        foreach ($this->snapshot()->rules as $bySubject) {
            if (isset($bySubject[self::SUBJECT]['REGULAR'])) {
                return $bySubject[self::SUBJECT]['REGULAR'];
            }
        }
        $this->fail('fixture rule missing');
    }

    private function term(string $key)
    {
        foreach ($this->rule()->terms as $term) {
            if ($term->key === $key) {
                return $term;
            }
        }
        $this->fail("fixture term {$key} missing");
    }

    public function test_a_semester_sheet_is_bounded_by_the_semester_cap(): void
    {
        $resolver = app(RuleSetResolver::class);
        $s1 = $this->term('S1');
        $this->assertNotNull($s1->maxExam);
        $this->assertLessThan($this->rule()->maxExam, $s1->maxExam, 'the fixture must split the exam over terms');

        $this->assertSame($s1->maxExam, $resolver->limitsFor($this->snapshot(), self::SUBJECT, 'REGULAR', 'EXAM', false, 'S1_EXAM')->max);
        $this->assertSame($s1->maxCoursework, $resolver->limitsFor($this->snapshot(), self::SUBJECT, 'REGULAR', 'COURSEWORK', false, 'S1_COURSEWORK')->max);
        $this->assertSame($this->term('S2')->maxExam, $resolver->limitsFor($this->snapshot(), self::SUBJECT, 'REGULAR', 'EXAM', false, 'S2_EXAM')->max);
    }

    public function test_without_a_period_or_in_the_second_round_the_year_cap_stays(): void
    {
        $resolver = app(RuleSetResolver::class);
        $this->assertSame($this->rule()->maxExam, $resolver->limitsFor($this->snapshot(), self::SUBJECT, 'REGULAR', 'EXAM')->max);
        $this->assertSame($this->rule()->maxExam, $resolver->limitsFor($this->snapshot(), self::SUBJECT, 'REGULAR', 'EXAM', true, 'SECOND_ROUND')->max);
        $this->assertSame($this->rule()->maxExam, $resolver->limitsFor($this->snapshot(), self::SUBJECT, 'REGULAR', 'EXAM', false, 'NO_SUCH_PERIOD')->max);
    }

    public function test_the_sheet_page_reads_the_approve_flag_the_server_sends(): void
    {
        $page = (string) file_get_contents(resource_path('views/marks/sheet.blade.php'));
        $this->assertStringContainsString('this.sheet.can_approve = !!body.data.can_approve', $page);
    }

    public function test_the_import_modal_count_line_is_guarded_before_any_import(): void
    {
        $page = (string) file_get_contents(resource_path('views/dashboard/sections/students.blade.php'));
        $this->assertStringNotContainsString('x-show="batchImportModal.results.errors_count', $page);
    }
}
