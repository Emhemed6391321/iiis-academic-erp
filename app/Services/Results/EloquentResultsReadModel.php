<?php

namespace App\Services\Results;

use App\Contracts\Results\ResultsReadModel;
use App\Contracts\Results\ResultView;
use LogicException;

/**
 * Binding target of ResultsReadModel (T020). The real queries are written in the user-story phases (tasks T036 and T059):
 * until then every method refuses loudly instead of answering from nothing, so no consumer can mistake "not built yet" for
 * "not approved".
 */
class EloquentResultsReadModel implements ResultsReadModel
{
    public function centralApproved(int $enrollmentId, string $round): bool
    {
        throw new LogicException('ResultsReadModel::centralApproved is implemented in feature 005 US1/US3.');
    }

    public function forDocument(int $enrollmentId, string $round): ResultView
    {
        throw new LogicException('ResultsReadModel::forDocument is implemented in feature 005 US1/US3.');
    }

    public function slice(int $yearId, ?int $branchId, ?int $levelId, string $round): iterable
    {
        throw new LogicException('ResultsReadModel::slice is implemented in feature 005 US1/US3.');
    }

    public function subjectRows(int $enrollmentId, string $round): iterable
    {
        throw new LogicException('ResultsReadModel::subjectRows is implemented in feature 005 US1/US3.');
    }
}
