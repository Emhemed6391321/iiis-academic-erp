<?php

namespace Tests\Feature\Marks;

use App\Support\Modules\FeatureSwitch;
use DOMDocument;
use DOMElement;

/** The super_admin module-switch panel (admin settings) and the read-only legacy grades page. */
class ModuleSwitchAndLegacyPagesTest extends MarksTestCase
{
    private function dom(string $html): DOMDocument
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();

        return $dom;
    }

    private function assertNotHidden(DOMDocument $dom, string $id): void
    {
        $node = $dom->getElementById($id);
        $this->assertNotNull($node, "#{$id} exists");
        for ($p = $node; $p instanceof DOMElement; $p = $p->parentNode) {
            foreach (['hidden', 'x-if', 'x-cloak'] as $attr) {
                $this->assertFalse($p->hasAttribute($attr), "<{$p->tagName}> above #{$id} has {$attr}");
            }
            $this->assertDoesNotMatchRegularExpression('/display\s*:\s*none/i', $p->getAttribute('style'));
        }
    }

    public function test_super_admin_sees_the_module_switch_panel_with_reason_and_confirmation(): void
    {
        $html = $this->actingAs($this->superAdmin())->get('/')->assertOk()->getContent();

        foreach (['module-switches-panel', 'module-switch-confirm', 'module-switch-reason'] as $id) {
            $this->assertStringContainsString('id="' . $id . '"', $html, $id);
        }
        foreach (['وحدات النظام (فتح وإغلاق)', 'مفتوحة', 'مغلقة', 'فتح الوحدة', 'إغلاق الوحدة', 'سبب التغيير (إلزامي)', 'تأكيد التنفيذ'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        $this->assertStringContainsString('/api/v1/system/feature-switches', $html);
        // no x-if / hidden wrapper above the panel (the tab visibility is the panel's own x-show)
        $panel = $this->dom($html)->getElementById('module-switches-panel');
        $this->assertNotNull($panel);
        for ($p = $panel->parentNode; $p instanceof DOMElement; $p = $p->parentNode) {
            $this->assertFalse($p->hasAttribute('x-if'), 'no x-if above the panel');
            $this->assertFalse($p->hasAttribute('hidden'));
        }
    }

    public function test_other_roles_do_not_get_the_panel(): void
    {
        foreach (['hq_exams_director', 'branch_manager'] as $role) {
            $user = $this->userWithRole($role, $role === 'branch_manager' ? $this->branchA : null);
            $html = $this->actingAs($user)->get('/')->assertOk()->getContent();
            $this->assertStringNotContainsString('module-switches-panel', $html, $role);
            $this->assertStringNotContainsString('modules-tab-button', $html, $role);
        }
    }

    public function test_legacy_page_is_closed_while_the_module_is_closed(): void
    {
        $this->assertNotSame(200, $this->actingAs($this->userWithRole('hq_exams_director'))->get('/marks/legacy')->status());
        // 2.18.5: the general manager sees a closed module to prepare it
        $this->actingAs($this->superAdmin())->get('/marks/legacy')->assertOk();
    }

    public function test_legacy_page_requires_the_marks_view_permission(): void
    {
        FeatureSwitch::set('marks_entry', true);
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA))->get('/marks/legacy')->assertOk();
        $this->assertNotSame(200, $this->actingAs($this->userWithRole('hq_it_office', null))->get('/marks/legacy')->status());
    }

    public function test_legacy_page_hq_gets_the_branch_filter_and_branch_users_are_fixed(): void
    {
        FeatureSwitch::set('marks_entry', true);

        $hq = $this->actingAs($this->superAdmin())->get('/marks/legacy')->assertOk()->getContent();
        foreach (['الدرجات القديمة (للقراءة)', 'للقراءة فقط', 'العام الدراسي', 'الطالب', 'المقرر', 'الدرجات', 'dir="rtl"'] as $text) {
            $this->assertStringContainsString($text, $hq, $text);
        }
        $this->assertStringContainsString('/api/v1/marks/legacy/years', $hq);
        $this->assertStringContainsString('/api/v1/marks/legacy/grades', $hq);
        $this->assertStringContainsString('id="filter-branch"', $hq);
        $this->assertStringContainsString($this->branchA->name, $hq);
        $this->assertStringContainsString($this->branchB->name, $hq);
        $dom = $this->dom($hq);
        foreach (['legacy-filters', 'legacy-grades', 'legacy-readonly-notice'] as $id) {
            $this->assertNotHidden($dom, $id);
        }

        $branch = $this->actingAs($this->userWithRole('branch_manager', $this->branchA))->get('/marks/legacy')->assertOk()->getContent();
        $this->assertStringNotContainsString('id="filter-branch"', $branch);
        $this->assertStringContainsString($this->branchA->name, $branch);
        $this->assertStringNotContainsString($this->branchB->name, $branch);
    }

    public function test_sidebar_links_the_legacy_page_only_while_open_and_with_marks_view(): void
    {
        $this->assertStringNotContainsString('data-marks-nav="legacy"', $this->actingAs($this->userWithRole('hq_exams_director'))->get('/')->getContent());
        // 2.18.5: the general manager sees a closed module to prepare it
        $this->assertStringContainsString('data-marks-nav="legacy"', $this->actingAs($this->superAdmin())->get('/')->getContent());

        FeatureSwitch::set('marks_entry', true);
        $html = $this->actingAs($this->superAdmin())->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('data-marks-nav="legacy"', $html);
        $this->assertStringContainsString('href="/marks/legacy"', $html);
        $this->assertStringContainsString('الدرجات القديمة (للقراءة)', $html);
    }
}
