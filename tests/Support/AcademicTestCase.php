<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AcademicSystemSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Base for feature 003 tests: migrated database, seeded roles/permissions (incl. 002 director role), branches 01 (A) and 02 (B). */
abstract class AcademicTestCase extends TestCase
{
    use RefreshDatabase;

    protected Branch $branchA;
    protected Branch $branchB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AcademicSystemSeeder::class);
        User::query()->update(['must_change_password' => false]);

        $this->branchA = Branch::where('code', '01')->firstOrFail();
        $this->branchB = Branch::where('code', '02')->firstOrFail();
    }

    protected function userWithRole(string $roleName, ?Branch $branch = null): User
    {
        $role = Role::where('name', $roleName)->firstOrFail();

        return User::factory()->create([
            'role_id' => $role->id,
            'branch_id' => $branch?->id,
            'must_change_password' => false,
        ]);
    }

    protected function superAdmin(): User
    {
        return $this->userWithRole('super_admin');
    }
}
