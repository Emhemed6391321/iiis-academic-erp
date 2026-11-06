<?php

namespace Tests\Feature\Safety;

use App\Exceptions\AuditWriteFailedException;
use App\Models\SystemAuditTrail;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Safety\Concerns\BuildsDeletionFixtures;
use Tests\TestCase;

/** US4 / FR-017, SC-004: a failed ledger write fails the action; only SystemAuditTrail::log() stays best-effort. */
class AuditLedgerFailLoudTest extends TestCase
{
    use RefreshDatabase, BuildsDeletionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        // the grading module is closed in production (CLOSED_MODULES); open it only for these tests
        $this->app->bind(\App\Http\Middleware\ModuleClosedMiddleware::class, fn () => new class {
            public function handle($request, \Closure $next, string $module = '')
            {
                return $next($request);
            }
        });
        config(['app.dev_bypass_secret' => 'phpunit-bypass']);
        $this->withHeader('X-Bypass-Shield', 'phpunit-bypass');
        $this->bootDeletionFixtures();
    }

    private function breakLedger(): void
    {
        DB::unprepared("CREATE TRIGGER t_block_audit BEFORE INSERT ON system_audit_trails BEGIN SELECT RAISE(ABORT, 'AUDIT_DOWN'); END;");
    }

    public function test_record_throws_instead_of_swallowing(): void
    {
        $this->actingAs($this->admin);
        $this->breakLedger();

        $this->expectException(AuditWriteFailedException::class);
        app(AuditLedger::class)->record(new AuditRecord('DELETION_BLOCKED'));
    }

    public function test_legacy_log_helper_stays_best_effort(): void
    {
        $this->actingAs($this->admin);
        $this->breakLedger();

        $this->assertNull(SystemAuditTrail::log('SOME_EVENT', 'وصف'));
    }

    public function test_grade_save_rolls_back_and_shows_an_arabic_error_when_the_ledger_fails(): void
    {
        $this->actingAs($this->admin);
        $course = $this->makeCourse();
        $gid = $this->makeGrade($this->makeStudent(), $course);
        $batchId = (int) DB::table('student_grades')->where('id', $gid)->value('grade_batch_id');
        $this->breakLedger();

        $response = $this->postJson('/api/v1/grades/batch-save', [
            'batch_id' => $batchId,
            'grades' => [['id' => $gid, 'final_exam_grade' => 20]],
        ]);

        $response->assertStatus(500)->assertJsonPath('success', false);
        $this->assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', $response->json('message'));
        $this->assertNull(DB::table('student_grades')->where('id', $gid)->value('final_exam_grade'));
        $this->assertSame(0, DB::table('grade_logs')->count());
    }
}
