<?php

namespace App\Contracts\Academic;

/**
 * The source of stored marks for the impact preview (FR-078). Feature 003 only defines this contract; feature 005
 * binds the real implementation. While nothing is bound the impact-preview endpoint answers 501 NOT_AVAILABLE_YET.
 * Implementations must be read-only.
 */
interface MarkSetProvider
{
    /**
     * @param  int|null  $level  restrict to one level order
     * @return iterable<MarkSet>
     */
    public function markSetsForYear(int $academicYearId, ?int $level = null): iterable;
}
