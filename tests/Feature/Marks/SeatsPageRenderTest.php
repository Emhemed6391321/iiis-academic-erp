<?php

namespace Tests\Feature\Marks;

use DOMDocument;
use DOMElement;

/** T076: the seats screen renders for both a branch user and HQ (balanced markup, nothing hidden above the main blocks). */
class SeatsPageRenderTest extends MarksTestCase
{
    use BuildsSeats;
    use BuildsSheets;

    private function html($user): string
    {
        $this->seatWorld();

        return $this->actingAs($user)->get('/marks/seats')->assertOk()->assertSee('seatsPage()', false)->getContent();
    }

    public function test_the_branch_page_has_filters_levels_and_generation_but_no_central_blocks(): void
    {
        $html = $this->html($this->branchUser('branch_manager'));

        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('lang="ar"', $html);
        foreach (['أرقام الجلوس', 'أرقام جلوس الفرع', 'توليد الأرقام', 'المرحلة', 'عدد الطلبة', 'بلا رقم'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (['seats-filters', 'seats-branch', 'seats-levels', 'filter-year'] as $id) {
            $this->assertStringContainsString('id="' . $id . '"', $html);
        }
        foreach (['seats-central', 'seats-patterns', 'filter-branch'] as $id) {
            $this->assertStringNotContainsString('id="' . $id . '"', $html);
        }
        $this->assertStringContainsString('/api/v1/marks/seats/', $html);
        $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'));
    }

    public function test_the_headquarters_page_adds_central_numbering_and_patterns(): void
    {
        $html = $this->html($this->hqDirector());

        foreach (['الترقيم المركزي للدبلوم', 'توليد الأرقام المركزية', 'إرسال الأرقام إلى الفروع', 'أنماط الترقيم للعام', 'حفظ نمط الفروع'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (['seats-central', 'seats-patterns', 'pattern-branch', 'pattern-central', 'filter-branch'] as $id) {
            $this->assertStringContainsString('id="' . $id . '"', $html);
        }
        $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'));
    }

    public function test_the_main_blocks_are_not_inside_a_hidden_container(): void
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $this->html($this->hqDirector()));
        libxml_clear_errors();

        foreach (['seats-filters', 'seats-branch', 'seats-levels', 'seats-central', 'seats-patterns'] as $id) {
            $node = $dom->getElementById($id);
            $this->assertNotNull($node, "#{$id} exists");
            for ($p = $node; $p instanceof DOMElement; $p = $p->parentNode) {
                foreach (['hidden', 'x-show', 'x-if', 'x-cloak'] as $attr) {
                    $this->assertFalse($p->hasAttribute($attr), "<{$p->tagName}> above #{$id} has {$attr}");
                }
                $this->assertDoesNotMatchRegularExpression('/display\s*:\s*none/i', $p->getAttribute('style'));
                $this->assertDoesNotMatchRegularExpression('/\b(hidden|invisible)\b/', $p->getAttribute('class'));
            }
        }
    }

    public function test_users_without_a_seat_permission_cannot_open_the_page(): void
    {
        $this->seatWorld();
        $this->actingAs($this->userWithRole('hq_exams_director'))->get('/marks/seats')->assertStatus(403);
        $this->actingAs($this->userWithRole('hq_it_office'))->get('/marks/seats')->assertStatus(403);
    }
}
