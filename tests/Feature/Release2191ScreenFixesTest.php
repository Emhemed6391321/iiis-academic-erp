<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * 2.19.1: three screen fixes found while filming the training videos.
 * - «تشغيل المحاكاة» was disabled on first open: ac.busy had no simulator key.
 * - The permissions matrix still described the studies password (removed in 2.18.4) and showed four old locked screens
 *   as «معطّلة» while the modules were open in «وحدات النظام».
 * - The studies hub still called the term card «صحيفة».
 */
class Release2191ScreenFixesTest extends TestCase
{
    public function test_every_busy_flag_starts_false(): void
    {
        $js = file_get_contents(public_path('js/academic-structure.js'));
        $this->assertSame(1, preg_match('/busy: \{([^}]*)\}/', $js, $m));
        preg_match_all("/acBegin\('([a-z]+)'\)/", $js, $screens);
        foreach (array_unique($screens[1]) as $screen) {
            $this->assertStringContainsString("$screen: false", $m[1], "busy.$screen must start false");
        }
        $this->assertStringContainsString('simulator: false', $m[1]);
    }

    public function test_the_matrix_drops_the_password_box_and_the_old_module_switches(): void
    {
        $view = file_get_contents(resource_path('views/dashboard/sections/matrix.blade.php'));
        $this->assertStringNotContainsString('كلمة سر القسم', $view);
        $this->assertStringNotContainsString('تفعيل الوحدات وتعطيلها', $view);
        $this->assertStringNotContainsString('toggleModuleLock', $view);
        $this->assertStringContainsString('data-matrix-modules-note', $view);
        $this->assertStringContainsString('«وحدات النظام»', $view);
    }

    public function test_the_studies_hub_calls_the_term_documents_cards(): void
    {
        $view = file_get_contents(resource_path('views/dashboard/sections/studies_hub.blade.php'));
        $this->assertStringNotContainsString('صحيفة الفصل الأول', $view);
        $this->assertStringContainsString('بطاقة الفصل الأول وبطاقة الفترة الأولى', $view);
    }
}
