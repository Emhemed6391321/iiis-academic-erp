<?php

namespace App\Services\Reports;

use App\Models\User;

/** A report definition's executable part: filters in, the unified {columns, rows, totals, meta} out. Read-only, always. */
interface ReportQuery
{
    /**
     * @param  array<string, mixed>  $filters  validated and already scoped by ReportFilters / ReportScope
     */
    public function run(array $filters, User $user): ReportResult;
}
