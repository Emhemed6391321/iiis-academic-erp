<?php

namespace Tests\Feature\Results;

use App\Models\Student;
use App\Services\Academic\RuleSetResolver;
use App\Services\Results\ResultLabels;
use App\Support\Modules\FeatureSwitch;

/**
 * The end-of-year marks sheet (term-marks sheet=YEAR): every student of the branch level with the centrally approved first-round
 * result, the registration number, the grade band and the result.
 */
class YearEndSheetTest extends ResultsTestCase
{
    use BuildsAppeals;

    public function test_the_year_end_sheet_prints_the_approved_result_with_the_registration_number_and_the_grade(): void
    {
        $s = $this->announcedWorld();
        FeatureSwitch::set('official_documents', true);
        $url = '/api/v1/documents/sheets/term-marks?' . http_build_query([
            'sheet' => 'YEAR', 'year' => $this->yearId, 'level' => $s['pass']->study_year_id, 'branch_id' => $this->branchA->id,
        ]);

        $html = $this->actingAs($this->superAdmin())->get($url)->assertOk()->getContent();

        $this->assertStringContainsString('كشف درجات نهاية العام الدراسي', $html);
        $this->assertStringContainsString('رقم القيد', $html);
        $this->assertStringContainsString('التقدير', $html);
        foreach (['pass', 'fail1'] as $key) {
            $this->assertStringContainsString((string) Student::withoutGlobalScopes()->find($s[$key]->student_id)->academic_number, $html);
        }
        $this->assertStringContainsString(ResultLabels::outcome('PROMOTED'), $html);
        $this->assertStringContainsString(ResultLabels::outcome('SECOND_ROUND'), $html);
        $bands = array_map(fn ($b) => $b->label, app(RuleSetResolver::class)->effectiveFor($this->yearId)->policy->gradeBands);
        $this->assertTrue(collect($bands)->contains(fn ($label) => str_contains($html, '<td>' . $label . '</td>')), 'a grade band is printed');
        $this->assertStringNotContainsString('">—</td>', $html, 'every student has an approved result');
    }
}
