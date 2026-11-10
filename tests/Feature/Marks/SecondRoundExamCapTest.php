<?php

namespace Tests\Feature\Marks;

use App\Services\Academic\RuleSetResolver;
use Tests\TestCase;
use Tests\Unit\Rules\RuleFixtures;

/** Client decision 2026-11-10: the rule's second-round exam cap bounds the entry of a second-round mark. */
class SecondRoundExamCapTest extends TestCase
{
    private const SUBJECT = 1101;

    private function limits(array $set, bool $secondRound)
    {
        $snapshot = RuleFixtures::snapshot('y2018_plus', function (array $raw) use ($set): array {
            foreach ($set as $field => $value) {
                $raw = RuleFixtures::setRule($raw, self::SUBJECT, 'REGULAR', $field, $value);
            }

            return $raw;
        });

        return app(RuleSetResolver::class)->limitsFor($snapshot, self::SUBJECT, 'REGULAR', 'EXAM', $secondRound);
    }

    public function test_the_cap_bounds_the_second_round_only(): void
    {
        $this->assertSame(4000, $this->limits(['second_round_max_exam' => 40], true)->max);
        $this->assertSame(5600, $this->limits(['second_round_max_exam' => 40], false)->max);
    }

    public function test_an_empty_cap_leaves_the_exam_maximum(): void
    {
        $this->assertSame(5600, $this->limits([], true)->max);
    }

    public function test_the_second_round_minimum_is_shown_for_the_second_round(): void
    {
        $this->assertSame(3000, $this->limits(['second_round_exam_min' => 30], true)->min);
    }
}
