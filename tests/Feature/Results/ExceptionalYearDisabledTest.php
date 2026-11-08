<?php

namespace Tests\Feature\Results;

/** T063 (policy side): a year whose policy leaves the exceptional year disabled refuses the request, whatever the student's history. */
class ExceptionalYearDisabledTest extends EnrollmentChangeTestCase
{
    protected function withRepeatLimit(array $raw): array
    {
        $raw = parent::withRepeatLimit($raw);
        $raw['policy']['repeat']['exceptional_year'] = ['enabled' => false, 'count' => 0, 'then' => 'CONVERT_TO_INTISAB'];

        return $raw;
    }

    public function test_a_disabled_exceptional_year_is_refused(): void
    {
        $this->submit('EXCEPTIONAL_YEAR', $this->failedTwice())->assertStatus(422)->assertJsonPath('code', 'not_eligible');
    }
}
