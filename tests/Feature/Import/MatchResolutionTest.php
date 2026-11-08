<?php

namespace Tests\Feature\Import;

use App\Models\Permission;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsExecutionFixtures;
use Tests\Support\BuildsImportFixtures;

/** T038: the manual review of pending matches (FR-018/019, FR-016). */
class MatchResolutionTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;
    use BuildsExecutionFixtures;
    use BuildsImportFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->execSetup();
    }

    protected function tearDown(): void
    {
        $this->cleanImport();
        parent::tearDown();
    }

    /** A live student and a staged look-alike row (needs_review). @return array{0: int, 1: \App\Models\Student, 2: int} batch, student, row id */
    private function pending(array $rowOverrides = [], array $liveOverrides = []): array
    {
        $live = $this->liveStudent($liveOverrides + [
            'first_name' => 'أحمد', 'father_name' => 'عبد الله', 'grandfather_name' => 'سالم', 'family_name' => 'الفيتوري', 'birth_date' => '2001-05-05', 'birth_place' => 'طرابلس',
        ]);
        $id = $this->stage('students', [$this->studentRow(1, $rowOverrides + [
            'identity_national_id' => '219800000777', 'first_name' => 'احمد', 'father_name' => 'عبدالله', 'grandfather_name' => 'سالم', 'family_name' => 'الفيتورى', 'birth_date' => '2001-05-05',
            'birth_place' => 'مصراتة',
        ])]);

        return [$id, $live, (int) DB::table('import_rows')->where('import_batch_id', $id)->value('id')];
    }

    public function test_matches_lists_the_pending_rows_with_field_differences(): void
    {
        [$id, $live, $row] = $this->pending();
        $r = $this->actingAs($this->itUser())->getJson("/api/v1/import/batches/{$id}/matches")->assertOk();

        $item = $r->json('data.items.0');
        $this->assertSame($row, $item['row_id']);
        $this->assertSame('needs_review', $item['match_status']);
        $this->assertNotEmpty($item['match_label']);
        $candidate = $item['candidates'][0];
        $this->assertSame($live->id, $candidate['student_id']);
        $diff = collect($candidate['differences'])->firstWhere('field', 'birth_place');
        $this->assertSame('طرابلس', $diff['live']);
        $this->assertSame('مصراتة', $diff['imported']);
        $this->assertNotEmpty($diff['label']);
        $this->assertNull(collect($candidate['differences'])->firstWhere('field', 'birth_date'), 'equal values are not listed');
    }

    public function test_link_records_the_per_field_decisions_but_writes_nothing_live_before_execution(): void
    {
        [$id, $live, $row] = $this->pending();
        $before = $this->rowSnapshot('students');
        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id}/matches/{$row}/resolve", [
            'decision' => 'link', 'student_id' => $live->id, 'fields' => ['birth_place' => 'overwrite'],
        ])->assertOk();

        $this->assertSame($before, $this->rowSnapshot('students'), 'resolving is a review step: no live student changed');
        $r = DB::table('import_rows')->find($row);
        $this->assertSame('resolved', $r->match_status);
        $this->assertSame('link', $r->planned_action);
        $this->assertSame($live->id, (int) $r->matched_student_id);
        $change = DB::table('import_field_changes')->where('import_row_id', $row)->first();
        $this->assertSame('birth_place', $change->field);
        $this->assertSame('طرابلس', $change->old_value);
        $this->assertSame('مصراتة', $change->new_value);
        $this->assertNotNull($change->decided_by);
    }

    public function test_only_the_overwrite_fields_change_the_live_student_at_execution_and_keep_fields_never_do(): void
    {
        [$id, $live, $row] = $this->pending(['phone' => '0910000000'], ['phone' => '0920000000']);
        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id}/matches/{$row}/resolve", [
            'decision' => 'link', 'student_id' => $live->id, 'fields' => ['birth_place' => 'overwrite', 'phone' => 'keep'],
        ])->assertOk();
        $this->approveBatch($id)->assertOk();
        $this->execute($id)->assertExitCode(0);

        $fresh = DB::table('students')->find($live->id);
        $this->assertSame('مصراتة', $fresh->birth_place);
        $this->assertSame('0920000000', $fresh->phone, 'keep');
        $this->assertSame('أحمد', $fresh->first_name, 'fields with no decision are never overwritten');
        $this->assertSame(1, DB::table('students')->count(), 'no duplicate person');
    }

    public function test_create_and_skip_decisions(): void
    {
        [$id, , $row] = $this->pending();
        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id}/matches/{$row}/resolve", ['decision' => 'create'])->assertOk();
        $r = DB::table('import_rows')->find($row);
        $this->assertSame(['create', 'resolved'], [$r->planned_action, $r->match_status]);

        [$id2, , $row2] = $this->pending(['identity_national_id' => '219800000778', 'legacy_study_number' => '307499999']);
        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id2}/matches/{$row2}/resolve", ['decision' => 'skip'])->assertOk();
        $r = DB::table('import_rows')->find($row2);
        $this->assertSame(['skip', 'skipped'], [$r->planned_action, $r->status]);
    }

    public function test_invalid_decisions_are_refused_with_a_reason(): void
    {
        [$id, $live, $row] = $this->pending();
        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id}/matches/{$row}/resolve", ['decision' => 'merge'])->assertStatus(422);
        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id}/matches/{$row}/resolve", ['decision' => 'link', 'student_id' => 999999])->assertStatus(422);
        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id}/matches/{$row}/resolve", ['decision' => 'link', 'student_id' => $live->id, 'fields' => ['birth_place' => 'merge']])->assertStatus(422);
        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id}/matches/{$row}/resolve", ['decision' => 'link', 'student_id' => $live->id, 'fields' => ['national_id' => 'overwrite']])->assertStatus(422);
        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id}/matches/999999/resolve", ['decision' => 'skip'])->assertStatus(404);
    }

    public function test_create_is_refused_when_an_identifier_already_belongs_to_a_live_student(): void
    {
        $a = $this->liveStudent(['national_id' => '219800000010']);
        $b = $this->liveStudent();
        DB::table('legacy_study_numbers')->insert(['student_id' => $b->id, 'number' => '307400100', 'format' => '9', 'source' => 'import', 'created_at' => now(), 'updated_at' => now()]);
        $id = $this->stage('students', [$this->studentRow(7, ['identity_national_id' => '219800000010', 'legacy_study_number' => '307400100'])]);
        $row = (int) DB::table('import_rows')->where('import_batch_id', $id)->value('id');

        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id}/matches/{$row}/resolve", ['decision' => 'create'])->assertStatus(422)->assertJsonPath('code', 'IDENTIFIER_IN_USE');
        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id}/matches/{$row}/resolve", ['decision' => 'link', 'student_id' => $a->id])->assertOk();
        $this->assertSame($a->id, (int) DB::table('import_rows')->find($row)->matched_student_id);
        $this->assertNull(DB::table('import_issues')->where('import_row_id', $row)->where('code', 'E_IDENTITY_CONFLICT')->whereNull('resolved_at')->first(), 'the conflict issue is marked resolved');
    }

    public function test_an_exact_match_needs_no_review_and_cannot_be_resolved_through_the_review_endpoint(): void
    {
        $live = $this->liveStudent(['national_id' => '219800000001']);
        $id = $this->stage('students', [$this->studentRow(1, ['identity_national_id' => '219800000001'])]);
        $row = (int) DB::table('import_rows')->where('import_batch_id', $id)->value('id');
        $this->actingAs($this->itUser())->getJson("/api/v1/import/batches/{$id}/matches")->assertOk()->assertJsonPath('data.total', 0);
        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id}/matches/{$row}/resolve", ['decision' => 'skip'])->assertStatus(422);
        $this->assertSame($live->id, (int) DB::table('import_rows')->find($row)->matched_student_id);
    }

    public function test_unresolved_matches_block_the_approval_and_resolving_them_unblocks_it(): void
    {
        [$id, $live, $row] = $this->pending();
        $this->approveBatch($id)->assertStatus(422)->assertJsonPath('code', 'MATCHES_PENDING');
        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id}/matches/{$row}/resolve", ['decision' => 'link', 'student_id' => $live->id])->assertOk();
        $this->approveBatch($id)->assertOk();
    }

    public function test_the_permission_and_the_central_role_are_required(): void
    {
        [$id, $live, $row] = $this->pending();
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'))->getJson("/api/v1/import/batches/{$id}/matches")->assertStatus(403);
        $branch = $this->userWithRole('branch_manager', $this->branchA);
        DB::table('user_permissions')->insert(['user_id' => $branch->id, 'permission_id' => Permission::where('code', 'import.matches.resolve')->value('id'), 'is_granted' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($branch)->postJson("/api/v1/import/batches/{$id}/matches/{$row}/resolve", ['decision' => 'skip'])->assertStatus(403);
    }

    public function test_two_batches_touching_the_same_student_are_refused(): void
    {
        $live = $this->liveStudent(['national_id' => '219800000001']);
        $first = $this->stageApproved('students', [$this->studentRow(1, ['identity_national_id' => '219800000001'])]);
        $this->assertSame('approved', DB::table('import_batches')->where('id', $first)->value('status'));

        // a second batch holding a look-alike of the same student: linking it while the first is approved is refused
        $second = $this->stage('students', [$this->studentRow(2, [
            'identity_national_id' => '219800000999', 'legacy_study_number' => '307400999',
            'first_name' => $live->first_name, 'father_name' => $live->father_name, 'grandfather_name' => $live->grandfather_name, 'family_name' => $live->family_name, 'birth_date' => '2005-01-01',
        ])]);
        $row = (int) DB::table('import_rows')->where('import_batch_id', $second)->value('id');
        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$second}/matches/{$row}/resolve", ['decision' => 'link', 'student_id' => $live->id])
            ->assertStatus(409)->assertJsonPath('code', 'STUDENT_BUSY');
    }
}
