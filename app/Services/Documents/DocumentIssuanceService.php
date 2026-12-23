<?php

namespace App\Services\Documents;

use App\Contracts\Results\ResultsReadModel;
use App\Models\AcademicYear;
use App\Models\DocumentType;
use App\Models\IssuedDocument;
use App\Models\IssuedDocumentEvent;
use App\Models\IssuedDocumentSnapshot;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\Academic\RuleSetResolver;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Documents\Exceptions\DocumentActionRefused;
use App\Services\Documents\Payloads\TermReportCard;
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
        private readonly VerificationService $verification,
        private readonly ResultsReadModel $results,
        private readonly RuleSetResolver $rules,
    ) {}

    /**
     * Runs every gate of issue() and nothing else: no serial, no file, no row.
     *
     * @throws Exceptions\IssuanceBlocked
     */
    public function preflight(IssueRequest $request, User $actor): GateResult
    {
        $this->assertSectionAllowed($request, $actor);
        $type = DocumentType::query()->where('code', $request->documentType)->firstOrFail();
        $student = Student::withoutGlobalScopes()->findOrFail($request->studentId);
        $enrollment = $request->enrollmentId ? StudentEnrollment::withoutGlobalScopes()->findOrFail($request->enrollmentId) : null;

        return $this->gate->check($type, $student, $enrollment, $request->round, $actor, $request->term);
    }

    /** A section user issues only for students of their sections (the controller answers 404 first; a batch lists the student as refused). */
    private function assertSectionAllowed(IssueRequest $request, User $actor): void
    {
        if (! StudentSectionGate::canSeeStudent($actor, $request->studentId, null, $request->enrollmentId)) {
            throw new Exceptions\IssuanceBlocked('SCOPE_FORBIDDEN', StudentSectionGate::REFUSED);
        }
    }

    /**
     * @throws Exceptions\IssuanceBlocked a gate stopped it before any serial was consumed
     */
    public function issue(IssueRequest $request, User $actor, ?IssuedDocument $supersedes = null, ?string $reason = null): IssuedDocument
    {
        $key = (string) config('app.document_signature_key');
        if ($key === '') {
            throw new RuntimeException('DOCUMENT_SIGNATURE_KEY is not defined; official documents cannot be signed.');
        }

        $this->assertSectionAllowed($request, $actor);
        $type = DocumentType::query()->where('code', $request->documentType)->firstOrFail();
        $student = Student::withoutGlobalScopes()->findOrFail($request->studentId);
        $enrollment = $request->enrollmentId ? StudentEnrollment::withoutGlobalScopes()->findOrFail($request->enrollmentId) : null;

        $gate = $this->gate->check($type, $student, $enrollment, $request->round, $actor, $request->term);
        $enrollment = $gate->enrollment;
        $year = $enrollment?->academicYear ?? AcademicYear::current();
        $serialYear = $year ? (int) Carbon::parse($year->start_date)->year : (int) now()->year;

        $document = $this->assigner->allocate($type, $serialYear, array_filter([
            'branch_id' => $student->branch_id,
            'student_id' => $student->id,
            'enrollment_id' => $enrollment?->id,
            'academic_year_id' => $year?->id,
            'round' => $gate->round,
            'term' => $gate->term === 'S1' ? 'S1' : null,
            'issued_by' => $actor->id,
            'supersedes_id' => $supersedes?->id,
        ], fn ($v) => $v !== null));

        $path = null;
        try {
            $payload = $this->payloads->build($type, $gate->template, $student, $enrollment, now(), $gate->round, $gate->term);
            $payload['signatories'] = $gate->signatories;
            $payload['doc']['serial'] = $document->serial_label;
            $payload['doc']['qr_svg'] = $this->qr->svg(route('document.verify', ['uuid' => $document->document_uuid]));

            $rendered = $this->renderers->resolve()->render($type->template_view, $payload, (array) $gate->template->config);
            $path = $this->archive->write($serialYear, $type->code, $document->serial_label, $rendered->ext, $rendered->bytes);
            $fileSha = $rendered->sha256();
            $ruleVersionId = $this->ruleVersionId($type, $enrollment, $gate->round);

            $stored = $payload;
            unset($stored['doc']['qr_svg'], $stored['student']['photo']); // the QR is derivable from the uuid; the archive file carries both pictures
            $snapshotJson = json_encode($stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $snapshotSha = hash('sha256', $snapshotJson);
            $signature = hash_hmac('sha256', implode('|', [$document->document_uuid, $type->code, $document->serial_label, $fileSha, $snapshotSha]), $key);

            DB::transaction(function () use ($document, $type, $gate, $payload, $actor, $student, $snapshotJson, $snapshotSha, $rendered, $path, $fileSha, $signature, $supersedes, $reason, $ruleVersionId): void {
                IssuedDocumentSnapshot::create([
                    'issued_document_id' => $document->id,
                    'payload' => $snapshotJson,
                    'signatories' => $gate->signatories,
                    'template_id' => $gate->template->id,
                    'template_version' => $gate->template->version,
                    'template_config' => $gate->template->config,
                    'rule_set_version_id' => $ruleVersionId,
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

                if ($supersedes !== null) {
                    $this->markReissued($supersedes, $document, $actor, (string) $reason);
                }
            });
        } catch (Throwable $e) {
            $this->void($document, $e, $actor, $path);

            throw $e;
        }

        return $document->fresh();
    }

    /**
     * Reissue: a NEW document (new serial, current signatories and results through the normal gate) that supersedes the old one.
     * The old row flips to REISSUED in the same transaction that archives the new one; if anything fails the old stays VALID.
     */
    public function reissue(IssuedDocument $old, string $reason, User $actor): IssuedDocument
    {
        if ($old->status !== IssuedDocument::STATUS_VALID) {
            throw new DocumentActionRefused('DOCUMENT_STATE', 'لا يمكن إعادة إصدار وثيقة حالتها ليست سارية.');
        }
        $type = DocumentType::query()->findOrFail($old->document_type_id);

        return $this->issue(new IssueRequest($type->code, (int) $old->student_id, $old->enrollment_id ? (int) $old->enrollment_id : null, $old->round, [], $old->term === 'S1' ? 'S1' : 'YEAR'), $actor, $old, $reason);
    }

    private function markReissued(IssuedDocument $supersedes, IssuedDocument $new, User $actor, string $reason): void
    {
        $old = IssuedDocument::withoutGlobalScopes()->findOrFail($supersedes->id);
        if ($old->status !== IssuedDocument::STATUS_VALID) {
            throw new DocumentActionRefused('DOCUMENT_STATE', 'لا يمكن إعادة إصدار وثيقة حالتها ليست سارية.');
        }
        $old->forceFill(['status' => IssuedDocument::STATUS_REISSUED])->save();
        $auditId = $this->audit->record(new AuditRecord(
            eventType: 'DOCUMENT_REISSUED', entityType: 'issued_document', entityId: $old->id,
            old: ['status' => IssuedDocument::STATUS_VALID, 'serial_label' => $old->serial_label],
            new: ['status' => IssuedDocument::STATUS_REISSUED, 'new_serial_label' => $new->serial_label, 'new_document_id' => $new->id],
            reason: $reason, actorId: $actor->id, branchId: $old->branch_id ? (int) $old->branch_id : null,
            description: 'إعادة إصدار الوثيقة ' . $old->serial_label . ' برقم ' . $new->serial_label,
        ));
        IssuedDocumentEvent::create([
            'issued_document_id' => $old->id, 'event' => 'REISSUED', 'actor_id' => $actor->id, 'reason' => $reason,
            'meta' => ['new_document_id' => $new->id, 'new_serial_label' => $new->serial_label], 'audit_entry_id' => $auditId,
        ]);
    }

    /** Dual approval (FR-028): only a PENDING_CENTRAL document of a type that requires it becomes VALID. */
    public function approveCentral(IssuedDocument $document, User $actor): IssuedDocument
    {
        return DB::transaction(function () use ($document, $actor): IssuedDocument {
            $d = IssuedDocument::withoutGlobalScopes()->findOrFail($document->id);
            if ($d->status !== IssuedDocument::STATUS_PENDING_CENTRAL) {
                throw new DocumentActionRefused('DOCUMENT_STATE', 'الاعتماد المركزي لا يُطبَّق إلا على وثيقة بانتظار الاعتماد.');
            }
            if ((int) $d->issued_by === (int) $actor->id) {
                throw new DocumentActionRefused('SELF_APPROVAL', 'لا يمكنك اعتماد وثيقة أصدرتها بنفسك. يعتمدها مستخدم آخر.', 403);
            }
            $d->forceFill(['status' => IssuedDocument::STATUS_VALID, 'approved_central_by' => $actor->id, 'approved_central_at' => now()])->save();
            $auditId = $this->audit->record(new AuditRecord(
                eventType: 'DOCUMENT_CENTRAL_APPROVED', entityType: 'issued_document', entityId: $d->id,
                old: ['status' => IssuedDocument::STATUS_PENDING_CENTRAL], new: ['status' => IssuedDocument::STATUS_VALID, 'serial_label' => $d->serial_label],
                actorId: $actor->id, approverId: $actor->id, branchId: $d->branch_id ? (int) $d->branch_id : null,
                description: 'اعتماد مركزي للوثيقة ' . $d->serial_label,
            ));
            IssuedDocumentEvent::create(['issued_document_id' => $d->id, 'event' => 'CENTRAL_APPROVED', 'actor_id' => $actor->id, 'audit_entry_id' => $auditId]);

            return $d;
        });
    }

    /** Revoke: never deletes. VALID or PENDING_CENTRAL -> REVOKED with a mandatory reason; the file and snapshot stay. */
    public function revoke(IssuedDocument $document, string $reason, User $actor): IssuedDocument
    {
        return DB::transaction(function () use ($document, $reason, $actor): IssuedDocument {
            $d = IssuedDocument::withoutGlobalScopes()->findOrFail($document->id);
            if (! in_array($d->status, [IssuedDocument::STATUS_VALID, IssuedDocument::STATUS_PENDING_CENTRAL], true)) {
                throw new DocumentActionRefused('DOCUMENT_STATE', 'لا يمكن إلغاء وثيقة حالتها الحالية: ' . $d->status);
            }
            $old = $d->status;
            $d->forceFill(['status' => IssuedDocument::STATUS_REVOKED, 'revoked_by' => $actor->id, 'revoked_at' => now(), 'revoke_reason' => $reason])->save();
            $auditId = $this->audit->record(new AuditRecord(
                eventType: 'DOCUMENT_REVOKED', entityType: 'issued_document', entityId: $d->id,
                old: ['status' => $old], new: ['status' => IssuedDocument::STATUS_REVOKED, 'serial_label' => $d->serial_label],
                reason: $reason, actorId: $actor->id, branchId: $d->branch_id ? (int) $d->branch_id : null,
                description: 'إلغاء الوثيقة ' . $d->serial_label,
            ));
            IssuedDocumentEvent::create(['issued_document_id' => $d->id, 'event' => 'REVOKED', 'actor_id' => $actor->id, 'reason' => $reason, 'audit_entry_id' => $auditId]);

            return $d;
        });
    }

    /**
     * N-3: a branch role reprints documents of BRANCH types of its own branch (the branch scope already hides other branches: 404);
     * the documents unit head reprints CENTRAL types only; super_admin may do both. Anything else is 403.
     */
    public function assertMayReprint(IssuedDocument $document, User $actor): void
    {
        $type = DocumentType::query()->findOrFail($document->document_type_id);
        $allowed = $actor->isSuperAdmin()
            || ($type->scope === DocumentType::SCOPE_CENTRAL && $actor->hasPermission('documents.issue_central'))
            || ($type->scope === DocumentType::SCOPE_BRANCH && ! $actor->hasGlobalAccessScope() && (int) $actor->branch_id === (int) $document->branch_id);
        if (! $allowed) {
            throw new DocumentActionRefused('SCOPE_FORBIDDEN', 'لا تملك صلاحية إعادة طباعة هذا النوع من الوثائق.', 403);
        }
    }

    public const MIN_REPRINT_REASON = 5;

    /**
     * Reprint = the SAME archived bytes, never a new render. Integrity (file SHA-256, snapshot hash, HMAC) is checked first;
     * a mismatch is recorded (event + audit, committed) and refused. A successful print bumps print_count with event + audit
     * in one transaction.
     *
     * @return resource the archived file stream
     */
    public function reprint(IssuedDocument $document, User $actor, ?string $reason = null)
    {
        $this->assertMayReprint($document, $actor);
        if ($document->status !== IssuedDocument::STATUS_VALID) {
            throw new DocumentActionRefused('DOCUMENT_NOT_PRINTABLE', 'لا تُطبع إلا الوثيقة السارية.');
        }
        // K-10: the FIRST print of a document is the original issue (no reason); every later print is a reprint and needs a written reason.
        $reason = $reason !== null ? trim($reason) : null;
        if ((int) $document->print_count > 0 && mb_strlen((string) $reason) < self::MIN_REPRINT_REASON) {
            throw new DocumentActionRefused('REPRINT_REASON_REQUIRED', 'إعادة طباعة وثيقة سبق طباعتها تتطلب ذكر سبب لا يقل عن ' . self::MIN_REPRINT_REASON . ' أحرف.', 422);
        }
        if (! $this->verification->intact($document)) {
            DB::transaction(function () use ($document, $actor): void {
                $auditId = $this->audit->record(new AuditRecord(
                    eventType: 'DOCUMENT_INTEGRITY_FAILED', entityType: 'issued_document', entityId: $document->id,
                    new: ['serial_label' => $document->serial_label], actorId: $actor->id,
                    branchId: $document->branch_id ? (int) $document->branch_id : null, description: 'فشل فحص سلامة الوثيقة ' . $document->serial_label,
                ));
                IssuedDocumentEvent::create(['issued_document_id' => $document->id, 'event' => 'INTEGRITY_FAILED', 'actor_id' => $actor->id, 'audit_entry_id' => $auditId]);
            });
            throw new DocumentActionRefused('INTEGRITY_FAILED', 'فشل فحص سلامة ملف الوثيقة؛ لن تُعرض كوثيقة صحيحة.');
        }

        DB::transaction(function () use ($document, $actor, $reason): void {
            $d = IssuedDocument::withoutGlobalScopes()->findOrFail($document->id);
            $d->forceFill(['print_count' => (int) $d->print_count + 1])->save();
            $auditId = $this->audit->record(new AuditRecord(
                eventType: 'DOCUMENT_PRINTED', entityType: 'issued_document', entityId: $d->id,
                new: ['print_count' => $d->print_count, 'serial_label' => $d->serial_label], reason: $reason, actorId: $actor->id,
                branchId: $d->branch_id ? (int) $d->branch_id : null, description: 'إعادة طباعة الوثيقة ' . $d->serial_label,
            ));
            IssuedDocumentEvent::create(['issued_document_id' => $d->id, 'event' => 'PRINTED', 'actor_id' => $actor->id, 'reason' => $reason, 'audit_entry_id' => $auditId]);
        });

        $stream = $this->archive->stream($document);
        if (! is_resource($stream)) {
            throw new DocumentActionRefused('INTEGRITY_FAILED', 'تعذّر فتح ملف الوثيقة المؤرشف.');
        }

        return $stream;
    }

    /** What the public verification page shows as the result: the general result and the grade band, as printed on the form. */
    /**
     * FR-019: the rule pack that produced the printed figures. A result document carries the version stored with its result;
     * a term card is computed at issue time by the year's effective pack; a document that prints no marks has none.
     */
    private function ruleVersionId(DocumentType $type, ?StudentEnrollment $enrollment, ?string $round): ?int
    {
        if ($enrollment === null) {
            return null;
        }
        if (isset(TermReportCard::TERMS[$type->code])) {
            return $this->rules->effectiveVersion((int) $enrollment->academic_year_id)?->id;
        }

        return $type->requires_results_approval
            ? $this->results->forDocument((int) $enrollment->id, (string) $round)->ruleSetVersionId
            : null;
    }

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
