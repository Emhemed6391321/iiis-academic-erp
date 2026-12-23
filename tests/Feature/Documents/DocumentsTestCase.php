<?php

namespace Tests\Feature\Documents;

use App\Models\Branch;
use App\Models\DocumentType;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\Academic\EnrollmentLedger;
use App\Support\Modules\FeatureSwitch;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;

/** Base of the feature 006 tests: seeded roles, the document types and fixtures for students, enrollments and issuers. */
abstract class DocumentsTestCase extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        // the production directory of signature slots (existing codes such as conduct_cert); 006 adds its own codes by migration
        $this->seed(\Database\Seeders\OfficialSignatoriesSeeder::class);
        // five types were cancelled by the 2027-04-04 migration (checked in DocumentReviewDecisionsTest); their code still prints old copies
        DocumentType::query()->update(['is_active' => true]);
    }

    protected function openModule(): void
    {
        FeatureSwitch::set('official_documents', true);
    }

    protected function docType(string $code): DocumentType
    {
        return DocumentType::where('code', $code)->firstOrFail();
    }

    protected function enrollIn(Branch $branch, int $level = 1): StudentEnrollment
    {
        $this->actingAs($this->superAdmin());
        $student = $this->enrollStudent($branch);

        return app(EnrollmentLedger::class)->create([
            'student_id' => $student->id, 'academic_year_id' => $this->currentYear()->id, 'study_year_id' => $this->level($level)->id,
            'branch_id' => $branch->id, 'enrollment_type' => 'REGULAR', 'source' => 'MANUAL', 'department_id' => $student->department_id,
        ]);
    }

    /** @return array<string, mixed> the columns DocumentSerialAssigner does not fill itself */
    protected function rowAttributes(Student $student, User $issuer, array $overrides = []): array
    {
        return array_merge([
            'branch_id' => $student->branch_id,
            'student_id' => $student->id,
            'academic_year_id' => $this->currentYear()->id,
            'issued_by' => $issuer->id,
        ], $overrides);
    }
}
