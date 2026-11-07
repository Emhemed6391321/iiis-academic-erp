<?php

namespace App\Exceptions\Marks;

/** 422: the requested move is not allowed from the sheet's current state (e.g. approving a sheet that is already approved). */
class IllegalSheetTransition extends MarksException
{
    public function __construct(string $message = 'هذا الإجراء غير متاح في الحالة الحالية للكشف.')
    {
        parent::__construct($message, 'illegal_transition', 422);
    }
}
