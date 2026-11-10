<?php

namespace Tests\Feature;

use App\Models\Role;
use Tests\Support\AcademicTestCase;

/** Test-site report 2026-11-10: the account form answered in English («The national id field must be 12 characters»). */
class AccountFormArabicMessagesTest extends AcademicTestCase
{
    private function payload(array $more): array
    {
        return $more + ['name' => 'موظف تجريبي', 'email' => 'acct' . uniqid() . '@test.local', 'password' => 'Passw0rd-long', 'role_id' => Role::where('name', 'branch_manager')->value('id'), 'branch_id' => $this->branchA->id];
    }

    public function test_a_short_national_id_is_refused_in_arabic(): void
    {
        $this->actingAs($this->superAdmin(), 'web')->postJson('/api/v1/users', $this->payload(['national_id' => '12345']))
            ->assertStatus(422)->assertJsonPath('errors.national_id.0', 'الرقم الوطني يجب أن يكون 12 خانة بالضبط، أو اترك الحقل فارغاً.');
    }

    public function test_an_empty_national_id_is_accepted(): void
    {
        $this->actingAs($this->superAdmin(), 'web')->postJson('/api/v1/users', $this->payload(['national_id' => '']))->assertSuccessful();
    }

    public function test_a_short_password_is_refused_in_arabic(): void
    {
        $this->actingAs($this->superAdmin(), 'web')->postJson('/api/v1/users', $this->payload(['password' => '123456']))
            ->assertStatus(422)->assertJsonPath('errors.password.0', 'كلمة المرور يجب ألا تقل عن 8 خانات.');
    }
}
