<?php

namespace Tests\Feature\Registration;

use PHPUnit\Framework\Attributes\Test;

/**
 * T080 / T083 markup checks (US7 lock UI and US8 exemption badge). The behaviour is covered by the feature tests
 * (CoreDataLockTest, ComputerExemptionTest); these assert that the rendered dashboard carries the hooks the scripts use.
 */
class CoreDataUiMarkupTest extends RegistrationTestCase
{
    private function dashboard(): string
    {
        return $this->withDashboardScript($this->actingAs($this->managerA)->get('/')->assertOk()->getContent());
    }

    #[Test]
    public function the_edit_modal_handles_the_core_lock_and_offers_the_request_path(): void
    {
        $html = $this->dashboard();

        $this->assertStringContainsString("data.code === 'CORE_DATA_LOCKED' || data.code === 'REASON_REQUIRED'", $html, 'the save flow reads both lock codes');
        $this->assertStringContainsString('submitCoreChangeRequest()', $html);
        $this->assertStringContainsString('/api/v1/students/${studentId}/core-change-requests', $html);
        $this->assertStringContainsString('data-core-lock', $html, 'the lock box is rendered inside the edit form');
        $this->assertStringContainsString('data-core-request', $html);
        $this->assertStringContainsString('data-core-save-with-reason', $html);
        $this->assertStringContainsString("payload.reason = this.editStudentModal.coreLock.reason.trim();", $html);
    }

    #[Test]
    public function the_central_queue_shows_the_old_and_new_values(): void
    {
        $html = $this->dashboard();

        $this->assertStringContainsString('centralQ.detail.diff', $html);
    }

    #[Test]
    public function the_student_file_shows_the_computer_exemption_badge(): void
    {
        $html = $this->dashboard();

        $this->assertStringContainsString('data-computer-exempt', $html);
        $this->assertStringContainsString('معفى من الحاسوب', $html);
    }

    #[Test]
    public function the_review_step_explains_the_blind_report_requirement(): void
    {
        $html = $this->dashboard();

        $this->assertStringContainsString('data-reg-blind-note', $html);
        $this->assertStringContainsString('PDF موقّع', $html);
    }

    #[Test]
    public function the_deadline_banner_partial_is_included_in_the_dashboard(): void
    {
        $html = $this->dashboard();

        $this->assertStringContainsString('id="deadline-banners"', $html);
        $this->assertStringContainsString('/api/v1/deadline-banners', $html);
    }
}
