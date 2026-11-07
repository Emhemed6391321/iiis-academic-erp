<?php

namespace App\Contracts\Marks;

use App\Models\StudentEnrollment;
use App\Support\Marks\MarkSheetKey;
use Illuminate\Support\Collection;

/** Who sits on a sheet. Default = the FIRST round roster; feature 005 binds the round-specific implementation. */
interface SheetRosterResolver
{
    /** @return Collection<int, StudentEnrollment> */
    public function enrollmentsFor(MarkSheetKey $key): Collection;
}
