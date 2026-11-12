<?php

namespace Tests\Feature\Documents;

use App\Models\Department;
use App\Models\IssuedDocument;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Owner decision 2026-11-12: a user assigned to sections reaches the documents of the students of those sections only. */
class SectionScopeDocumentsTest extends ArchiveTestCase
{
    private Department $secA;

    private Department $secB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fillSignatories(['transfer_pass_form']);
        $this->openModule();
        $this->secA = Department::create(['name' => 'شعبة أ', 'code' => 'SA']);
        $this->secB = Department::create(['name' => 'شعبة ب', 'code' => 'SB']);
    }

    private function inSection(StudentEnrollment $e, ?Department $d): StudentEnrollment
    {
        DB::table('student_enrollments')->where('id', $e->id)->update(['department_id' => $d?->id]);

        return $e->refresh();
    }

    /** A branch officer who can also open the archive (a per-user grant, as an admin would give). */
    private function viewer(): User
    {
        $u = $this->issuer();
        foreach (['documents.archive.view', 'documents.reissue', 'documents.reprint'] as $code) {
            $id = \App\Models\Permission::where('code', $code)->value('id');
            DB::table('user_permissions')->insertOrIgnore(['user_id' => $u->id, 'permission_id' => $id, 'is_granted' => true, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $u;
    }

    private function restricted(Department ...$sections): User
    {
        $u = $this->viewer();
        foreach ($sections as $s) {
            DB::table('user_sections')->insert(['user_id' => $u->id, 'department_id' => $s->id, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $u;
    }

    /** @return array{0: StudentEnrollment, 1: StudentEnrollment, 2: StudentEnrollment} own section, other section, no section */
    private function trio(): array
    {
        return [
            $this->inSection($this->approvedEnrollment(), $this->secA),
            $this->inSection($this->approvedEnrollment(), $this->secB),
            $this->inSection($this->approvedEnrollment(), null),
        ];
    }

    /** @isolates POST api/v1/documents/issue */
    public function test_issue_is_404_for_a_student_outside_the_sections_and_for_a_null_section(): void
    {
        [$a, $b, $n] = $this->trio();
        $u = $this->restricted($this->secA);

        $this->actingAs($u)->postJson('/api/v1/documents/issue', $this->body($b))->assertStatus(404);
        $this->actingAs($u)->postJson('/api/v1/documents/issue', $this->body($n))->assertStatus(404);
        $this->assertSame(0, IssuedDocument::withoutGlobalScopes()->count());
        $this->actingAs($u)->postJson('/api/v1/documents/issue', $this->body($a))->assertStatus(201);
    }

    /** @isolates POST api/v1/documents/issue */
    public function test_a_user_without_sections_and_an_hq_user_are_not_restricted(): void
    {
        [$a, $b, $n] = $this->trio();
        foreach ([$a, $b, $n] as $e) {
            $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(201);
        }
        // Section rows never restrict a global-scope user.
        $hq = $this->docHead();
        DB::table('user_sections')->insert(['user_id' => $hq->id, 'department_id' => $this->secA->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertFalse($hq->isSectionRestricted());
        $this->actingAs($hq)->getJson('/api/v1/documents')->assertOk()->assertJsonPath('meta.total', 3);
    }

    /** @isolates POST api/v1/documents/preflight */
    public function test_preflight_is_404_for_a_foreign_student(): void
    {
        [$a, $b, $n] = $this->trio();
        $u = $this->restricted($this->secA);

        $this->actingAs($u)->postJson('/api/v1/documents/preflight', $this->body($b))->assertStatus(404);
        $this->actingAs($u)->postJson('/api/v1/documents/preflight', $this->body($n))->assertStatus(404);
        $this->actingAs($u)->postJson('/api/v1/documents/preflight', $this->body($a))->assertOk();
    }

    /**
     * @isolates GET api/v1/documents
     * @isolates GET api/v1/documents/{id}
     * @isolates GET api/v1/documents/{id}/file
     */
    public function test_the_archive_list_show_and_file_hide_foreign_documents(): void
    {
        [$a, $b, $n] = $this->trio();
        $docA = $this->issueBranchDoc($a);
        $docB = $this->issueBranchDoc($b);
        $docN = $this->issueBranchDoc($n);
        $u = $this->restricted($this->secA);

        $ids = collect($this->actingAs($u)->getJson('/api/v1/documents')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$docA->id], $ids);
        $this->actingAs($u)->getJson("/api/v1/documents/{$docA->id}")->assertOk();
        $this->actingAs($u)->getJson("/api/v1/documents/{$docB->id}")->assertStatus(404);
        $this->actingAs($u)->getJson("/api/v1/documents/{$docN->id}")->assertStatus(404);
        $this->actingAs($u)->get("/api/v1/documents/{$docA->id}/file")->assertOk();
        $this->actingAs($u)->get("/api/v1/documents/{$docB->id}/file")->assertStatus(404);
        $this->actingAs($u)->get("/api/v1/documents/{$docN->id}/file")->assertStatus(404);
        $this->assertSame(0, (int) IssuedDocument::withoutGlobalScopes()->whereKey($docB->id)->value('print_count'), 'a refused reprint changes nothing');

        $all = collect($this->actingAs($this->viewer())->getJson('/api/v1/documents')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$docA->id, $docB->id, $docN->id], $all);
    }

    /** @isolates GET api/v1/documents/stale */
    public function test_the_stale_list_is_filtered(): void
    {
        [$a, $b] = $this->trio();
        $docA = $this->issueBranchDoc($a);
        $docB = $this->issueBranchDoc($b);
        DB::table('issued_documents')->whereIn('id', [$docA->id, $docB->id])->update(['source_changed_at' => now()]);
        $u = $this->restricted($this->secA);

        $ids = collect($this->actingAs($u)->getJson('/api/v1/documents/stale')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$docA->id], $ids);
        $this->assertSame(2, $this->actingAs($this->viewer())->getJson('/api/v1/documents/stale')->json('meta.total'));
    }

    /** @isolates POST api/v1/documents/{id}/reissue */
    public function test_reissue_of_a_foreign_document_is_404(): void
    {
        [$a, $b] = $this->trio();
        $docB = $this->issueBranchDoc($b);
        $u = $this->restricted($this->secA);

        $this->actingAs($u)->postJson("/api/v1/documents/{$docB->id}/reissue", ['reason' => 'سبب كاف للاختبار'])->assertStatus(404);
        $this->assertSame(1, IssuedDocument::withoutGlobalScopes()->count());
    }

    /** @isolates GET api/v1/documents/batch-candidates */
    public function test_batch_candidates_list_only_the_own_sections(): void
    {
        [$a, $b, $n] = $this->trio();
        $q = '?year=' . $a->academic_year_id . '&level=' . $a->study_year_id;
        $u = $this->restricted($this->secA);

        $r = $this->actingAs($u)->getJson('/api/v1/documents/batch-candidates' . $q)->assertOk();
        $this->assertSame([$a->student_id], collect($r->json('data'))->pluck('student_id')->all());
        $this->assertSame(1, $r->json('meta.total'));
        $this->assertSame(3, $this->actingAs($this->viewer())->getJson('/api/v1/documents/batch-candidates' . $q)->json('meta.total'));
    }

    /** @isolates POST api/v1/documents/batch */
    public function test_a_batch_refuses_a_foreign_student_with_a_plain_reason_and_issues_the_rest(): void
    {
        [$a, $b, $n] = $this->trio();
        $u = $this->restricted($this->secA);
        $id = $this->actingAs($u)->postJson('/api/v1/documents/batch', ['document_type' => 'TRANSFER_PASS_FORM', 'student_ids' => [$a->student_id, $b->student_id, $n->student_id]])
            ->assertStatus(202)->json('data.batch_id');
        $this->artisan('documents:process-batch')->assertSuccessful();

        $status = $this->actingAs($u)->getJson("/api/v1/documents/batch/{$id}")->json('data');
        $this->assertSame(1, $status['done']);
        $this->assertEqualsCanonicalizing([$b->student_id, $n->student_id], array_column($status['failed'], 'student_id'));
        foreach ($status['failed'] as $f) {
            $this->assertSame('SCOPE_FORBIDDEN', $f['gate']);
            $this->assertSame('هذا الطالب خارج الشعب المسندة إليك.', $f['message']);
        }
        $this->assertSame(1, IssuedDocument::withoutGlobalScopes()->count());
    }
}
