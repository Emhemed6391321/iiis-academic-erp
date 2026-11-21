<?php

namespace App\Services\Documents;

/** What an issuer asks for: one document of a type for one student (and optionally one enrollment and round). */
final class IssueRequest
{
    public function __construct(
        public readonly string $documentType,
        public readonly int $studentId,
        public readonly ?int $enrollmentId = null,
        public readonly ?string $round = null,
        public readonly array $params = [],
        public readonly string $term = 'YEAR',
    ) {}
}
