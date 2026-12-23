<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 2.30.0: what the dashboard prints from its own screens carries the letterhead and leaves the shell out. */
class DashboardPrintTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_printed_screens_carry_the_letterhead_and_not_the_sidebar(): void
    {
        $role = Role::create(['name' => 'super_admin', 'display_name' => 'المدير العام', 'scope_type' => 'GLOBAL_SCOPE']);
        $user = User::factory()->create(['role_id' => $role->id, 'must_change_password' => false]);

        $html = $this->actingAs($user)->get('/')->assertOk()->getContent();

        $this->assertSame(4, substr_count($html, 'data-print-header'));
        foreach (['سجل حضور وانضباط الطالب', 'كشف نواقص بيانات الطلاب', 'عقود وإيجارات مقرات الفروع', 'الهيكل التنظيمي'] as $title) {
            $this->assertStringContainsString('x-text="' . e("'{$title}'") . '"', $html);
        }
        $this->assertStringContainsString('.sidebar-container { display: none !important; }', $html);
        $this->assertStringContainsString('class="sidebar-container', $html, 'the print rule names a class the sidebar still has');
        $this->assertStringContainsString('class="layout-wrapper', $html);
        // the previewed sheets share the look of the documents, and the print frame copies it by this id
        $this->assertSame(1, substr_count($html, '<style id="house-sheet-css">'));
        foreach (['printableStudentCardWrapper', 'printableConfidentialReport', 'printableOfficialRegistry', 'printableAttendanceReport', 'printableEarlyPermissionSlip', 'printableWarningNotice'] as $sheet) {
            $this->assertMatchesRegularExpression('/<div id="' . $sheet . '"[^>]*class="house-sheet/', $html);
        }
    }

    public function test_the_public_logo_is_the_logo_of_the_official_documents(): void
    {
        $this->assertFileEquals(resource_path('documents/logo.png'), public_path('images/document-logo.png'));
    }
}
