<?php

namespace App\Services\Import;

/** What the stream reader found while writing the spool: row count and cell-level flags (never decided here). */
final class ReadResult
{
    /** @param  array<int, array{row: int, column: int, code: string, value: string}>  $flags */
    public function __construct(public int $rows = 0, public array $flags = [], public int $maxColumns = 0) {}
}
