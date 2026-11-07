<?php

namespace App\Contracts\Academic;

use App\Models\AcademicYear;

/** Default binding: nothing vetoes closing until a later feature binds its own guard. */
final class NullYearCloseGuard implements YearCloseGuard
{
    public function assertCanClose(AcademicYear $year): void {}
}
