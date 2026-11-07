<?php

namespace App\Exceptions\Marks;

/** 409: another user changed the cell (or the sheet) first. Carries the server state so the client can refresh. */
class VersionConflictException extends MarksException
{
    /** @param array<int, array<string, mixed>> $conflicts */
    public function __construct(array $conflicts, string $message = 'عُدّلت بعض الخانات من مستخدم آخر قبل حفظك، ولم يُحفظ شيء. حدّث الصفحة ثم أعد المحاولة.')
    {
        parent::__construct($message, 'version_conflict', 409, ['conflicts' => $conflicts]);
    }
}
