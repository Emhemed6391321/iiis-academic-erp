<?php

namespace App\Exceptions;

use App\Services\Safety\GuardResult;
use RuntimeException;

class DeletionBlockedException extends RuntimeException
{
    public function __construct(public readonly GuardResult $result, ?string $message = null)
    {
        parent::__construct($message ?? 'لا يمكن الحذف: توجد سجلات أكاديمية مرتبطة.');
    }
}
