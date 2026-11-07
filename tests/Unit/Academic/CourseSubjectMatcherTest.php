<?php

namespace Tests\Unit\Academic;

use App\Services\Academic\CourseSubjectMatcher;
use PHPUnit\Framework\TestCase;

/** T047 (pure part) / research R8: course -> subject matching by code prefix + level, then normalised name; never guesses. */
class CourseSubjectMatcherTest extends TestCase
{
    private const PREFIXES = ['QRN' => 1, 'FQH' => 4, 'USL' => 5, 'LNG' => 9];

    /** @return list<array{id:int, official_code:?int, level:int, names:list<string>}> */
    private function subjects(): array
    {
        return [
            ['id' => 11, 'official_code' => 1101, 'level' => 1, 'names' => ['القرآن الكريم وأحكام التجويد', 'القرآن الكريم وأحكامه']],
            ['id' => 14, 'official_code' => 1104, 'level' => 1, 'names' => ['الفقه']],
            ['id' => 24, 'official_code' => 2104, 'level' => 2, 'names' => ['الفقه']],
            ['id' => 19, 'official_code' => 1109, 'level' => 1, 'names' => ['الدراسات اللغوية']],
        ];
    }

    private function matcher(): CourseSubjectMatcher
    {
        return new CourseSubjectMatcher(self::PREFIXES);
    }

    public function test_prefix_and_level_select_the_official_subject(): void
    {
        $r = $this->matcher()->match('QRN101', 1, 'القرآن وأحكام التجويد', $this->subjects());
        $this->assertSame(['status' => 'MATCHED', 'subject_id' => 11, 'method' => 'PREFIX'], $r);
    }

    public function test_same_prefix_on_another_level_resolves_to_that_level(): void
    {
        $r = $this->matcher()->match('FQH201', 2, 'الفقه', $this->subjects());
        $this->assertSame(24, $r['subject_id']);
    }

    public function test_unknown_prefix_falls_back_to_normalised_name_within_the_level(): void
    {
        $r = $this->matcher()->match('ZZZ101', 1, 'الدراسات اللغويّة', $this->subjects());
        $this->assertSame(['status' => 'MATCHED', 'subject_id' => 19, 'method' => 'NAME'], $r);
    }

    public function test_name_match_never_crosses_levels(): void
    {
        $r = $this->matcher()->match('ZZZ301', 3, 'الفقه', $this->subjects());
        $this->assertSame('UNMATCHED', $r['status']);
    }

    public function test_two_subjects_with_the_same_name_in_a_level_are_ambiguous(): void
    {
        $subjects = [
            ['id' => 1, 'official_code' => null, 'level' => 3, 'names' => ['منهج']],
            ['id' => 2, 'official_code' => null, 'level' => 3, 'names' => ['مَنْهَج']],
        ];
        $r = $this->matcher()->match('ZZZ301', 3, 'منهج', $subjects);
        $this->assertSame('AMBIGUOUS', $r['status']);
        $this->assertArrayNotHasKey('subject_id', $r);
    }

    public function test_unknown_course_is_unmatched_and_never_linked(): void
    {
        $r = $this->matcher()->match('ZZZ101', 1, 'مادة غير معروفة', $this->subjects());
        $this->assertSame(['status' => 'UNMATCHED'], $r);
    }
}
