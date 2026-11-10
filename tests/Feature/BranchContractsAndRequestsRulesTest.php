<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchContract;
use App\Models\BranchRequest;
use App\Models\ContractInstallment;
use App\Models\Role;
use App\Models\User;
use App\Services\MetricsCacheService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * قواعد العقود والتذاكر في الفروع: انتقال الحالات، الحذف، الدفعات، ورقم العقد.
 */
class BranchContractsAndRequestsRulesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'super_admin'], ['display_name' => 'مدير النظام الرئيسي', 'is_global' => true]);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'must_change_password' => false]);
        $this->branch = Branch::create(['name' => 'فرع الاختبار', 'code' => 'T-01', 'city' => 'طرابلس', 'branch_status' => 'ACTIVE']);
    }

    private function contract(string $status, array $extra = []): BranchContract
    {
        static $n = 0;
        $n++;
        return BranchContract::forceCreate(array_merge([
            'contract_number' => 'CNT-T-' . $n, 'branch_id' => $this->branch->id, 'contract_type' => 'إيجار مقر',
            'title' => 'عقد ' . $n, 'contractor_name' => 'مؤجر', 'total_value' => 1200, 'paid_value' => 0,
            'start_date' => '2026-01-01', 'end_date' => '2027-01-01', 'status' => $status,
        ], $extra));
    }

    public function test_approve_only_from_draft(): void
    {
        $terminated = $this->contract('TERMINATED');
        $this->actingAs($this->admin)->postJson("/api/v1/contracts/{$terminated->id}/approve")->assertStatus(422);
        $this->assertSame('TERMINATED', $terminated->fresh()->status);

        $draft = $this->contract('DRAFT');
        $this->actingAs($this->admin)->postJson("/api/v1/contracts/{$draft->id}/approve")->assertOk();
        $this->assertSame('ACTIVE', $draft->fresh()->status);
    }

    public function test_suspend_and_terminate_respect_current_status(): void
    {
        $draft = $this->contract('DRAFT');
        $this->actingAs($this->admin)->postJson("/api/v1/contracts/{$draft->id}/suspend", ['suspension_reason' => 'سبب كافي'])->assertStatus(422);
        $this->actingAs($this->admin)->postJson("/api/v1/contracts/{$draft->id}/terminate", ['termination_reason' => 'سبب كافي'])->assertStatus(422);
        $this->assertSame('DRAFT', $draft->fresh()->status);

        $active = $this->contract('ACTIVE');
        $this->actingAs($this->admin)->postJson("/api/v1/contracts/{$active->id}/suspend", ['suspension_reason' => 'سبب كافي'])->assertOk();
        $this->actingAs($this->admin)->postJson("/api/v1/contracts/{$active->id}/terminate", ['termination_reason' => 'سبب كافي'])->assertOk();
        $this->actingAs($this->admin)->postJson("/api/v1/contracts/{$active->id}/suspend", ['suspension_reason' => 'سبب كافي'])->assertStatus(422);
        $this->assertSame('TERMINATED', $active->fresh()->status);
    }

    public function test_delete_only_draft_without_payments(): void
    {
        $active = $this->contract('ACTIVE');
        $this->actingAs($this->admin)->deleteJson("/api/v1/contracts/{$active->id}")->assertStatus(422);
        $this->assertNotNull(BranchContract::find($active->id));

        $paidDraft = $this->contract('DRAFT', ['paid_value' => 100]);
        $this->actingAs($this->admin)->deleteJson("/api/v1/contracts/{$paidDraft->id}")->assertStatus(422);
        $this->assertNotNull(BranchContract::find($paidDraft->id));

        $draft = $this->contract('DRAFT');
        $this->actingAs($this->admin)->deleteJson("/api/v1/contracts/{$draft->id}")->assertOk();
        $this->assertNull(BranchContract::find($draft->id));
    }

    public function test_payment_installment_must_belong_to_contract_and_not_exceed_remaining(): void
    {
        $a = $this->contract('ACTIVE');
        $b = $this->contract('ACTIVE');
        $instB = ContractInstallment::create([
            'contract_id' => $b->id, 'installment_number' => 1, 'due_date' => '2026-02-01',
            'amount' => 100, 'paid_amount' => 0, 'payment_status' => 'PENDING',
        ]);
        $instA = ContractInstallment::create([
            'contract_id' => $a->id, 'installment_number' => 1, 'due_date' => '2026-02-01',
            'amount' => 100, 'paid_amount' => 0, 'payment_status' => 'PENDING',
        ]);

        $this->actingAs($this->admin)->postJson("/api/v1/contracts/{$a->id}/payments", ['amount' => 50, 'installment_id' => $instB->id])->assertStatus(422);
        $this->assertEquals(0, $a->fresh()->paid_value);
        $this->assertEquals(0, $instB->fresh()->paid_amount);

        $this->actingAs($this->admin)->postJson("/api/v1/contracts/{$a->id}/payments", ['amount' => 150, 'installment_id' => $instA->id])->assertStatus(422);
        $this->assertEquals(0, $a->fresh()->paid_value);

        $this->actingAs($this->admin)->postJson("/api/v1/contracts/{$a->id}/payments", ['amount' => 100, 'installment_id' => $instA->id])->assertOk();
        $this->assertEquals(100, $a->fresh()->paid_value);
        $this->actingAs($this->admin)->postJson("/api/v1/contracts/{$a->id}/payments", ['amount' => 10, 'installment_id' => $instA->id])->assertStatus(422);
    }

    public function test_create_ignores_paid_value_and_rejects_duplicate_number(): void
    {
        $payload = [
            'title' => 'عقد جديد', 'contract_type' => 'إيجار مقر', 'branch_id' => $this->branch->id,
            'contractor_name' => 'مؤجر', 'start_date' => '2026-01-01', 'end_date' => '2027-01-01',
            'total_value' => 1200, 'payment_frequency' => 'ANNUAL', 'paid_value' => 999999,
            'contract_number' => 'CNT-X-1',
        ];
        $this->actingAs($this->admin)->postJson('/api/v1/contracts', $payload)->assertCreated();
        $created = BranchContract::where('contract_number', 'CNT-X-1')->firstOrFail();
        $this->assertEquals(0, $created->paid_value);

        $this->actingAs($this->admin)->postJson('/api/v1/contracts', $payload)->assertStatus(422);
    }

    public function test_status_label_and_expiring_count_are_real(): void
    {
        $this->contract('DRAFT');
        $this->contract('SUSPENDED');
        $this->contract('ACTIVE', ['end_date' => now()->addDays(10)->toDateString()]);
        $this->contract('ACTIVE', ['end_date' => now()->addDays(200)->toDateString()]);

        $res = $this->actingAs($this->admin)->getJson('/api/v1/branches/contracts')->assertOk();
        $labels = collect($res->json('data'))->pluck('status_label')->all();
        $this->assertContains('مسودة', $labels);
        $this->assertContains('موقوف', $labels);
        $this->assertContains('يوشك على الانتهاء', $labels);
        $this->assertContains('ساري ونشط', $labels);
        $this->assertNotContains('مكتمل ومسدد', $labels);
        $this->assertSame(1, $res->json('kpis.expiring_contracts'));
    }

    public function test_ticket_status_cannot_leave_final_state(): void
    {
        $ticket = BranchRequest::forceCreate([
            'ticket_number' => 'TK-1', 'branch_id' => $this->branch->id, 'category' => 'صيانة',
            'priority' => 'medium', 'title' => 'بلاغ', 'description' => 'وصف', 'status' => 'pending',
        ]);

        $res = $this->actingAs($this->admin)->patchJson("/api/v1/branches/requests/{$ticket->id}/status", ['status' => 'completed'])->assertOk();
        $this->assertStringContainsString('مكتمل', $res->json('message'));
        $this->assertStringNotContainsString('completed', $res->json('message'));

        $this->actingAs($this->admin)->patchJson("/api/v1/branches/requests/{$ticket->id}/status", ['status' => 'pending'])->assertStatus(422);
        $this->assertSame('completed', $ticket->fresh()->status);
    }

    public function test_hq_summary_counts_pending_tickets_without_error(): void
    {
        BranchRequest::forceCreate([
            'ticket_number' => 'TK-2', 'branch_id' => $this->branch->id, 'category' => 'صيانة',
            'priority' => 'medium', 'title' => 'بلاغ', 'description' => 'وصف', 'status' => 'pending',
        ]);
        $summary = app(MetricsCacheService::class)->getHQSummary(null, true);
        $this->assertSame(1, $summary['kpis']['pending_requests']);
    }
}
