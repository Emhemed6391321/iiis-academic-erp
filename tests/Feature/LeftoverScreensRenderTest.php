<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Dashboard markup for the branch contracts messages and the bulk student import rejected-rows list. */
class LeftoverScreensRenderTest extends TestCase
{
    use RefreshDatabase;

    private function home(): string
    {
        $this->seed();
        $role = Role::firstOrCreate(['name' => 'super_admin'], ['display_name' => 'مدير عام', 'scope_type' => 'GLOBAL_SCOPE']);
        $this->actingAs(User::factory()->create(['role_id' => $role->id, 'branch_id' => null]));

        return $this->withDashboardScript($this->get('/')->assertOk()->getContent());
    }

    public function test_contract_actions_show_the_server_message_on_refusal(): void
    {
        $html = $this->home();
        $this->assertStringContainsString("this.showToast(data.message || 'تعذر حذف العقد')", $html);
        $this->assertStringContainsString("this.showToast(data.message || 'تعذر اعتماد العقد')", $html);
        $this->assertStringContainsString('await res.json().catch(() => ({}))', $html);
    }

    public function test_import_modal_lists_rejected_rows_with_a_cap(): void
    {
        $html = $this->home();
        $this->assertStringContainsString('data-import-errors-count', $html);
        $this->assertStringContainsString('(data.errors || []).slice(0, 200)', $html);
        $this->assertStringContainsString('سبب الرفض وعدم القيد', $html);
        $this->assertStringContainsString("' صف مرفوض'", $html);
    }
}
