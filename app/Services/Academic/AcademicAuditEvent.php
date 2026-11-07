<?php

namespace App\Services\Academic;

use App\Services\Audit\AuditRecord;

/**
 * One academic change to be recorded (feature 003). Maps 1:1 onto the 001 AuditRecord; the reason and
 * approver rules are enforced there (config/audit.php), so this class carries no duplicate policy.
 */
final readonly class AcademicAuditEvent
{
    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $eventType,
        public ?string $entityType = null,
        public string|int|null $entityId = null,
        public ?array $old = null,
        public ?array $new = null,
        public ?string $reason = null,
        public ?string $requestNo = null,
        public ?int $approverId = null,
        public ?int $actorId = null,
        public ?int $branchId = null,
        public ?string $description = null,
        public array $payload = [],
    ) {}

    public function toRecord(): AuditRecord
    {
        return new AuditRecord(
            eventType: $this->eventType,
            entityType: $this->entityType,
            entityId: $this->entityId,
            old: $this->old,
            new: $this->new,
            reason: $this->reason,
            requestNo: $this->requestNo,
            approverId: $this->approverId,
            actorId: $this->actorId,
            branchId: $this->branchId,
            description: $this->description,
            payload: $this->payload,
        );
    }
}
