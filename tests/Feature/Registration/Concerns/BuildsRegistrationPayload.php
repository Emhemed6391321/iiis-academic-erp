<?php

namespace Tests\Feature\Registration\Concerns;

use App\Models\Department;
use App\Models\StudyYear;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\AttachesAdmissionDocuments;

/**
 * A complete, valid registration request (all five wizard steps) for feature 002 tests.
 */
trait BuildsRegistrationPayload
{
    use AttachesAdmissionDocuments;

    protected const PDF_BYTES = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF";

    protected function registrationPayload(array $overrides = [], ?int $branchId = null, string $nid = '119912340001'): array
    {
        $base = [
            'nationality_category' => 'LIBYAN',
            'first_name' => 'اختبار', 'father_name' => 'أب', 'grandfather_name' => 'جد', 'family_name' => 'عائلة',
            'mother_name' => 'فاطمة محمد علي', 'national_id' => $nid,
            'gender' => 'MALE', 'birth_date' => '2009-01-01', 'birth_place' => 'بنغازي', 'nationality' => 'ليبي',
            'phone' => '0910000000', 'guardian_phone' => '0920000000', 'branch_id' => $branchId,
            'department_id' => Department::firstOrFail()->id,
            'current_study_year_id' => StudyYear::orderBy('level_order')->value('id'),
            'study_type' => 'REGULAR', 'health_status' => 'سليم', 'has_disability' => false,
            'chronic_diseases_list' => [],
        ];

        $payload = array_merge($base, $overrides);

        // Documents follow the (possibly overridden) context unless the test supplies its own list.
        if (! array_key_exists('attached_documents', $overrides)) {
            $payload = $this->withAdmissionDocuments($payload);
        }

        return $payload;
    }

    protected function pdfFile(string $name = 'doc.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::PDF_BYTES);
    }
}
