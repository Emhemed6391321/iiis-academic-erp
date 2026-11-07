<?php

namespace App\Models\Builders;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

/** Enrollments are voided, never deleted: a query-level delete is refused just like the model-level one. */
class StudentEnrollmentBuilder extends Builder
{
    public function delete()
    {
        throw new LogicException('سجلات القيد السنوي لا تُحذف؛ تُلغى فقط (إلغاء مع سبب).');
    }

    public function forceDelete()
    {
        return $this->delete();
    }
}
