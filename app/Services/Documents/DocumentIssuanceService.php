<?php

namespace App\Services\Documents;

use App\Models\AcademicYear;
use App\Models\DocumentType;
use App\Models\IssuedDocument;
use App\Models\IssuedDocumentEvent;
use App\Models\IssuedDocumentSnapshot;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Documents\Renderers\DocumentRendererResolver;
use App\Services\Qr\LocalQrService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Issues one official document in the fixed order of contracts/services.md:
 *   1 gate -> 2 allocate the serial (own transaction, row ISSUING) -> 3 payload (signatories read on the server) -> 4 render + QR
 *   (outside any transaction) -> 5 write the file -> 6 one transaction: snapshot + SHA-256 + HMAC + status + event + audit
 *   -> 7 on ANY failure in 3-6 the row becomes VOID with a reason and only the unreferenced partial file is removed.
 * An audit failure rolls transaction 6 back (FR-027), so a document never exists without its audit entry.
 */
class DocumentIssuanceService
{
    public function __construct(
        private readonly IssuanceGate $gate,
        private readonly DocumentSerialAssigner $assigner,
        private readonly DocumentPayloadBuilder $payloads,
        private readonly DocumentRendererResolver $renderers,
        private readonly ArchiveStore $archive,
        private readonly LocalQrService $qr,
        private readonly AuditLedger $audit,
    ) {}

    /**
     * Runs every gate of issue() and nothing else: no serial, no file, no row.
     *
     * @throws Exceptions\IssuanceBlocked
     */
    public function preflight(IssueRequest $request, User $actor): GateResult
    {
        $type = DocumentType::query()->where('code', $request->documentType)->firstOrFail();
        $student = Student::withoutGlobalScopes()->findOrFail($request->studentId);
        $enrollment = $request->enrollmentId ? StudentEnrollment::withoutGlobalScopes()->findOrFail($request->enrollmentId) : null;

        return $this->gate->check($type, $student, $enrollment, $request->round, $actor);
    }

    /**
     * @throws Exceptions\IssuanceBlocked a gate stopped it before any serial was consumed
     */
    public function issue(IssueRequest $request, User $actor): IssuedDocument
    {
        $key = (string) config('app.document_signature_key');
        if ($key === '') {
            throw new RuntimeException('DOCUMENT_SIGNATURE_KEY is not defined; official documents cannot be signed.');
        }

        $type = DocumentType::query()->where('code', $request->documentType)->firstOrFail();
        $student = Student::withoutGlobalScopes()->findOrFail($request->studentId);
        $enrollment = $request->enrollmentId ? StudentEnrollment::withoutGlobalScopes()->findOrFail($request->enrollmentId) : null;

        $gate = $this->gate->check($type, $student, $enrollment, $request->round, $actor);
        $enrollment = $gate->enrollment;
        $year = $enrollment?->academicYear ?? AcademicYear::current();
        $serialYear = $year ? (int) Carbon::parse($year->start_date)->year : (int) now()->year;

        $document = $this->assigner->allocate($type, $serialYear, array_filter([
            'branch_id' => $student->branch_id,
            'student_id' => $student->id,
            'enrollment_id' => $enrollment?->id,
            'academic_year_id' => $year?->id,
            'round' => $gate->round,
            'issued_by' => $actor->id,
        ], fn ($v) => $v !== null));

        $path = null;
        try {
            $payload = $this->payloads->build($type, $gate->template, $student, $enrollment, now(), $gate->round);
            $payload['signatories'] = $gate->signatories;
            $payload['doc']['serial'] = $document->serial_label;
            $payload['doc']['qr_svg'] = $this->qr->svg(route('document.verify', ['uuid' => $document->document_uuid]));

            $rendered = $this->renderers->resolve()->render($type->template_view, $payload, (array) $gate->template->config);
            $path = $this->archive->write($serialYear, $type->code, $document->serial_label, $rendered->ext, $rendered->bytes);
            $fileSha = $rendered->sha256();

            $stored = $payload;
            unset($stored['doc']['qr_svg']); // derivable from the uuid; the archive file carries the rendered QR
            $snapshotJson = json_encode($stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $snapshotSha = hash('sha256', $snapshotJson);
            $signature = hash_hmac('sha256', implode('|', [$document->document_uuid, $type->code, $document->serial_label, $fileSha, $snapshotSha]), $key);

            DB::transaction(function () use ($document, $type, $gate, $payload, $actor, $student, $snapshotJson, $snapshotSha, $rendered, $path, $fileSha, $signature): void {
                IssuedDocumentSnapshot::create([
                    'issued_document_id' => $document->id,
                    'payload' => $snapshotJson,
                    'signatories' => $gate->signatories,
                    'template_id' => $gate->template->id,
                    'template_version' => $gate->template->version,
                    'template_config' => $gate->template->config,
                    'renderer' => $rendered->renderer,
                    'renderer_version' => $rendered->version,
                    'payload_sha256' => $snapshotSha,
                ]);

                $document->forceFill([
                    'file_path' => $path,
                    'file_sha256' => $fileSha,
                    'file_size' => strlen($rendered->bytes),
                    'hash_signature' => $signature,
                    'result_label' => $this->resultLabel($payload),
                    'status' => $type->requires_central_approval ? IssuedDocument::STATUS_PENDING_CENTRAL : IssuedDocument::STATUS_VALID,
                ])->save();

                $auditId = $this->audit->record(new AuditRecord(
                    eventType: 'DOCUMENT_ISSUED',
                    entityType: 'issued_document',
                    entityId: $document->id,
                    new: ['serial_label' => $document->serial_label, 'document_type' => $type->code, 'student_id' => $student->id, 'status' => $document->status],
                    actorId: $actor->id,
                    branchId: $student->branch_id ? (int) $student->branch_id : null,
                    description: 'إصدار وثيقة رسمية ' . $document->serial_label,
                ));

                IssuedDocumentEvent::create([
                    'issued_document_id' => $document->id, 'event' => 'ISSUED', 'actor_id' => $actor->id,
                    'meta' => ['renderer' => $rendered->renderer, 'status' => $document->status], 'audit_entry_id' => $auditId,
                ]);
            });
        } catch (Throwable $e) {
            $this->void($document, $e, $actor, $path);

            throw $e;
        }

        return $document->fresh();
    }

    /** What the public verification page shows as the result: the general result and the grade band, as printed on the form. */
    private function resultLabel(array $payload): ?string
    {
        $result = (string) ($payload['totals']['result'] ?? '');
        if ($result === '') {
            return null;
        }
        $band = (string) ($payload['totals']['band'] ?? '');

        return mb_substr($band === '' ? $result : "{$result} - {$band}", 0, 80);
    }

    /** Step 7: the number stays consumed and visible; only a file that no row references is removed. */
    private function void(IssuedDocument $document, Throwable $cause, User $actor, ?string $path): void
    {
        try {
            if ($path !== null) {
                $this->archive->deleteUnreferenced($path);
            }
            $document->refresh();
            $document->forceFill(['file_path' => null, 'file_sha256' => null, 'file_size' => null, 'hash_signature' => null, 'status' => IssuedDocument::STATUS_VOID])->save();
            IssuedDocumentEvent::create([
                'issued_document_id' => $document->id, 'event' => 'VOIDED', 'actor_id' => $actor->id,
                'reason' => mb_substr($cause::class . ': ' . $cause->getMessage(), 0, 500),
            ]);
        } catch (Throwable) {
            // never mask the original failure
        }
    }
}
