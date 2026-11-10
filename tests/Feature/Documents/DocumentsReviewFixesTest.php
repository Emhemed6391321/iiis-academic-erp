<?php

namespace Tests\Feature\Documents;

use App\Models\Student;
use Illuminate\Support\Facades\DB;

/** Review follow-up: no self approval, and a full name of several words finds the student. */
class DocumentsReviewFixesTest extends ArchiveTestCase
{
    public function test_the_issuer_cannot_approve_his_own_document(): void
    {
        DB::table('document_types')->where('code', 'TRANSFER_PASS_FORM')->update(['requires_central_approval' => true]);
        $doc = $this->issueBranchDoc();
        $dir = $this->dir();
        DB::table('issued_documents')->where('id', $doc->id)->update(['issued_by' => $dir->id]);

        $r = $this->actingAs($dir)->postJson("/api/v1/documents/{$doc->id}/approve-central")->assertStatus(403);
        $this->assertSame('SELF_APPROVAL', $r->json('code'));
        $this->assertSame('PENDING_CENTRAL', $doc->fresh()->status);

        DB::table('issued_documents')->where('id', $doc->id)->update(['issued_by' => $this->issuer()->id]);
        $this->actingAs($dir)->postJson("/api/v1/documents/{$doc->id}/approve-central")->assertOk();
    }

    public function test_the_archive_finds_a_student_by_a_full_name_of_several_words(): void
    {
        $doc = $this->issueBranchDoc();
        $s = Student::withoutGlobalScopes()->findOrFail($doc->student_id);
        $s->forceFill(['first_name' => 'محمد', 'father_name' => 'علي', 'grandfather_name' => 'سالم', 'family_name' => 'الفيتوري'])->save();

        $ids = fn (string $q) => collect($this->actingAs($this->dir())->getJson('/api/v1/documents?student=' . urlencode($q))->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($doc->id, $ids('محمد علي سالم الفيتوري'));
        $this->assertContains($doc->id, $ids('محمد الفيتوري'));
        $this->assertNotContains($doc->id, $ids('محمد خالد'));
    }

    public function test_the_students_list_finds_a_student_by_a_full_name_of_several_words(): void
    {
        $doc = $this->issueBranchDoc();
        $s = Student::withoutGlobalScopes()->findOrFail($doc->student_id);
        $s->forceFill(['first_name' => 'محمد', 'father_name' => 'علي', 'grandfather_name' => 'سالم', 'family_name' => 'الفيتوري'])->save();

        $r = $this->actingAs($this->userWithRole('super_admin'))->getJson('/api/v1/students?search=' . urlencode('محمد علي الفيتوري'))->assertOk();
        $this->assertContains($s->id, collect($r->json('data.data'))->pluck('id')->all());
    }
}
