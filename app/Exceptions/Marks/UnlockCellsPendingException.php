<?php

namespace App\Exceptions\Marks;

/** 422: an unlocked cell was neither saved nor confirmed unchanged, so the sheet cannot be re-approved yet (US5.4). */
class UnlockCellsPendingException extends MarksException
{
    /** @param array<int, array{mark_id: int, enrollment_id: int, student_name: ?string, request_number: string}> $cells */
    public function __construct(array $cells)
    {
        parent::__construct(
            'لا يمكن إعادة الاعتماد: ' . count($cells) . ' خانة مفتوحة بطلب فك اعتماد لم تُعدَّل ولم يُؤكَّد بقاؤها كما هي. عدّل الدرجة أو أكّد أنها صحيحة.',
            'unlock_cells_pending',
            422,
            ['cells' => $cells],
        );
    }
}
