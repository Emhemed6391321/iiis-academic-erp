<?php

namespace Tests\Feature\Marks;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * T035: the entry screen must actually render in a browser. A previous batch passed its markup tests while the
 * screens were blank because an unbalanced <div> nested them inside a hidden container, so this renders the page and
 * walks the DOM: the grid must exist and none of its ancestors may hide it.
 */
class SheetPageRenderTest extends MarksTestCase
{
    use BuildsSheets;

    private function page(): string
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        $user = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($user, $this->sheetPayload());

        return $this->actingAs($user)->get("/marks/sheets/{$sheet->id}")->assertOk()->assertSee('marksSheetPage(' . $sheet->id . ')', false)->getContent();
    }

    private function dom(string $html): DOMDocument
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();

        return $dom;
    }

    public function test_the_page_renders_rtl_arabic_with_the_grid_and_actions(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('lang="ar"', $html);
        foreach (['رصد الدرجات', 'الطالب', 'الدرجة', 'الحد الأعلى', 'مجموع المقرر', 'من كل الفترات', 'حفظ الآن', 'تحديث'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringContainsString('id="marks-grid"', $html);
        $this->assertStringContainsString('اختصارات: غ = غائب بلا عذر، ع = غائب بعذر، غش = غش.', $html);
        $this->assertStringContainsString("'غش': 'CHEATING', 'ع': 'ABSENT_EXCUSED'", $html);
        $this->assertStringContainsString("codes['غ'] = 'ABSENT_UNEXCUSED'", $html);
        $this->assertStringContainsString('x-for="cell in visibleCells()"', $html);
        $this->assertStringContainsString('/api/v1/marks/sheets/${this.id}/marks', $html);
        $this->assertStringContainsString('asset', str_replace('js/alpine.min.js', 'asset', $html), 'alpine is loaded from the local asset');
    }

    public function test_the_grid_and_its_inputs_are_not_nested_inside_a_hidden_container(): void
    {
        $dom = $this->dom($this->page());
        $xp = new DOMXPath($dom);

        foreach (['marks-grid', 'sheet-header'] as $id) {
            $node = $dom->getElementById($id);
            $this->assertNotNull($node, "#{$id} exists");
            for ($p = $node; $p instanceof DOMElement; $p = $p->parentNode) {
                $tag = $p->tagName;
                $this->assertFalse($p->hasAttribute('hidden'), "<{$tag}> above #{$id} is hidden");
                $this->assertFalse($p->hasAttribute('x-show'), "<{$tag}> above #{$id} has x-show");
                $this->assertFalse($p->hasAttribute('x-if'), "<{$tag}> above #{$id} has x-if");
                $this->assertFalse($p->hasAttribute('x-cloak'), "<{$tag}> above #{$id} has x-cloak");
                $this->assertDoesNotMatchRegularExpression('/display\s*:\s*none/i', $p->getAttribute('style'));
                $this->assertDoesNotMatchRegularExpression('/\b(hidden|invisible)\b/', $p->getAttribute('class'));
            }
        }
        $this->assertSame(1, $xp->query('//table[@id="marks-grid"]//tbody/template[@x-for]')->length, 'rows are rendered by one x-for template');
        $this->assertSame(1, $xp->query('//template[@x-for]//input')->length);
        $this->assertSame(1, $xp->query('//div[@x-data]')->length);
        $this->assertSame(1, $xp->query('//div[@x-data]//table[@id="marks-grid"]')->length, 'the grid lives inside the Alpine root');
    }

    public function test_the_view_has_balanced_divs_and_shows_no_raw_codes(): void
    {
        $src = (string) file_get_contents(resource_path('views/marks/sheet.blade.php'));
        $this->assertSame(preg_match_all('/<div\b/i', $src), preg_match_all('/<\/div\s*>/i', $src));

        // visible texts are Arabic labels; the API codes only appear as map keys, never as text nodes
        $html = $this->page();
        $visible = strip_tags(preg_replace('/<script\b.*?<\/script>|<style\b.*?<\/style>/s', '', $html));
        foreach (['limit_exceeded', 'version_conflict', 'ABSENT_UNEXCUSED', 'period_closed', 'MODULE_CLOSED'] as $code) {
            $this->assertStringNotContainsString($code, $visible);
        }
    }

    public function test_the_page_respects_branch_permission_and_module_state(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        $sheet = $this->sheetFor($this->branchUser('branch_manager'), $this->sheetPayload());

        $this->actingAs($this->otherBranchManager())->get("/marks/sheets/{$sheet->id}")->assertStatus(404);
        $this->actingAs($this->userWithRole('hq_it_office'))->get("/marks/sheets/{$sheet->id}")->assertStatus(403);
        $this->actingAs($this->superAdmin())->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => false, 'reason' => 'إغلاق للاختبار'])->assertOk();
        $this->actingAs($this->branchUser('branch_manager'))->get("/marks/sheets/{$sheet->id}")->assertStatus(423);
    }

    public function test_the_inline_script_parses(): void
    {
        $src = (string) file_get_contents(resource_path('views/marks/sheet.blade.php'));
        preg_match('/<script>(.*?)<\/script>/s', $src, $m);
        $file = tempnam(sys_get_temp_dir(), 'sheet') . '.js';
        file_put_contents($file, $m[1]);
        exec('node --check ' . escapeshellarg($file) . ' 2>&1', $out, $code);
        @unlink($file);
        if ($code === 127 || ($code !== 0 && str_contains(implode("\n", $out), 'not recognized'))) {
            $this->markTestSkipped('node is not installed');
        }
        $this->assertSame(0, $code, implode("\n", $out));
    }
}
