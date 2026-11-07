<?php

namespace Tests\Feature\Marks;

use DOMDocument;
use DOMElement;

/** T059: the central queue page must render (balanced markup, nothing hidden above the table and filters) for HQ only. */
class CentralQueuePageRenderTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsSheets;

    private function page(): string
    {
        $this->approvedSheet('S2_EXAM');

        return $this->actingAs($this->hq())->get('/marks/central')->assertOk()->assertSee('centralQueuePage()', false)->getContent();
    }

    public function test_the_page_renders_rtl_arabic_with_filters_table_and_actions(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('lang="ar"', $html);
        foreach (['الاعتماد المركزي للدرجات', 'الفرع', 'المرحلة', 'فترة الرصد', 'المقرر', 'تاريخ اعتماد الفرع', 'اعتماد مركزي', 'إعادة إلى الفرع', 'سبب الإعادة'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (['central-filters', 'central-queue', 'filter-branch', 'filter-level', 'filter-period', 'return-reason'] as $id) {
            $this->assertStringContainsString('id="' . $id . '"', $html);
        }
        $this->assertStringContainsString('/api/v1/marks/central/queue', $html);
        $this->assertStringContainsString('/api/v1/marks/central/sheets/', $html);
    }

    public function test_the_table_and_filters_are_not_nested_inside_a_hidden_container(): void
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $this->page());
        libxml_clear_errors();

        foreach (['central-filters', 'central-queue'] as $id) {
            $node = $dom->getElementById($id);
            $this->assertNotNull($node, "#{$id} exists");
            for ($p = $node; $p instanceof DOMElement; $p = $p->parentNode) {
                $tag = $p->tagName;
                foreach (['hidden', 'x-show', 'x-if', 'x-cloak'] as $attr) {
                    $this->assertFalse($p->hasAttribute($attr), "<{$tag}> above #{$id} has {$attr}");
                }
                $this->assertDoesNotMatchRegularExpression('/display\s*:\s*none/i', $p->getAttribute('style'));
                $this->assertDoesNotMatchRegularExpression('/\b(hidden|invisible)\b/', $p->getAttribute('class'));
            }
        }
    }

    public function test_the_page_has_balanced_divs(): void
    {
        $html = $this->page();
        $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'));
    }

    public function test_branch_users_cannot_open_the_page(): void
    {
        $this->approvedSheet('S2_EXAM');
        $this->actingAs($this->branchUser('branch_manager'))->get('/marks/central')->assertStatus(403);
        $this->actingAs($this->userWithRole('hq_it_office'))->get('/marks/central')->assertStatus(403);
    }
}
