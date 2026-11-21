<?php

namespace App\Exceptions\Marks;

/** 422: the sheet's roster no longer matches the current enrollment, so it cannot be approved. */
class RosterChangedException extends MarksException
{
    /**
     * @param  array<int, array{enrollment_id: int, name: ?string}>  $added
     * @param  array<int, array{enrollment_id: int, name: ?string}>  $left
     */
    public function __construct(array $added, array $left)
    {
        parent::__construct('تغيّرت قائمة الطلاب بعد فتح الكشف. حدّث القائمة ثم أعد الاعتماد.', 'roster_changed', 422, ['added' => $added, 'left' => $left]);
    }
}
