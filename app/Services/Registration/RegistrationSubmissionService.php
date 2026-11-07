<?php

namespace App\Services\Registration;

use App\Models\AdministrativeRequest;
use App\Models\AdministrativeRequestFile;
use App\Models\RegistrationDraft;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\SystemAuditTrail;
use App\Models\User;
use App\Services\AdministrativeRequestService;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\SecureFileVaultService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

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

    public function __construct(
        private RegistrationRequirementResolver $resolver,
        private ?SecureFileVaultService $vault = null,
    ) {
        $this->vault ??= app(SecureFileVaultService::class);
    }

    /** Institute setting: with 1 only holders of students.approve_branch may enrol (US9). Release default 0 = today's behaviour. */
    public const FLAG_ENFORCE_APPROVAL = 'registration.enforce_branch_approval_permission';

    public static function approvalEnforced(): bool
    {
        return in_array((string) \App\Services\AdminSettingsService::getSetting(self::FLAG_ENFORCE_APPROVAL, '0'), ['1', 'true'], true);
    }

    /** May this user finalise a registration (direct enrolment or exceptional submission)? */
    public static function canApprove(?User $user): bool
    {
        if (! self::approvalEnforced()) {
            return true;
        }

        return $user !== null && $user->hasPermission('students.approve_branch');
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

    // ---------------------------------------------------------------- exceptional registration (US3)

    /**
     * Existing student (any status, any branch) or pending request holding one of the identity keys.
     *
     * @return array{type:string,id:int,ref:string}|null
     */
    public function findDuplicateIdentity(array $identity): ?array
    {
        $keys = array_filter(array_intersect_key($identity, array_flip(['national_id', 'administrative_number', 'passport_number'])));
        if ($keys === []) {
            return null;
        }
        $match = function (Builder $q) use ($keys) {
            foreach ($keys as $field => $value) {
                $q->orWhere($field, $value);
            }
        };

        $student = Student::withoutGlobalScopes()->where($match)->first();
        if ($student) {
            return ['type' => 'student', 'id' => (int) $student->id, 'ref' => (string) ($student->academic_number ?: '#' . $student->id)];
        }

        $request = AdministrativeRequest::withoutGlobalScopes()->where('status', AdministrativeRequest::STATUS_PENDING)->where($match)->first();

        return $request ? ['type' => 'request', 'id' => (int) $request->id, 'ref' => (string) $request->request_no] : null;
    }

    /** Is the justification long enough (FR-017)? */
    public static function justificationOk(?string $text): bool
    {
        return mb_strlen(trim((string) $text)) >= 10 && mb_strlen((string) $text) <= 2000;
    }

    /** True when a guardian request came with the request or sits in the draft. Nothing is stored here. */
    public function hasGuardianRequest(Request $request, ?RegistrationDraft $draft): bool
    {
        if ($request->hasFile('guardian_request')) {
            return true;
        }

        return $draft ? $draft->files()->where('slot', 'GUARDIAN_REQUEST')->exists() : false;
    }

    /**
     * Stores the guardian request in the vault (or reuses the draft's file).
     *
     * @return array{path:string,mime:string,hash:string,size:int,name:string,fresh:bool}|string a vault meta array, or an error message
     */
    public function storeGuardianRequest(Request $request, ?RegistrationDraft $draft, ?int $branchId): array|string
    {
        if ($request->hasFile('guardian_request')) {
            /** @var UploadedFile $file */
            $file = $request->file('guardian_request');
            $stored = $this->vault->storeSecure($file, 'admin_requests', $branchId);
            if (! $stored['success']) {
                return (string) $stored['error'];
            }

            return ['path' => $stored['path'], 'mime' => $stored['mime'], 'hash' => $stored['hash'], 'size' => (int) $file->getSize(), 'name' => mb_substr($file->getClientOriginalName(), 0, 255), 'fresh' => true];
        }

        $row = $draft?->files()->where('slot', 'GUARDIAN_REQUEST')->first();

        return $row
            ? ['path' => $row->vault_path, 'mime' => $row->mime_type, 'hash' => $row->file_hash, 'size' => (int) $row->file_size, 'name' => $row->original_name, 'fresh' => false]
            : 'ملف طلب ولي الأمر إلزامي.';
    }

    /**
     * Creates the single administrative request of an exceptional registration (inside the caller's transaction):
     * request row (reasons, payload), the guardian file row and the ledger entry.
     *
     * @param  string[]  $reasons
     * @param  array{path:string,mime:string,hash:string,size:int,name:string}|null  $guardian
     */
    public function createExceptionalRequest(Student $student, array $reasons, string $justification, ?array $guardian, User $user, array $details = [], ?int $draftId = null): AdministrativeRequest
    {
        $service = app(AdministrativeRequestService::class);

        $request = $service->submit([
            'request_type' => $reasons[0],
            'subject_name' => (string) $student->full_name,
            'national_id' => $student->national_id,
            'passport_number' => $student->passport_number,
            'administrative_number' => $student->administrative_number,
            'justification' => trim($justification),
            'student_id' => $student->id,
            'reasons' => $reasons,
            'payload' => [
                'justification' => trim($justification),
                'academic_year_id' => $student->enrolled_academic_year_id,
                'draft_id' => $draftId,
                'routing' => ['reasons' => $reasons, 'details' => $details],
            ],
        ], (int) $student->branch_id, $user);

        if ($guardian) {
            $file = AdministrativeRequestFile::create([
                'request_id' => $request->id,
                'slot' => 'GUARDIAN_REQUEST',
                'original_name' => $guardian['name'],
                'vault_path' => $guardian['path'],
                'mime_type' => $guardian['mime'],
                'file_size' => $guardian['size'],
                'file_hash' => $guardian['hash'],
                'uploaded_by' => $user->id,
            ]);
            $payload = (array) $request->payload;
            $payload['guardian_request_file_id'] = $file->id;
            AdministrativeRequest::withoutGlobalScopes()->whereKey($request->id)->update(['payload' => json_encode($payload, JSON_UNESCAPED_UNICODE)]);
            $request = AdministrativeRequest::withoutGlobalScopes()->find($request->id);
        }

        app(AuditLedger::class)->record(new AuditRecord(
            eventType: 'REGISTRATION_ROUTED_EXCEPTIONAL',
            entityType: 'administrative_request',
            entityId: $request->id,
            new: ['reasons' => $reasons, 'student_id' => $student->id],
            requestNo: $request->request_no,
            actorId: $user->id,
            branchId: (int) $student->branch_id,
            description: "رُفع طلب تسجيل استثنائي {$request->request_no} (" . implode('، ', $reasons) . ')',
            payload: ['student_id' => $student->id, 'reasons' => $reasons],
        ));

        return $request;
    }
}
