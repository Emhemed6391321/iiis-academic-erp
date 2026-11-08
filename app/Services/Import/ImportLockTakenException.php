<?php

namespace App\Services\Import;

use RuntimeException;

/** Another runner holds the import lock: the artisan command exits with code 3, the HTTP slice answers 409. */
class ImportLockTakenException extends RuntimeException
{
    public int $exitCode = 3;

    public int $httpStatus = 409;

    public function __construct(public readonly ?string $holder = null)
    {
        parent::__construct('يعمل استيراد آخر حالياً' . ($holder ? " ({$holder})" : '') . '؛ انتظر انتهاءه أو توقّف نبضه ثم أعد المحاولة.');
    }
}
