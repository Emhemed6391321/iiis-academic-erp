<?php

namespace App\Services\Registration;

use App\Models\RegistrationDraft;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\SystemAuditTrail;
use Illuminate\Http\Request;

/**
 * The server-side gate of the registration wizard (FR-005..007): evaluates ALL five steps in one pass against
 * the data-driven requirements. There is no server-side "current step" to trust, so a skipped step can never
 * reach enrolment. The controller still runs its own hard validation (formats, uniqueness, age rule); this
 * layer adds "is it filled?" and "is every mandatory document there?" per the settings.
 */
class RegistrationSubmissionService
{
    /** Fields that can be satisfied by an uploaded file or a base64 string instead of a plain input. */
    private const MEDIA_FIELDS = [
        'profile_photo_base64' => 'profile_photo',
        'signature_base64' => 'signature',
    ];

    public function __construct(private RegistrationRequirementResolver $resolver)
    {
    }

    /**
     * Mandatory fields that are blank or break an inline rule.
     *
     * @return array{errors: array<string,string[]>, steps: array<string,int>}
     */
    public function validateFields(Request $request, array $context): array
    {
        $resolved = $this->resolver->resolveForContext($context);
        $errors = [];
        $steps = [];

        foreach ($resolved['fields'] as $field) {
            $key = $field['key'];
            $steps[$key] = $field['step'];
            if (! $field['required']) {
                continue;
            }

            $value = $this->valueOf($request, $key);
            $label = $field['label'];

            if ($value === '') {
                $errors[$key][] = "حقل {$label} إلزامي.";
                continue;
            }

            $rules = (array) $field['rules'];
            if (isset($rules['min_words']) && count(preg_split('/\s+/u', trim($value), -1, PREG_SPLIT_NO_EMPTY)) < (int) $rules['min_words']) {
                $errors[$key][] = "{$label} يجب أن يتكون من {$rules['min_words']} كلمات على الأقل.";
            }
            if (isset($rules['digits']) && ! preg_match('/^\d{' . (int) $rules['digits'] . '}$/', preg_replace('/\s+/', '', $value))) {
                $errors[$key][] = "{$label} يجب أن يتكون من {$rules['digits']} رقماً بالضبط.";
            }
        }

        return ['errors' => $errors, 'steps' => $steps];
    }

    /**
     * Mandatory documents that neither came with the request nor sit in the draft.
     *
     * @param  string[]  $incomingTypes
     * @return string[] DOCUMENT_TYPES keys
     */
    public function missingDocuments(array $context, array $incomingTypes, ?RegistrationDraft $draft = null): array
    {
        $have = $incomingTypes;
        if ($draft) {
            $have = array_merge($have, $draft->files()->pluck('slot')->all());
        }

        return array_values(array_diff($this->resolver->requiredDocumentTypes($context), $have));
    }

    /** Logs the refused attempt and builds the 422 body for missing documents. */
    public function missingDocumentsResponse(array $missing, array $context, ?int $userId, ?int $branchId): array
    {
        $labels = array_map(fn ($t) => StudentDocument::DOCUMENT_TYPES[$t] ?? $t, $missing);
        $blind = $context['blind'] && in_array('DISABILITY_MEDICAL_REP', $missing, true);

        SystemAuditTrail::log(
            eventType: 'STUDENT_CREATION_BLOCKED',
            description: 'منع قيد طالب جديد لعدم إرفاق المستندات الإلزامية: ' . implode('، ', $labels) . '.',
            payload: ['missing_documents' => $missing, 'nationality_category' => $context['nationality_category']],
            userId: $userId,
            branchId: $branchId,
            severity: 'WARNING'
        );

        return [
            'success' => false,
            'code' => $blind ? 'BLIND_REPORT_REQUIRED' : 'MISSING_DOCUMENTS',
            'message' => $blind
                ? 'الحالة الصحية «كفيف» تتطلب إرفاق التقرير الطبي قبل اعتماد القيد.'
                : 'لا يمكن قيد الطالب قبل رفع المستندات الإلزامية: ' . implode('، ', $labels) . '.',
            'missing_documents' => $missing,
            'errors_by_step' => ['5' => $labels],
        ];
    }

    /** Groups field errors by wizard step (the step of the resolved field, identity/birth fields default to 1). */
    public function groupByStep(array $errors, array $stepOf): array
    {
        $byStep = [];
        foreach ($errors as $field => $messages) {
            $step = $stepOf[$field] ?? (RegistrationRequirementsRepository::FIELD_CATALOG[$field][1] ?? ($field === 'documents' ? 5 : 1));
            foreach ($messages as $message) {
                $byStep[(string) $step][] = $message;
            }
        }
        ksort($byStep);

        return $byStep;
    }

    private function valueOf(Request $request, string $key): string
    {
        if (isset(self::MEDIA_FIELDS[$key])) {
            $file = self::MEDIA_FIELDS[$key];

            return ($request->hasFile($file) || trim((string) $request->input($key, '')) !== '') ? '1' : '';
        }

        $value = $request->input($key);

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** Draft that the submit refers to (null when none), restricted to the caller's branch by the model scope. */
    public function draftFor(Request $request): ?RegistrationDraft
    {
        $id = $request->input('draft_id');

        return $id ? RegistrationDraft::where('status', RegistrationDraft::STATUS_DRAFT)->find($id) : null;
    }

    /** Photo/signature kept in the draft become the student's media columns (the request's own uploads win). */
    public function draftMediaColumns(RegistrationDraft $draft): array
    {
        $slots = $draft->files()->get()->keyBy('slot');
        $columns = [];
        if ($slots->has('PHOTO')) {
            $columns['profile_photo_path'] = $slots['PHOTO']->vault_path;
        }
        if ($slots->has('SIGNATURE')) {
            $columns['digital_signature_path'] = $slots['SIGNATURE']->vault_path;
        }

        return $columns;
    }

    /**
     * Attaches the draft's document files to the new student (the vault file is reused, not re-encrypted) and closes the draft.
     * A type the request already supplied is not duplicated.
     */
    public function convertDraft(RegistrationDraft $draft, Student $student, ?int $userId): void
    {
        $have = StudentDocument::where('student_id', $student->id)->pluck('document_type')->all();

        foreach ($draft->files()->get() as $file) {
            if (! array_key_exists($file->slot, StudentDocument::DOCUMENT_TYPES)) {
                continue;
            }
            if ($file->slot !== 'OTHER' && in_array($file->slot, $have, true)) {
                continue;
            }
            StudentDocument::create([
                'student_id' => $student->id,
                'document_type' => $file->slot,
                'original_name' => $file->original_name,
                'file_size' => $file->file_size,
                'mime_type' => $file->mime_type,
                'is_required' => in_array($file->slot, $this->resolver->requiredDocumentTypes($this->resolver->contextForStudent($student)), true),
                'file_path' => $file->vault_path,
                'file_hash' => $file->file_hash,
                'notes' => $file->label,
                'uploaded_by' => $userId ?? $file->uploaded_by,
            ]);
            if ($file->slot === 'PERSONAL_PHOTO' && blank($student->profile_photo_path)) {
                $student->update(['profile_photo_path' => $file->vault_path]);
            } elseif ($file->slot === 'DISABILITY_MEDICAL_REP' && blank($student->medical_report_path)) {
                $student->update(['medical_report_path' => $file->vault_path]);
            }
        }

        $draft->forceFill(['status' => RegistrationDraft::STATUS_CONVERTED, 'student_id' => $student->id])->save();
    }

    /** Non-Libyan or student-model helper kept here so controllers do not duplicate context building. */
    public function contextFor(Request $request): array
    {
        return $this->resolver->context($request->all());
    }

    /** Context of an existing student (HQ approval, pending list). */
    public function contextForStudent(Student $student): array
    {
        return $this->resolver->contextForStudent($student);
    }
}
