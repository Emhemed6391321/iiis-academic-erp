<?php

namespace App\Exceptions\Marks;

/** 423: the sheet is approved (locked); only a cell opened by an approved unlock request can change. */
class SheetLockedException extends MarksException
{
    public function __construct(string $message = 'الكشف معتمد ومقفل ولا يقبل التعديل. لتعديل درجة بعينها قدّم طلب فك اعتماد إلى مدير مكتب الدراسة والامتحانات.')
    {
        parent::__construct($message, 'locked', 423);
    }
}
