<?php

namespace Tests\Feature\Marks;

use DOMDocument;
use DOMElement;
use DOMXPath;

/** T046 / T044: the by-student screen and the group switcher of the sheet screen must really render (nothing inside a hidden container). */
class ByStudentPageRenderTest extends MarksTestCase
{
    use BuildsEntryModes;
    use BuildsSheets;

    private function page(): string
    {
        [$user, [$e]] = $this->entryWorld(1);

        return $this->actingAs($user)->get("/marks/by-student/{$e->id}")->assertOk()->assertSee('marksByStudentPage(' . $e->id . ')', false)->getContent();
    }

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
            $tag = $p->tagName;
            $this->assertFalse($p->hasAttribute('hidden'), "<{$tag}> above #{$id} is hidden");
            $this->assertFalse($p->hasAttribute('x-show'), "<{$tag}> above #{$id} has x-show");
            $this->assertFalse($p->hasAttribute('x-if'), "<{$tag}> above #{$id} has x-if");
            $this->assertFalse($p->hasAttribute('x-cloak'), "<{$tag}> above #{$id} has x-cloak");
            $this->assertDoesNotMatchRegularExpression('/display\s*:\s*none/i', $p->getAttribute('style'));
            $this->assertDoesNotMatchRegularExpression('/\b(hidden|invisible)\b/', $p->getAttribute('class'));
        }
    }

    public function test_the_by_student_page_handles_the_refused_cells_list(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('data.refused', $html);
        $this->assertStringContainsString('خانات رُفضت', $html);
        $this->assertStringContainsString('/api/v1/marks/by-student', $html);
    }

    public function test_the_by_student_page_renders_rtl_arabic_with_its_key_elements_visible(): void
    {
        $html = $this->page();
        $dom = $this->dom($html);

        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('lang="ar"', $html);
        foreach (['الرصد بالطالب', 'المقرر', 'الدرجة', 'الحالة', 'حفظ الآن', 'تحديث', 'غياب بدون عذر'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (['student-header', 'student-grid'] as $id) {
            $this->assertNotHidden($dom, $id);
        }
        $xp = new DOMXPath($dom);
        $this->assertSame(1, $xp->query('//table[@id="student-grid"]//tbody/template[@x-for]')->length);
        $this->assertSame(1, $xp->query('//template[@x-for]//input')->length);
        $this->assertSame(1, $xp->query('//div[@x-data]')->length);
        $this->assertSame(1, $xp->query('//div[@x-data]//table[@id="student-grid"]')->length, 'the grid lives inside the Alpine root');
        $this->assertStringContainsString('/api/v1/marks/by-student', $html);
        $this->assertStringContainsString('اختصارات: غ غائب بدون عذر، ع غائب بعذر، غش غش.', $html);
        $this->assertStringContainsString("'غ': 'ABSENT_UNEXCUSED', 'ع': 'ABSENT_EXCUSED', 'غش': 'CHEATING'", $html);
        $this->assertStringContainsString('onCommit(cell)', $html);
    }

    public function test_the_by_student_view_is_balanced_and_shows_no_raw_codes(): void
    {
        $src = (string) file_get_contents(resource_path('views/marks/by-student.blade.php'));
        $this->assertSame(preg_match_all('/<div\b/i', $src), preg_match_all('/<\/div\s*>/i', $src));

        $visible = strip_tags(preg_replace('/<script\b.*?<\/script>|<style\b.*?<\/style>/s', '', $this->page()));
        foreach (['limit_exceeded', 'version_conflict', 'ABSENT_UNEXCUSED', 'ABSENT_EXCUSED', 'CHEATING', 'period_closed', 'S1_EXAM'] as $code) {
            $this->assertStringNotContainsString($code, $visible);
        }
    }

    public function test_the_by_student_inline_script_parses(): void
    {
        $src = (string) file_get_contents(resource_path('views/marks/by-student.blade.php'));
        preg_match('/<script>(.*?)<\/script>/s', $src, $m);
        $file = tempnam(sys_get_temp_dir(), 'bystudent') . '.js';
        file_put_contents($file, $m[1]);
        exec('node --check ' . escapeshellarg($file) . ' 2>&1', $out, $code);
        @unlink($file);
        if ($code === 127 || ($code !== 0 && str_contains(implode("\n", $out), 'not recognized'))) {
            $this->markTestSkipped('node is not installed');
        }
        $this->assertSame(0, $code, implode("\n", $out));
    }

    public function test_the_page_respects_branch_permission_and_module_state(): void
    {
        [$user, [$e]] = $this->entryWorld(1);

        $this->actingAs($this->otherBranchManager())->get("/marks/by-student/{$e->id}")->assertStatus(404);
        $this->actingAs($this->userWithRole('hq_it_office'))->get("/marks/by-student/{$e->id}")->assertStatus(403);
        $this->actingAs($this->superAdmin())->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => false, 'reason' => 'إغلاق للاختبار'])->assertOk();
        $this->actingAs($user)->get("/marks/by-student/{$e->id}")->assertStatus(423);
    }

    public function test_the_sheet_page_has_a_visible_mode_switcher_and_a_group_selector(): void
    {
        [$user, , $one] = $this->entryWorld(1);
        $html = $this->actingAs($user)->get("/marks/sheets/{$one->id}")->assertOk()->getContent();
        $dom = $this->dom($html);

        $this->assertNotHidden($dom, 'mode-switcher');
        $this->assertNotHidden($dom, 'group-select');
        foreach (['الشعبة', 'رصد طالب واحد بكل مقرراته', 'كل الطلبة'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringContainsString('?group=', $html);
        $this->assertStringContainsString('/marks/by-student/', $html);
    }
}
