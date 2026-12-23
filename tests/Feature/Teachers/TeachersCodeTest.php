<?php

namespace Tests\Feature\Teachers;

use App\Models\User;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;

/** While the department is closed and has a code, only the general manager who types it gets in; nobody else sees it at all. */
class TeachersCodeTest extends TeachersTestCase
{
    private const CODE = 'K7M4-Q2XP';

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        FeatureSwitch::set('teachers_affairs', false);
        config(['feature_modules.code_hashes.teachers_affairs' => password_hash(self::CODE, PASSWORD_BCRYPT, ['cost' => 4]), 'test_gate.enabled' => false]);
        $this->manager = $this->superAdmin();
    }

    private function enter(mixed $code = self::CODE, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->manager, 'web')->post('/teachers-code', ['code' => $code]);
    }

    public function test_the_general_manager_is_asked_for_the_code_before_any_page_or_data(): void
    {
        $this->actingAs($this->manager, 'web');
        $this->get('/teachers')->assertRedirect('/teachers-code');
        $this->get('/teachers/list')->assertRedirect('/teachers-code');
        $this->getJson('/api/v1/teachers')->assertStatus(423);
        $this->get('/')->assertOk()->assertSee('href="/teachers-code" data-teachers-nav', false);
        $this->get('/teachers-code')->assertOk()->assertSee('رمز الدخول');

        $this->enter('wrong')->assertRedirect('/teachers-code')->assertSessionHasErrors('code');
        $this->enter(['x'])->assertSessionHasErrors('code');
        $this->getJson('/api/v1/teachers')->assertStatus(423);

        $this->enter()->assertRedirect('/?section=service_frame&open=/teachers');
        $this->get('/teachers')->assertOk();
        $this->getJson('/api/v1/teachers')->assertOk();
        $this->get('/')->assertOk()->assertSee('href="/teachers" data-teachers-nav', false);
        $this->assertSame(1, DB::table('system_audit_trails')->where('description', 'دخول قسم شؤون المعلمين بالرمز في هذه الجلسة')->count());
    }

    public function test_the_code_belongs_to_one_account_and_one_session_and_ends_after_eight_hours(): void
    {
        $this->enter();
        $this->actingAs($this->superAdmin(), 'web')->get('/teachers')->assertRedirect('/teachers-code');

        $this->actingAs($this->manager, 'web')->get('/teachers')->assertOk();
        $entry = session('module_code_teachers_affairs');
        $this->withSession(['module_code_teachers_affairs' => ['at' => time() - 8 * 3600 - 1] + $entry])->get('/teachers')->assertRedirect('/teachers-code');

        $this->withSession(['module_code_teachers_affairs' => $entry])->get('/teachers')->assertOk();
        config(['feature_modules.code_hashes.teachers_affairs' => password_hash('another', PASSWORD_BCRYPT, ['cost' => 4])]);
        $this->get('/teachers')->assertRedirect('/teachers-code');
    }

    public function test_nobody_else_can_type_the_code_or_see_the_department(): void
    {
        foreach ([$this->hq(), $this->staff(), $this->userWithRole('branch_manager', $this->branchA)] as $user) {
            $this->enter(self::CODE, $user)->assertForbidden();
            $this->get('/teachers-code')->assertForbidden();
            $this->get('/teachers')->assertStatus(423);
            $this->getJson('/api/v1/teachers')->assertStatus(423);
            $this->get('/')->assertOk()->assertDontSee('data-teachers-nav', false);
        }
    }

    public function test_five_wrong_codes_stop_the_right_one_too(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->enter('wrong');
        }
        $this->enter()->assertRedirect('/teachers-code');
        $this->get('/teachers')->assertRedirect('/teachers-code');
    }

    public function test_opening_the_module_for_everyone_needs_the_code_and_then_ends_it(): void
    {
        $open = fn () => $this->actingAs($this->manager, 'web')->putJson('/api/v1/system/feature-switches/teachers_affairs', ['open' => true, 'reason' => 'بدء العمل']);
        $open()->assertStatus(423)->assertJson(['code' => 'code_required']);
        $this->assertFalse(FeatureSwitch::isOpenForEveryone('teachers_affairs'));

        $this->enter();
        $open()->assertOk();
        $this->actingAs($this->staff(), 'web')->get('/teachers')->assertOk();
        $this->actingAs($this->superAdmin(), 'web')->get('/teachers')->assertOk();
    }

    public function test_the_code_leaves_the_other_closed_modules_as_they_were(): void
    {
        $this->actingAs($this->manager, 'web');
        $this->assertTrue(FeatureSwitch::isOpen('official_documents'));
        $this->assertTrue(FeatureSwitch::isClosed('teachers_affairs'));
        config(['feature_modules.code_hashes.teachers_affairs' => '']);
        $this->assertTrue(FeatureSwitch::isOpen('teachers_affairs'));
    }
}
