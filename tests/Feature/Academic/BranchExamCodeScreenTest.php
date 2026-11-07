<?php

namespace Tests\Feature\Academic;

use Illuminate\Support\Facades\File;
use Tests\Support\AcademicTestCase;

/** T118: the exam-code entry panel in the branches directory is rendered only for branch_exam_codes.manage. */
class BranchExamCodeScreenTest extends AcademicTestCase
{
    private const MARK = 'data-ac-write="branch-exam-codes"';

    public function test_general_manager_sees_the_exam_code_control(): void
    {
        $html = $this->actingAs($this->superAdmin())->get('/')->assertOk()->getContent();

        $this->assertStringContainsString(self::MARK, $html);
        $this->assertStringContainsString('تعديل الرمز الامتحاني', $html);
        $this->assertStringContainsString('acSaveExamCode(r)', $html);
    }

    public function test_branch_manager_does_not_get_the_control(): void
    {
        $html = $this->actingAs($this->userWithRole('branch_manager', $this->branchA))->get('/')->assertOk()->getContent();

        $this->assertStringNotContainsString(self::MARK, $html);
        $this->assertStringNotContainsString('acSaveExamCode', $html);
    }

    public function test_script_validates_the_range_and_calls_the_endpoint(): void
    {
        $js = File::get(public_path('js/academic-structure.js'));

        $this->assertStringContainsString("'/branch-exam-codes'", $js);
        $this->assertStringContainsString("'/branch-exam-codes/' + row.id", $js);
        $this->assertStringContainsString('201', $js);
        $this->assertStringContainsString('320', $js);
    }
}
