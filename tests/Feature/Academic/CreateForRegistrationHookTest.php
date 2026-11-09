<?php

namespace Tests\Feature\Academic;

use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\StudentEnrollment;
use App\Services\Academic\EnrollmentLedger;
use App\Services\Registration\RegistrationEnrollmentService;
use App\Services\StudentDocumentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Registration\Concerns\BuildsRegistrationPayload;
use Tests\Feature\Registration\RegistrationTestCase;
use Tests\Support\BuildsEnrollmentFixtures;

/** T104 / K-9: 002's RegistrationEnrollmentService creates the ledger row in the same transaction. */
class CreateForRegistrationHookTest extends RegistrationTestCase
{
    use BuildsEnrollmentFixtures;
    use BuildsRegistrationPayload;

    private function pending(string $nid, array $overrides = []): Student
    {
        $s = $this->makeStudentIn($this->branchA, $nid, 'PENDING_HQ');
        if ($overrides) {
            Student::withoutGlobalScopes()->whereKey($s->id)->update($overrides);
        }
        foreach (app(StudentDocumentService::class)->requiredTypesFor($s) as $type) {
            $path = "secure_vault/test/{$s->id}/{$type}.enc";
            Storage::disk('local')->put($path, 'x');
            StudentDocument::forceCreate([
                'student_id' => $s->id, 'document_type' => $type, 'original_name' => "$type.pdf", 'file_size' => 10,
                'mime_type' => 'application/pdf', 'is_required' => true, 'file_path' => $path,
                'file_hash' => hash('sha256', $type), 'uploaded_by' => $this->gm->id,
            ]);
        }

        return Student::withoutGlobalScopes()->find($s->id);
    }

    /** Staging QA 2026-11-09: the ordinary (direct) registration path skipped the ledger row. */
    public function test_a_direct_registration_creates_its_ledger_row(): void
    {
        $id = $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->registrationPayload([], $this->branchA->id))
            ->assertCreated()->json('student.id');

        $row = StudentEnrollment::withoutGlobalScopes()->where('student_id', $id)->sole();
        $this->assertSame('REGISTRATION', $row->source);
    }

    public function test_enroll_creates_exactly_one_registration_row(): void
    {
        $s = $this->pending('710000000001', ['study_type' => 'INTISAB']);
        $this->actingAs($this->gm);

        app(RegistrationEnrollmentService::class)->enroll($s, $this->gm, null);

        $row = StudentEnrollment::withoutGlobalScopes()->where('student_id', $s->id)->sole();
        $this->assertSame('REGISTRATION', $row->source);
        $this->assertSame('ENROLLED', $row->annual_status);
        $this->assertSame($this->branchA->id, (int) $row->branch_id);
        $this->assertSame((int) $s->current_study_year_id, (int) $row->study_year_id);
        $this->assertSame('INTISAB', $row->enrollment_type);
        $this->assertSame((int) $s->enrolled_academic_year_id, (int) $row->academic_year_id);
    }

    public function test_repeat_call_is_idempotent(): void
    {
        $s = $this->pending('710000000002');
        $this->actingAs($this->gm);
        $ledger = app(EnrollmentLedger::class);

        $a = $ledger->createForRegistration($s);
        $b = $ledger->createForRegistration($s);

        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, StudentEnrollment::withoutGlobalScopes()->where('student_id', $s->id)->count());
    }

    public function test_a_ledger_failure_rolls_the_registration_back(): void
    {
        $s = $this->pending('710000000003');
        $this->actingAs($this->gm);
        $this->app->instance(EnrollmentLedger::class, new class extends EnrollmentLedger {
            public function __construct() {}

            public function createForRegistration(Student $student): StudentEnrollment
            {
                throw new \RuntimeException('simulated ledger failure');
            }
        });

        try {
            app(RegistrationEnrollmentService::class)->enroll($s, $this->gm, null);
            $this->fail('the failure must surface');
        } catch (\RuntimeException $e) {
            $this->assertSame('simulated ledger failure', $e->getMessage());
        }

        $fresh = Student::withoutGlobalScopes()->find($s->id);
        $this->assertSame('PENDING_HQ', $fresh->academic_status);
        $this->assertNull($fresh->approved_at);
    }

    public function test_guarded_call_is_a_noop_when_the_table_is_absent(): void
    {
        $s = $this->pending('710000000004');
        $this->actingAs($this->gm);
        Schema::dropIfExists('enrollment_status_changes');
        Schema::dropIfExists('student_enrollments');

        app(RegistrationEnrollmentService::class)->enroll($s, $this->gm, null);

        $this->assertSame('ENROLLED_ACTIVE', Student::withoutGlobalScopes()->find($s->id)->academic_status);
    }

    public function test_a_student_without_a_level_does_not_block_the_registration_but_is_reported(): void
    {
        $s = $this->pending('710000000005');
        $this->orphan($s->id, 'current_study_year_id');
        $s = Student::withoutGlobalScopes()->find($s->id);
        $this->actingAs($this->gm);

        app(RegistrationEnrollmentService::class)->enroll($s, $this->gm, null);

        $this->assertSame('ENROLLED_ACTIVE', Student::withoutGlobalScopes()->find($s->id)->academic_status);
        $this->assertSame(0, StudentEnrollment::withoutGlobalScopes()->where('student_id', $s->id)->count());
        $this->assertSame(1, DB::table('academic_review_items')->where('kind', 'BACKFILL_EXCEPTION')->where('entity_id', $s->id)->count());
    }

    public function test_nightly_backfill_picks_up_a_student_created_while_the_hook_was_off(): void
    {
        $s = $this->makeStudentIn($this->branchA, '710000000006');
        DB::table('students')->where('id', $s->id)->update(['created_at' => now()->subHours(3)]);
        $this->assertSame(0, StudentEnrollment::withoutGlobalScopes()->count());

        $this->artisan('enrollments:backfill --since="2 days ago"')->assertExitCode(0);

        $row = StudentEnrollment::withoutGlobalScopes()->where('student_id', $s->id)->sole();
        $this->assertSame('BACKFILL', $row->source);
    }
}
