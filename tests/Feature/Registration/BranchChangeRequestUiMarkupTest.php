<?php

namespace Tests\Feature\Registration;

use PHPUnit\Framework\Attributes\Test;

/**
 * R-3 UI side: the existing buttons sfChangeStatus and sfChangeStudyType never show a raw error for USE_REQUEST_FLOW.
 * They file the central request with the reason the user typed and report «رُفع الطلب (رقم …) للإدارة العامة».
 */
class BranchChangeRequestUiMarkupTest extends RegistrationTestCase
{
    private function block(string $from, string $to): string
    {
        $js = (string) file_get_contents(resource_path('views/dashboard/modals/scripts.blade.php'));
        $start = strpos($js, $from);
        $end = strpos($js, $to, $start === false ? 0 : $start);
        $this->assertNotFalse($start, "{$from} exists");
        $this->assertNotFalse($end, "{$to} follows it");

        return substr($js, $start, $end - $start);
    }

    #[Test]
    public function sf_change_status_files_the_central_request_when_the_branch_is_routed_r3(): void
    {
        $fn = $this->block('async sfChangeStatus()', 'async sfChangeStudyType()');

        $this->assertStringContainsString("data.code === 'USE_REQUEST_FLOW'", $fn);
        $this->assertStringContainsString('/api/v1/student-workflow/submit', $fn);
        $this->assertStringContainsString('reason: f.reason', $fn, 'the reason the user typed is sent');
        $this->assertStringContainsString('رُفع الطلب (رقم', $fn);
        $this->assertStringContainsString('للإدارة العامة', $fn);
    }

    #[Test]
    public function sf_change_study_type_files_the_central_request_when_the_branch_is_routed_r3(): void
    {
        $fn = $this->block('async sfChangeStudyType()', 'async sfTransferStudent()');

        $this->assertStringContainsString("data.code === 'USE_REQUEST_FLOW'", $fn);
        $this->assertStringContainsString('/api/v1/student-workflow/submit', $fn);
        $this->assertStringContainsString('studyTypeReason', $fn, 'the reason the user typed is sent');
        $this->assertStringContainsString('رُفع الطلب (رقم', $fn);
        $this->assertStringContainsString('للإدارة العامة', $fn);
    }

    #[Test]
    public function the_dashboard_renders_the_study_type_and_status_buttons_r3(): void
    {
        $html = $this->actingAs($this->managerA)->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('sfChangeStatus()', $html);
        $this->assertStringContainsString('sfChangeStudyType()', $html);
    }
}
