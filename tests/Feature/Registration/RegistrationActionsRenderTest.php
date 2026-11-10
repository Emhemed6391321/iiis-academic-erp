<?php

namespace Tests\Feature\Registration;

use Tests\Support\AcademicTestCase;

/** The deadline-alert settings form and the resubmit button of a rejected file are on the dashboard and call their endpoints. */
class RegistrationActionsRenderTest extends AcademicTestCase
{
    public function test_deadline_alert_form_is_rendered_with_its_endpoint(): void
    {
        $html = $this->actingAs($this->superAdmin())->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('data-ac-form="deadline-alerts"', $html);
        $this->assertStringContainsString('تنبيه اقتراب نهاية النافذة', $html);
        $this->assertStringContainsString('/api/v1/settings/deadline-alerts', $html);
        $this->assertStringContainsString('تفعيل التنبيه', $html);
    }

    public function test_resubmit_button_is_rendered_on_the_student_file(): void
    {
        $html = $this->actingAs($this->superAdmin())->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('إعادة رفع الطلب', $html);
        $this->assertStringContainsString('/resubmit-exceptional', $html);
        $this->assertStringContainsString('سبب إعادة الرفع', $html);
    }
}
