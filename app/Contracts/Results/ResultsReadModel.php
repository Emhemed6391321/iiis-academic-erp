<?php

namespace App\Contracts\Results;

/**
 * Feature 005 owns this read model (INTEGRATION 2). Documents (006) and reports (008) read results ONLY through it; neither
 * re-implements "is it approved". Bound to EloquentResultsReadModel in AppServiceProvider.
 */
interface ResultsReadModel
{
    /** True when the enrollment's release for the round is CENTRAL_APPROVED or ANNOUNCED. */
    public function centralApproved(int $enrollmentId, string $round): bool;

    /** The approved result with its subject lines; refuses (exception) when it is not centrally approved. */
    public function forDocument(int $enrollmentId, string $round): ResultView;

    /**
     * @return iterable<ResultRow>
     */
    public function slice(int $yearId, ?int $branchId, ?int $levelId, string $round): iterable;

    /**
     * @return iterable<array<string, mixed>> subject lines of one enrollment and round
     */
    public function subjectRows(int $enrollmentId, string $round): iterable;

    /**
     * @return array<string, mixed> the stored totals of one enrollment and round (total_mark, total_max), empty when there is none
     */
    public function totalsOf(int $enrollmentId, string $round): array;
}
