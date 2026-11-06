<?php

namespace App\Services\Audit;

use InvalidArgumentException;

/**
 * One audit ledger entry request (INTEGRATION.md section 2.1 - authoritative shape).
 */
final class AuditRecord
{
    public function __construct(
        public string $eventType,                 // must exist in config/audit.php
        public ?string $entityType = null,        // e.g. 'mark', 'rule_set_version'
        public string|int|null $entityId = null,
        public ?array $old = null,
        public ?array $new = null,
        public ?string $reason = null,
        public ?string $requestNo = null,         // AD-/UR-/REQ- number
        public ?int $approverId = null,
        public ?int $actorId = null,              // null => Auth::id(); unauthenticated => AuditWriteFailedException
        public ?int $branchId = null,
        public ?string $description = null,
        public array $payload = [],
    ) {}

    /**
     * Validate against config/audit.php. Throws InvalidArgumentException (programming/validation error).
     */
    public function validate(): void
    {
        if (! in_array($this->eventType, (array) config('audit.events', []), true)) {
            throw new InvalidArgumentException("نوع الحدث غير معرّف في سجل التدقيق: {$this->eventType}");
        }

        if (in_array($this->eventType, (array) config('audit.reason_required_events', []), true)) {
            $min = (int) config('audit.min_reason_length', 5);
            if (mb_strlen(trim((string) $this->reason)) < $min) {
                throw new InvalidArgumentException("يجب إدخال سبب لا يقل عن {$min} أحرف لهذا الحدث ({$this->eventType}).");
            }
        }

        if (in_array($this->eventType, (array) config('audit.approver_required_events', []), true) && empty($this->approverId)) {
            throw new InvalidArgumentException("يجب تحديد المعتمِد لهذا الحدث ({$this->eventType}).");
        }

        if (in_array($this->eventType, (array) config('audit.request_no_required_events', []), true) && trim((string) $this->requestNo) === '') {
            throw new InvalidArgumentException("يجب تحديد رقم الطلب لهذا الحدث ({$this->eventType}).");
        }
    }
}
