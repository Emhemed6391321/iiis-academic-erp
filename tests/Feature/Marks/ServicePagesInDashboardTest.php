<?php

namespace Tests\Feature\Marks;

use Tests\Support\AcademicTestCase;

/** Client request 2026-11-10: the service pages open inside the dashboard, next to the sidebar, with the shared modern style. */
class ServicePagesInDashboardTest extends AcademicTestCase
{
    public function test_the_dashboard_holds_the_service_frame(): void
    {
        $html = $this->actingAs($this->superAdmin(), 'web')->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('data-service-frame-section', $html);
        $this->assertStringContainsString('data-service-frame', $html);
    }

    public function test_every_marks_page_carries_the_shared_style_but_the_print_page_does_not(): void
    {
        foreach (glob(resource_path('views/marks/*.blade.php')) as $file) {
            $content = (string) file_get_contents($file);
            if (basename($file) === 'review-print.blade.php') {
                $this->assertStringNotContainsString("@include('partials.service-page')", $content, 'the print page keeps its print layout');
                continue;
            }
            $this->assertStringContainsString("@include('partials.service-page')", $content, basename($file) . ' lacks the shared style');
        }
    }

    public function test_the_shared_style_hides_only_the_back_link_inside_the_frame(): void
    {
        $partial = (string) file_get_contents(resource_path('views/partials/service-page.blade.php'));

        $this->assertStringContainsString('html.in-frame .bar a[href="/"]', $partial);
        $this->assertStringContainsString("window.self !== window.top", $partial);
    }
}
