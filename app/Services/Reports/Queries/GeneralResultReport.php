<?php

namespace App\Services\Reports\Queries;

use App\Contracts\Results\ResultRow;
use App\Exceptions\Reports\ReportException;
use App\Services\Results\ResultGate;

/** US5: the general result sheet (every student of the branch, any outcome) - allowed once the BRANCH has finalised (capability GENERAL_SHEET). */
class GeneralResultReport extends GatedListReport
{
    protected function code(): string
    {
        return 'lists.general-result';
    }

    protected function title(): string
    {
        return 'الكشف العام للنتيجة';
    }

    protected function capability(): string
    {
        return ResultGate::GENERAL_SHEET;
    }

    protected function keep(ResultRow $row): bool
    {
        return true;
    }

    protected function denied(): ReportException
    {
        return ReportException::notFinalized();
    }
}
