<?php

namespace App\Exceptions\Marks;

/** 422: a required cell is still empty, so the sheet cannot be approved. Carries the students who are missing. */
class IncompleteSheetException extends MarksException
{
    /** @param array<int, array{enrollment_id: int, name: ?string}> $missing */
    public function __construct(array $missing)
    {
        parent::__construct(
            'لا يمكن اعتماد الكشف: يوجد ' . count($missing) . ' طالب بلا درجة ولا حالة (غياب أو غش). أدخل الدرجة أو الحالة لكل طالب ثم أعد المحاولة.',
            'incomplete_sheet',
            422,
            ['missing' => $missing],
        );
    }
}
