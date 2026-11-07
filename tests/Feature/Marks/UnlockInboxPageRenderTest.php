<?php

namespace Tests\Feature\Marks;

use DOMDocument;
use DOMElement;

/** T068: the unlock inbox renders RTL Arabic with its filters, table and dialogs; the sheet page carries the cell action. */
class UnlockInboxPageRenderTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsSheets;
    use BuildsUnlockRequests;

    private function page(?\App\Models\User $user = null): string
    {
        $sheet = $this->lockedSheet('S1_EXAM');
        [$cell] = $this->cells($sheet);
        $this->requestUnlock($cell)->assertStatus(201);

        return $this->actingAs($user ?? $this->director())->get('/marks/unlock-requests')->assertOk()->assertSee('unlockInboxPage()', false)->getContent();
    }

    public function test_the_page_renders_rtl_arabic_with_filters_table_and_decision_dialogs(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('lang="ar"', $html);
        foreach (['طلبات فك اعتماد الدرجات', 'رقم الطلب', 'الطالب', 'المقرر', 'الدرجة الحالية', 'الدرجة المطلوبة', 'السبب', 'الحالة', 'موافقة', 'رفض', 'سبب الرفض'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (['unlock-filters', 'unlock-requests', 'filter-status', 'reject-notes'] as $id) {
            $this->assertStringContainsString('id="' . $id . '"', $html);
        }
        $this->assertStringContainsString('/api/v1/marks/unlock-requests', $html);
        // no raw codes shown to the user: statuses go through Arabic labels
        foreach (['PENDING' => 'قيد الانتظار', 'APPROVED' => 'موافق عليه', 'CONSUMED' => 'منتهٍ'] as $code => $label) {
            $this->assertStringContainsString($label, $html, $code);
        }
    }

    public function test_the_table_and_filters_are_not_nested_inside_a_hidden_container(): void
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $this->page());
        libxml_clear_errors();

        foreach (['unlock-filters', 'unlock-requests'] as $id) {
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

    public function test_branch_staff_and_the_director_open_it_and_other_roles_do_not(): void
    {
        $this->page();
        $this->actingAs($this->asBranch())->get('/marks/unlock-requests')->assertOk();
        $this->actingAs($this->userWithRole('hq_it_office'))->get('/marks/unlock-requests')->assertStatus(403);
    }

    public function test_the_sheet_page_carries_the_unlock_cell_action_and_the_reapproval_dialog(): void
    {
        $sheet = $this->lockedSheet('S1_EXAM');
        $html = $this->actingAs($this->asBranch())->get("/marks/sheets/{$sheet->id}")->assertOk()->getContent();

        $this->assertStringContainsString('US5 BEGIN', $html);
        $this->assertStringContainsString('US5 END', $html);
        foreach (['طلب فك اعتماد', 'سبب طلب فك الاعتماد', 'إعادة الاعتماد', 'unlock-dialog', 'reapprove-dialog'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringContainsString('/api/v1/marks/unlock-requests', $html);
        $this->assertStringContainsString('/reapprove', $html);
        $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'));
    }
}
