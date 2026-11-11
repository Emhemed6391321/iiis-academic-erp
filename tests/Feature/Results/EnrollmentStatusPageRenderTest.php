<?php

namespace Tests\Feature\Results;

/** The «الحالة السنوية» page: shown only with the permission, in Arabic, and wired to its endpoint and the shared student lookup. */
class EnrollmentStatusPageRenderTest extends EnrollmentChangeTestCase
{
    public function test_the_page_renders_for_the_office_director_with_its_labels_and_endpoints(): void
    {
        $page = $this->actingAs($this->director())->get('/enrollment-status')->assertOk()->getContent();

        foreach (['الحالة السنوية', 'اختيار الطالب', 'حالة القيد في كل عام', 'الحالة الجديدة', 'السبب', 'حفظ', 'مقيد', 'موقوف', 'منقطع'] as $label) {
            $this->assertStringContainsString($label, $page, $label);
        }
        $this->assertStringContainsString('/api/v1/enrollment-status/', $page);
        $this->assertStringContainsString('student-lookup', $page);
        $this->assertStringContainsString('/js/student-lookup.js', $page);
        $this->assertStringNotContainsString('value="GRADUATED"', $page);
    }

    public function test_the_page_is_closed_without_the_permission(): void
    {
        $this->actingAs($this->manager())->get('/enrollment-status')->assertForbidden();
    }

    public function test_the_sidebar_link_shows_only_with_the_permission(): void
    {
        $this->assertStringContainsString('data-results-nav="enrollment-status"', $this->actingAs($this->director())->get('/')->assertOk()->getContent());
        $this->assertStringNotContainsString('data-results-nav="enrollment-status"', $this->actingAs($this->manager())->get('/')->assertOk()->getContent());
    }
}
