<?php

namespace Tests\Feature\Safety;

use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Safety\Concerns\BuildsDeletionFixtures;
use Tests\TestCase;

/**
 * US2 / research section 3: the append-only triggers abort the FK `ON DELETE SET NULL` from users/branches
 * to system_audit_trails, so the guard must refuse BEFORE the database is touched (never a raw SQLite error).
 */
class DeletionGuardUserBranchTest extends TestCase
{
    use RefreshDatabase, BuildsDeletionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDeletionFixtures();
    }

    private function victim(): User
    {
        return User::factory()->create([
            'role_id' => Role::where('name', 'branch_registrar')->firstOrFail()->id,
            'branch_id' => $this->branch->id,
            'must_change_password' => false,
        ]);
    }

    private function auditRow(int $userId, ?int $branchId = null): void
    {
        DB::table('system_audit_trails')->insert([
            'user_id' => $userId, 'branch_id' => $branchId, 'event_type' => 'LOGIN', 'description' => 'x',
            'ip_address' => '127.0.0.1', 'payload' => '{}', 'created_at' => now(),
        ]);
    }

    public function test_user_with_audit_rows_gets_409_arabic_and_nothing_changes(): void
    {
        $v = $this->victim();
        $this->auditRow($v->id);
        $before = DB::table('system_audit_trails')->where('user_id', $v->id)->count();

        $r = $this->actingAs($this->admin)->deleteJson("/api/v1/users/{$v->id}", ['password' => self::ADMIN_PASSWORD]);

        $r->assertStatus(409)->assertJsonPath('code', 'DELETION_BLOCKED')->assertJsonPath('alternative.action', 'deactivate');
        $this->assertStringContainsString('سجلات تدقيق', $r->json('message'));
        $this->assertStringNotContainsString('SQLSTATE', $r->getContent());
        $this->assertNotNull(User::find($v->id));
        $this->assertSame($before, DB::table('system_audit_trails')->where('user_id', $v->id)->count(), 'no SET NULL executed');
        $this->assertSame(1, $this->auditRowsFor('DELETION_BLOCKED'));
        $this->assertSame(0, $this->auditRowsFor('USER_DELETED'));
    }

    public function test_user_without_dependents_is_still_deleted_as_before(): void
    {
        $v = $this->victim();

        $this->actingAs($this->admin)->deleteJson("/api/v1/users/{$v->id}", ['password' => self::ADMIN_PASSWORD])
            ->assertOk()->assertJsonPath('success', true);

        $this->assertNull(User::find($v->id));
        $this->assertSame(0, $this->auditRowsFor('DELETION_BLOCKED'));
        $this->assertSame(1, $this->auditRowsFor('USER_DELETED'));
    }

    public function test_branch_with_audit_rows_gets_409_arabic_and_stays_unchanged(): void
    {
        $b = Branch::create(['name' => 'فرع تجريبي للحذف', 'code' => 'DEL1', 'city' => 'طرابلس', 'is_active' => true]);
        $this->auditRow($this->admin->id, $b->id);

        $r = $this->actingAs($this->admin)->deleteJson("/api/v1/branches/{$b->id}");

        $r->assertStatus(409)->assertJsonPath('code', 'DELETION_BLOCKED')->assertJsonPath('alternative.action', 'deactivate');
        $this->assertStringContainsString('سجلات تدقيق', $r->json('message'));
        $this->assertStringNotContainsString('SQLSTATE', $r->getContent());
        $fresh = DB::table('branches')->where('id', $b->id)->first();
        $this->assertNotNull($fresh);
        $this->assertSame(1, (int) $fresh->is_active, 'audit-only block does not close the branch');
        $this->assertSame(1, DB::table('system_audit_trails')->where('branch_id', $b->id)->where('event_type', 'LOGIN')->count());
        $this->assertSame(1, $this->auditRowsFor('DELETION_BLOCKED'));
    }

    public function test_branch_without_any_dependents_is_deleted_as_before(): void
    {
        $b = Branch::create(['name' => 'فرع فارغ', 'code' => 'DEL2', 'city' => 'طرابلس', 'is_active' => true]);

        $this->actingAs($this->admin)->deleteJson("/api/v1/branches/{$b->id}")
            ->assertOk()->assertJsonPath('status', 'success');

        $this->assertNull(DB::table('branches')->where('id', $b->id)->first());
        // the deletion record itself must not reference the deleted branch (it would block the FK SET NULL)
        $this->assertSame(0, DB::table('system_audit_trails')->where('branch_id', $b->id)->count());
        $this->assertSame(1, $this->auditRowsFor('BRANCH_SAFE_DELETED'));
    }

    public function test_branch_with_students_keeps_the_legacy_422_and_closed_behaviour(): void
    {
        $this->makeStudent();

        $r = $this->actingAs($this->admin)->deleteJson("/api/v1/branches/{$this->branch->id}");

        $r->assertStatus(422)->assertJsonPath('action_taken', 'STATUS_SET_TO_CLOSED');
        $this->assertNotNull(Branch::find($this->branch->id));
    }
}
