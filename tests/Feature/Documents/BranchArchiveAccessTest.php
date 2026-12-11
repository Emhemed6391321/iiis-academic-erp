<?php

namespace Tests\Feature\Documents;

use App\Models\Student;

/** 2.18.3: a branch finds what it issued in the archive (its own branch only) with one search box. */
class BranchArchiveAccessTest extends ArchiveTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->fillSignatories(['transfer_pass_form']);
        $this->openModule();
    }

    /**
     * @isolates GET api/v1/documents
     * @isolates GET api/v1/documents/{id}/file
     */
    public function test_branch_roles_open_the_archive_of_their_own_branch_only(): void
    {
        $own = $this->issueBranchDoc($this->approvedEnrollment());
        $foreign = $this->issueBranchDoc($this->approvedEnrollment($this->branchB));

        foreach (['branch_exams_officer', 'branch_manager'] as $role) {
            $user = $this->userWithRole($role, $this->branchA);
            $this->assertTrue($user->hasPermission('documents.archive.view'), $role);
            $ids = collect($this->actingAs($user)->getJson('/api/v1/documents')->assertOk()->json('data'))->pluck('id')->all();
            $this->assertSame([$own->id], $ids, $role);
        }
        $this->actingAs($this->issuer())->get("/api/v1/documents/{$own->id}/file")->assertOk();
        $this->actingAs($this->issuer())->get("/api/v1/documents/{$foreign->id}/file")->assertStatus(404);
    }

    /** @isolates GET api/v1/documents */
    public function test_one_search_box_finds_by_serial_name_or_academic_number(): void
    {
        $a = $this->issueBranchDoc($this->approvedEnrollment());
        $b = $this->issueBranchDoc($this->approvedEnrollment());
        $studentA = Student::withoutGlobalScopes()->findOrFail($a->student_id);
        Student::withoutGlobalScopes()->whereKey($studentA->id)->update(['academic_number' => '7766551']);
        $search = fn (string $q) => collect($this->actingAs($this->issuer())->getJson('/api/v1/documents?q=' . urlencode($q))->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$a->id], $search($a->serial_label));
        $this->assertSame([$a->id], $search('7766551'));
        $this->assertContains($a->id, $search($studentA->full_name));
        $this->assertNotContains($b->id, $search('7766551'));
        $this->assertSame([], $search('لا-يوجد'));

        $row = collect($this->actingAs($this->issuer())->getJson('/api/v1/documents')->json('data'))->firstWhere('id', $a->id);
        $this->assertSame('7766551', $row['academic_number']);
    }
}
