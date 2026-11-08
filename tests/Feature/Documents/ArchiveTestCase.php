<?php

namespace Tests\Feature\Documents;

use App\Models\IssuedDocument;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/** Fixtures of the US3 tests: an issued document of a branch or central type, and its archived bytes. */
abstract class ArchiveTestCase extends PassFormTestCase
{
    protected function dir(): User
    {
        return $this->userWithRole('hq_studies_exams_office_director');
    }

    protected function docHead(): User
    {
        return $this->userWithRole('hq_documents_unit_head');
    }

    protected function issueBranchDoc(?StudentEnrollment $e = null): IssuedDocument
    {
        $this->openModule();
        $e ??= $this->approvedEnrollment();
        $branch = (int) $e->branch_id === (int) $this->branchB->id ? $this->branchB : $this->branchA;
        $id = $this->actingAs($this->issuer($branch))->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(201)->json('data.id');

        return IssuedDocument::withoutGlobalScopes()->findOrFail($id);
    }

    protected function issueCentralDoc(?StudentEnrollment $e = null): IssuedDocument
    {
        $this->openModule();
        $e ??= $this->approvedEnrollment();
        $id = $this->actingAs($this->docHead())->postJson('/api/v1/documents/issue', $this->body($e, 'DIPLOMA_PASS_FORM'))->assertStatus(201)->json('data.id');

        return IssuedDocument::withoutGlobalScopes()->findOrFail($id);
    }

    protected function archivedBytes(IssuedDocument $d): string
    {
        return (string) Storage::disk('issued_documents')->get($d->file_path);
    }
}
