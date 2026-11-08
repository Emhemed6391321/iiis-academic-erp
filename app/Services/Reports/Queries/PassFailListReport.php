<?php

namespace App\Services\Reports\Queries;

use App\Contracts\Results\ResultRow;
use App\Contracts\Results\ResultsReadModel;
use App\Exceptions\Reports\ReportException;
use App\Services\Results\ResultGate;

/** US5: the list of passed (`passed`) or failed (`failed`) students of one branch - only after the CENTRAL approval (capability PASS_FAIL_LISTS). */
class PassFailListReport extends GatedListReport
{
    public function __construct(ResultsReadModel $results, ResultGate $gate, private readonly string $variant = 'passed')
    {
        parent::__construct($results, $gate);
    }

    protected function code(): string
    {
        return 'lists.' . $this->variant;
    }

    protected function title(): string
    {
        return $this->variant === 'passed' ? 'قائمة الناجحين' : 'قائمة الراسبين';
    }

    protected function capability(): string
    {
        return ResultGate::PASS_FAIL_LISTS;
    }

    protected function keep(ResultRow $row): bool
    {
        return $row->stat_outcome === ($this->variant === 'passed' ? 'PASSED' : 'FAILED');
    }

    protected function denied(): ReportException
    {
        return ReportException::notCentrallyApproved();
    }
}
