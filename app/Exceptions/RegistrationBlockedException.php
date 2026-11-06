<?php

namespace App\Exceptions;

use RuntimeException;

/** Enrollment refused because a mandatory field/document is missing or unreadable (see StudentDocumentService::approvalBlockers). */
class RegistrationBlockedException extends RuntimeException
{
    /** @param array{missing_fields: string[], missing_documents: string[], unreadable_documents: string[]} $blockers */
    public function __construct(public readonly array $blockers, ?string $message = null)
    {
        parent::__construct($message ?? 'تعذر اعتماد ملف الطالب لعدم استكمال المتطلبات الإلزامية.');
    }
}
