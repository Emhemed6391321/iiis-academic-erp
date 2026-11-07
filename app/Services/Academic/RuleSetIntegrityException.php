<?php

namespace App\Services\Academic;

use RuntimeException;

/** A stored snapshot does not match its content_hash (tampering or corruption). Nothing is computed from it. */
final class RuleSetIntegrityException extends RuntimeException
{
    public function __construct(public readonly int $versionId)
    {
        parent::__construct("لقطة قواعد الإصدار رقم {$versionId} لا تطابق بصمتها المخزنة؛ أوقف الاستعمال وراجع مدير النظام.");
    }
}
