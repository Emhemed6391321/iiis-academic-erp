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
        // a page reached by a link inside the frame is not loaded a second time when it reports its address
        $this->assertStringContainsString('$store.frame.url !== $store.frame.shown', $html);
        $this->assertStringContainsString('frame.shown = d.path', (string) file_get_contents(public_path('js/nav-tools.js')));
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

    /** 2.28.0: the sidebar is beside every page, also when the page is opened from a link, in a new tab, or reloaded. */
    public function test_a_service_page_opened_on_its_own_moves_into_the_dashboard(): void
    {
        $partial = (string) file_get_contents(resource_path('views/partials/service-page.blade.php'));
        $this->assertStringContainsString("location.replace('/?section=service_frame&open=' + encodeURIComponent(location.pathname + location.search))", $partial);

        $html = $this->actingAs($this->superAdmin(), 'web')->get('/?section=service_frame&open=' . urlencode('/marks/sheets'))->assertOk()->getContent();
        $this->assertStringContainsString('service_frame', $html);

        // every address a service page can have is one the dashboard frame accepts, or the page would send the user to an empty dashboard
        $nav = (string) file_get_contents(public_path('js/nav-tools.js'));
        $this->assertSame(1, preg_match('~var FRAMED = /(.+)/;~', $nav, $m));
        $framed = '~' . str_replace('\\/', '/', $m[1]) . '~';
        $pages = 0;
        foreach (app('router')->getRoutes() as $route) {
            if (!in_array('GET', $route->methods(), true) || str_starts_with($route->uri(), 'api/')) {
                continue;
            }
            if (preg_match('~^(marks|results|rounds|releases|appeals|enrollment-changes|enrollment-status|rollover|teachers|books|videos|warehouse|tasks)(/|$)~', $route->uri())) {
                $pages++;
                $this->assertMatchesRegularExpression($framed, '/' . $route->uri());
            }
        }
        $this->assertGreaterThan(20, $pages);
    }
}
