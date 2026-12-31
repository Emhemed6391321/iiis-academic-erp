<?php

namespace App\Services\Documents;

use App\Models\DocumentType;
use App\Models\IssuedDocument;
use App\Models\IssuedDocumentSnapshot;
use App\Services\Documents\Payloads\TermReportCard;
use Throwable;

/**
 * Public verification of an archived official document (feature 006 US2). The ONLY place that decides what a stranger may see:
 * {@see self::WHITELIST}. National id, address, phone, marks, hashes, student id and the revoke reason are never returned.
 * An unknown, voided or half-issued document answers `null` (the caller renders one uniform not-found).
 */
class VerificationService
{
    public const STATUS_TAMPERED = 'TAMPERED';

    /** The fixed, contract-tested set of fields of `document` in the public response. */
    public const WHITELIST = ['type', 'serial', 'student_name', 'result', 'academic_year', 'issuer', 'issued_on', 'revoked_on', 'reissued'];

    public function __construct(private readonly ArchiveStore $archive) {}

    /**
     * @return array{exists: true, status: string, is_valid: bool, document: array<string, mixed>|null}|null
     */
    public function lookup(string $uuid): ?array
    {
        $document = IssuedDocument::withoutGlobalScopes()->where('document_uuid', $uuid)->first();
        if ($document === null || in_array($document->status, [IssuedDocument::STATUS_ISSUING, IssuedDocument::STATUS_VOID], true)) {
            return null;
        }

        if (! $this->intact($document)) {
            // a document whose archive no longer matches what was signed shows no content at all
            return ['exists' => true, 'status' => self::STATUS_TAMPERED, 'is_valid' => false, 'document' => null];
        }

        return [
            'exists' => true,
            'status' => $document->status,
            'is_valid' => $document->status === IssuedDocument::STATUS_VALID,
            'document' => $this->summary($document),
        ];
    }

    /** HMAC over the signed material, the stored snapshot hash and the archived file hash must all still agree. */
    public function intact(IssuedDocument $document): bool
    {
        $key = (string) config('app.document_signature_key');
        $snapshot = IssuedDocumentSnapshot::query()->where('issued_document_id', $document->id)->first();
        $type = DocumentType::query()->find($document->document_type_id);
        if ($key === '' || $snapshot === null || $type === null || $document->hash_signature === null) {
            return false;
        }
        if (! hash_equals($snapshot->payload_sha256, hash('sha256', (string) $snapshot->payload))) {
            return false;
        }
        $expected = hash_hmac('sha256', implode('|', [$document->document_uuid, $type->code, $document->serial_label, $document->file_sha256, $snapshot->payload_sha256]), $key);
        if (! hash_equals($expected, (string) $document->hash_signature)) {
            return false;
        }
        try {
            return $this->archive->verify($document);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The full term report card for the public page (owner request 2027-02-28): the card is handed to the parent, and its QR shows
     * the same card. Only a VALID, intact S1/P1 report card answers; every other document keeps the summary alone, and the JSON
     * answer never carries it.
     *
     * @return array{title: string, level: string, section: string, year: string, labels: array<string, string>, show: array<string, bool>, rows: array<int, array<string, mixed>>, totals: array<string, string>, note: string}|null
     */
    public function reportCard(string $uuid): ?array
    {
        $document = IssuedDocument::withoutGlobalScopes()->where('document_uuid', $uuid)->first();
        if ($document === null || $document->status !== IssuedDocument::STATUS_VALID) {
            return null;
        }
        $code = (string) DocumentType::query()->whereKey($document->document_type_id)->value('code');
        if (! isset(TermReportCard::TERMS[$code]) || ! $this->intact($document)) {
            return null;
        }
        $payload = json_decode((string) IssuedDocumentSnapshot::query()->where('issued_document_id', $document->id)->value('payload'), true) ?: [];
        $card = (array) ($payload['card'] ?? []);

        return [
            'title' => (string) ($payload['doc']['title'] ?? ''),
            'level' => (string) ($payload['enrollment']['level'] ?? ''),
            'section' => (string) ($payload['enrollment']['section'] ?? ''),
            'year' => $this->year($payload),
            'labels' => ['coursework' => (string) ($card['coursework_label'] ?? ''), 'exam' => (string) ($card['exam_label'] ?? '')],
            'show' => [
                'coursework' => (bool) ($card['show_coursework'] ?? true),
                'exam' => (bool) ($card['show_exam'] ?? true),
                'total' => (bool) ($card['show_total'] ?? true),
            ],
            'rows' => array_map(fn (array $r) => [
                'subject' => (string) ($r['subject'] ?? ''), 'max' => (string) ($r['max'] ?? ''),
                'coursework' => (string) ($r['coursework'] ?? ''), 'exam' => (string) ($r['exam'] ?? ''),
                'total' => (string) ($r['total'] ?? ''), 'grade' => (string) ($r['grade'] ?? ''),
                'follow_up' => ($r['grade'] ?? '') === TermReportCard::FOLLOW_UP,
            ], array_values((array) ($payload['rows'] ?? []))),
            'totals' => [
                'mark' => (string) ($payload['totals']['mark'] ?? ''), 'max' => (string) ($payload['totals']['max'] ?? ''),
                'percentage' => (string) ($payload['totals']['percentage'] ?? ''),
            ],
            'note' => (string) ($card['note'] ?? ''),
        ];
    }

    /** @return array<string, mixed> exactly {@see self::WHITELIST} */
    private function summary(IssuedDocument $document): array
    {
        $snapshot = IssuedDocumentSnapshot::query()->where('issued_document_id', $document->id)->first();
        $payload = json_decode((string) $snapshot?->payload, true) ?: [];
        $type = DocumentType::query()->find($document->document_type_id);

        return [
            'type' => (string) $type?->name_ar,
            'serial' => (string) $document->serial_label,
            'student_name' => (string) ($payload['student']['full_name'] ?? ''),
            'result' => (string) ($document->result_label ?? ''),
            'academic_year' => $this->year($payload),
            'issuer' => (string) ($payload['header']['institute'] ?? ''),
            'issued_on' => \App\Support\InstituteClock::show($document->issued_at, 'Y-m-d'),
            'revoked_on' => \App\Support\InstituteClock::show($document->revoked_at, 'Y-m-d'),
            'reissued' => $document->status === IssuedDocument::STATUS_REISSUED,
        ];
    }

    /** @param  array<string, mixed>  $payload */
    private function year(array $payload): string
    {
        $hijri = (string) ($payload['enrollment']['year_hijri'] ?? '');
        $gregorian = (string) ($payload['enrollment']['year_gregorian'] ?? '');

        return trim($hijri !== '' && $gregorian !== '' ? "{$hijri} هـ / {$gregorian} م" : $hijri . $gregorian);
    }
}
