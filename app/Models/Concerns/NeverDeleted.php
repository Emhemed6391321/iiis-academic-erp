<?php

namespace App\Models\Concerns;

use LogicException;

/** Constitution I: these rows are ended or cancelled, never deleted. */
trait NeverDeleted
{
    protected static function bootNeverDeleted(): void
    {
        static::deleting(fn () => throw new LogicException('سجلات المعلمين لا تُحذف؛ تُنهى أو تُلغى.'));
    }
}
