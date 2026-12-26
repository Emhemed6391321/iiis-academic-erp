<?php

namespace Tests\Feature\Marks;

use App\Http\Controllers\Api\ModuleStateController;
use App\Services\Audit\AuditRecord;
use App\Services\Audit\AuditWriteFailedException;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AcademicTestCase;

/** T005 / INTEGRATION 2 "Feature (module) switch" / finding K-4: a module key with no stored state is CLOSED (fail-closed). */
class FeatureSwitchTest extends AcademicTestCase
{
    private const KEYS = ['marks_entry', 'results_rollover', 'official_documents', 'historical_import', 'reports_statistics', 'results_lookup', 'term_cards_lookup', 'teachers_affairs', 'textbook_store', 'video_portal', 'digital_books', 'warehouse', 'task_boards'];

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['api', 'module.closed:marks_entry'])->get('/api/v1/__probe/marks-entry', fn () => response()->json(['ok' => true]));
        Route::middleware(['api', 'module.closed:results_rollover'])->get('/api/v1/__probe/rollover', fn () => response()->json(['ok' => true]));
    }

    private function open(string $key, string $reason = 'اعتماد الإصدار بعد القبول'): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->superAdmin())->putJson("/api/v1/system/feature-switches/{$key}", ['open' => true, 'reason' => $reason]);
    }

    public function test_a_configured_key_with_no_stored_row_is_closed_with_423(): void
    {
        $this->assertSame(self::KEYS, array_keys(config('feature_modules.keys')));
        $this->assertSame(0, DB::table('administrative_settings')->where('key', 'modules.feature_switches')->count());

        foreach (self::KEYS as $key) {
            $this->assertTrue(FeatureSwitch::isClosed($key), $key);
        }
        $this->actingAs($this->userWithRole('hq_it_office'))->getJson('/api/v1/__probe/marks-entry')
            ->assertStatus(423)->assertJson(['success' => false, 'code' => 'MODULE_CLOSED', 'feature' => 'marks_entry']);
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA))->getJson('/api/v1/__probe/marks-entry')->assertStatus(423);
        // 2.18.5: the general manager sees a closed module to prepare it
        $this->actingAs($this->superAdmin())->getJson('/api/v1/__probe/marks-entry')->assertOk();
    }

    public function test_the_legacy_closed_modules_constant_still_closes_grading_and_is_unchanged(): void
    {
        $this->assertSame(['study_and_exams', 'grading', 'transcripts', 'batch_print'], ModuleStateController::CLOSED_MODULES);
        $this->actingAs($this->superAdmin())->getJson('/api/v1/grades/sheet')->assertStatus(423)->assertJson(['code' => 'MODULE_CLOSED']);
        $this->assertFalse(FeatureSwitch::isClosed('grading'), 'a key that is not a feature switch is not decided here');
    }

    public function test_super_admin_opens_a_key_with_a_reason_and_it_is_audited(): void
    {
        $this->open('marks_entry')->assertOk()->assertJson(['success' => true, 'data' => ['key' => 'marks_entry', 'open' => true]]);

        $this->assertTrue(FeatureSwitch::state()['marks_entry']);
        $this->assertFalse(FeatureSwitch::state()['results_rollover'], 'opening one key opens no other key');
        $this->actingAs($this->superAdmin())->getJson('/api/v1/__probe/marks-entry')->assertOk();
        $this->actingAs($this->userWithRole('hq_it_office'))->getJson('/api/v1/__probe/rollover')->assertStatus(423);
        // 2.18.5: the general manager sees a closed module to prepare it
        $this->actingAs($this->superAdmin())->getJson('/api/v1/__probe/rollover')->assertOk();

        $audit = DB::table('system_audit_trails')->where('event_type', 'FEATURE_SWITCH_CHANGED')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame('marks_entry', $audit->entity_id);
        $this->assertSame('اعتماد الإصدار بعد القبول', $audit->reason);

        $this->actingAs($this->superAdmin())->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => false, 'reason' => 'إيقاف مؤقت للمراجعة'])->assertOk();
        $this->assertFalse(FeatureSwitch::state()['marks_entry']);
        $this->assertSame(2, DB::table('system_audit_trails')->where('event_type', 'FEATURE_SWITCH_CHANGED')->count());
    }

    public function test_a_reason_is_mandatory(): void
    {
        $this->actingAs($this->superAdmin())->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => true])->assertStatus(422);
        $this->actingAs($this->superAdmin())->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => true, 'reason' => 'ab'])->assertStatus(422);
        $this->assertFalse(FeatureSwitch::state()['marks_entry']);
        $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'FEATURE_SWITCH_CHANGED')->count());
    }

    public function test_only_super_admin_can_toggle(): void
    {
        foreach (['hq_studies_exams_office_director', 'hq_exams_director', 'hq_it_office', 'branch_manager'] as $role) {
            $user = $this->userWithRole($role, $role === 'branch_manager' ? $this->branchA : null);
            $this->actingAs($user)->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => true, 'reason' => 'محاولة غير مصرح بها'])->assertForbidden();
        }
        $this->assertTrue(FeatureSwitch::isClosed('marks_entry'));
        $this->app['auth']->forgetGuards();
        $this->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => true, 'reason' => 'بلا دخول'])->assertStatus(401);
    }

    public function test_an_unknown_key_is_404(): void
    {
        $this->open('not_a_module')->assertNotFound();
        $this->open('grading')->assertNotFound();
    }

    public function test_a_failed_audit_write_fails_the_toggle_and_leaves_the_module_closed(): void
    {
        $this->actingAs($this->superAdmin());
        $this->app->bind(\App\Services\Audit\AuditLedger::class, fn () => new class extends \App\Services\Audit\AuditLedger
        {
            public function record(AuditRecord $r, bool $allowSystemActor = false): int
            {
                throw new AuditWriteFailedException('forced');
            }
        });

        $this->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => true, 'reason' => 'اعتماد الإصدار بعد القبول'])->assertStatus(500);
        $this->assertFalse(FeatureSwitch::state()['marks_entry']);
    }

    public function test_a_database_read_failure_closes_the_module(): void
    {
        $this->open('marks_entry')->assertOk();
        $this->assertTrue(FeatureSwitch::state()['marks_entry']);

        Schema::drop('administrative_settings'); // sqlite DDL is transactional; RefreshDatabase rolls it back
        $this->assertFalse(FeatureSwitch::state()['marks_entry']);
    }

    public function test_a_corrupt_or_unexpected_stored_value_closes_the_module(): void
    {
        foreach (['not json', '[]', '{"marks_entry":"yes"}', '{"marks_entry":1}', 'null', ''] as $raw) {
            DB::table('administrative_settings')->updateOrInsert(['key' => 'modules.feature_switches'], [
                'value' => $raw, 'setting_group' => 'modules', 'type' => 'json', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->assertTrue(FeatureSwitch::isClosed('marks_entry'), "value [{$raw}]");
        }
        DB::table('administrative_settings')->where('key', 'modules.feature_switches')->update(['value' => '{"marks_entry":true}']);
        $this->assertFalse(FeatureSwitch::isClosed('marks_entry'));
    }
}
