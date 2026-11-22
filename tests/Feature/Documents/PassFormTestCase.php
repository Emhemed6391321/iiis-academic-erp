<?php

namespace Tests\Feature\Documents;

use App\Contracts\Results\ResultsReadModel;
use App\Models\Branch;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\Results\ResultGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Shared fixtures of the US1 tests: an enrollment whose result is (or is not) centrally approved, signatories, a fake read model. */
abstract class PassFormTestCase extends DocumentsTestCase
{
    protected FakeResultsReadModel $results;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('issued_documents');
        $this->results = new FakeResultsReadModel();
        $this->app->instance(ResultsReadModel::class, $this->results);
        $this->mock(ResultGate::class, fn ($m) => $m->shouldReceive('assert')->byDefault());
        foreach (DB::table('official_document_signatories')->whereIn('document_code', ['transfer_pass_form', 'diploma_pass_form'])->get() as $row) {
            DB::table('official_document_signatories')->where('id', $row->id)->update([
                'custom_title_override' => $row->custom_title_override ?: 'مسمى', 'custom_name_override' => 'اسم ' . $row->slot_key,
            ]);
        }
    }

    /** Gives every signature slot of the given document codes a printed title and name (the client enters them in the settings screen). */
    protected function fillSignatories(array $codes): void
    {
        foreach (DB::table('official_document_signatories')->whereIn('document_code', $codes)->get() as $row) {
            DB::table('official_document_signatories')->where('id', $row->id)->update([
                'custom_title_override' => $row->custom_title_override ?: 'مسمى', 'custom_name_override' => 'اسم ' . $row->slot_key,
            ]);
        }
    }

    /** @return array<int, array<string, mixed>> twelve subject details, marks in hundredths */
    protected function twelve(): array
    {
        $out = [];
        for ($i = 1; $i <= 12; $i++) {
            $out[] = ['name' => "مادة رقم {$i}", 'max' => 10000, 'min' => 5000, 'mark' => 7000 + $i * 10, 'coursework' => 2000, 'exam' => 5000 + $i * 10, 'status' => 'PASS', 'outcome' => 'PASS'];
        }

        return $out;
    }

    protected function approvedEnrollment(?Branch $branch = null, string $type = 'REGULAR', ?array $subjects = null, array $opts = [], string $round = 'FIRST'): StudentEnrollment
    {
        $e = $this->enrollIn($branch ?? $this->branchA);
        if ($type !== 'REGULAR') {
            DB::table('student_enrollments')->where('id', $e->id)->update(['enrollment_type' => $type]);
            $e->refresh();
        }
        $this->results->put($e->id, $round, FakeResultsReadModel::view($e->id, $e->academic_year_id, $e->branch_id, $subjects ?? $this->twelve(),
            $opts + ['type' => $type, 'round' => $round, 'totals' => ['total_mark' => 84730, 'total_max' => 120000]]));

        return $e;
    }

    protected function issuer(?Branch $branch = null): User
    {
        return $this->userWithRole('branch_exams_officer', $branch ?? $this->branchA);
    }

    /** @return array<string, mixed> */
    protected function body(StudentEnrollment $e, string $type = 'TRANSFER_PASS_FORM', array $more = []): array
    {
        // diploma and grade-3 documents are for year-3 students only (IssuanceGate LEVEL_MISMATCH): move the fixture there
        if (str_starts_with($type, 'DIPLOMA_') || str_starts_with($type, 'GRADE3_')) {
            DB::table('student_enrollments')->where('id', $e->id)->update(['study_year_id' => $this->level(3)->id]);
        }

        return ['document_type' => $type, 'student_id' => $e->student_id, 'enrollment_id' => $e->id] + $more;
    }
}
