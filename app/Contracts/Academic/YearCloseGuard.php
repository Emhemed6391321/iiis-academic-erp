<?php

namespace App\Contracts\Academic;

use App\Models\AcademicYear;

/** Veto point for closing a year (INTEGRATION 2): later features bind a guard that refuses closing. */
interface YearCloseGuard
{
    /** @throws \App\Exceptions\Academic\AcademicYearException when the year must stay open */
    public function assertCanClose(AcademicYear $year): void;
}
