<?php

namespace App\Services\Registration;

use App\Models\RegistrationDraft;
use App\Models\RegistrationDraftFile;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\User;
use App\Services\SecureFileVaultService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Registration drafts (FR-008/009): what the user typed survives leaving the form or a failed upload.
 * Files go to the encrypted vault BEFORE any database write; a rejected file touches nothing else.
 * Drafts are never deleted (status only) so no personal data disappears silently.
 */
class RegistrationDraftService
{
    public const MAX_PAYLOAD_BYTES = 65536;

    /** Draft file slots besides the DOCUMENT_TYPES keys. */
    public const EXTRA_SLOTS = ['PHOTO', 'SIGNATURE', 'GUARDIAN_REQUEST'];

    public function __construct(private SecureFileVaultService $vault)
    {
    }

    public static function slotIsValid(string $slot): bool
    {
        return in_array($slot, self::EXTRA_SLOTS, true) || array_key_exists($slot, StudentDocument::DOCUMENT_TYPES);
    }

    /** Text fields only: base64 images and files belong in draft files, never in the JSON. */
    public function cleanPayload(array $payload): array
    {
        foreach (array_keys($payload) as $key) {
            if (str_ends_with((string) $key, '_base64') || $key === 'attached_documents' || $key === 'documents') {
                unset($payload[$key]);
            }
        }

        return $payload;
    }

    public function identityKey(array $payload): ?string
    {
        $national = preg_replace('/\s+/', '', (string) ($payload['national_id'] ?? ''));
        $administrative = strtoupper(trim((string) ($payload['administrative_number'] ?? '')));
        $passport = strtoupper(trim((string) ($payload['passport_number'] ?? '')));

        return match (true) {
            $national !== '' => 'NID:' . $national,
            $administrative !== '' => 'ADM:' . $administrative,
            $passport !== '' => 'PSP:' . $passport,
            default => null,
        };
    }

    public function titleFor(array $payload): ?string
    {
        $title = trim(($payload['first_name'] ?? '') . ' ' . ($payload['family_name'] ?? ''));

        return $title !== '' ? mb_substr($title, 0, 150) : null;
    }

    /** Non-blocking duplicate hints. No ids or names are returned: a branch must not learn about another branch's records. */
    public function warningsFor(?string $identityKey, ?int $exceptDraftId = null): array
    {
        if (! $identityKey) {
            return [];
        }
        [$type, $value] = explode(':', $identityKey, 2);
        $column = ['NID' => 'national_id', 'ADM' => 'administrative_number', 'PSP' => 'passport_number'][$type];

        $warnings = [];
        if (Student::withoutGlobalScopes()->where($column, $value)->exists()) {
            $warnings[] = ['type' => 'DUPLICATE_IDENTITY', 'ref' => 'student'];
        }
        $draftQuery = RegistrationDraft::withoutGlobalScopes()->where('status', RegistrationDraft::STATUS_DRAFT)->where('identity_key', $identityKey);
        if ($exceptDraftId) {
            $draftQuery->where('id', '!=', $exceptDraftId);
        }
        if ($draftQuery->exists()) {
            $warnings[] = ['type' => 'DUPLICATE_IDENTITY', 'ref' => 'draft'];
        }

        return $warnings;
    }

    /**
     * Stores one file into the draft. Returns [file|null, error|null]; on error nothing was written.
     *
     * @return array{0: ?RegistrationDraftFile, 1: ?string}
     */
    public function attachFile(RegistrationDraft $draft, string $slot, UploadedFile $file, ?string $label, User $user): array
    {
        $stored = $this->vault->storeSecure($file, 'registration_drafts', $draft->branch_id);
        if (! $stored['success']) {
            return [null, $stored['error']];
        }

        $row = DB::transaction(function () use ($draft, $slot, $file, $label, $stored, $user) {
            // One file per slot except OTHER: the older row leaves the draft (its vault file is kept until a purge).
            if ($slot !== 'OTHER') {
                $draft->files()->where('slot', $slot)->delete();
            }

            $created = $draft->files()->create([
                'slot' => $slot,
                'label' => $label,
                'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                'vault_path' => $stored['path'],
                'mime_type' => $stored['mime'],
                'file_size' => $file->getSize(),
                'file_hash' => $stored['hash'],
                'uploaded_by' => $user->id,
            ]);
            $draft->touch();

            return $created;
        });

        return [$row, null];
    }

    public function filePayload(RegistrationDraftFile $f): array
    {
        return [
            'id' => $f->id, 'slot' => $f->slot, 'label' => $f->label, 'original_name' => $f->original_name,
            'mime_type' => $f->mime_type, 'url' => $this->vault->urlFor($f->vault_path),
        ];
    }
}
