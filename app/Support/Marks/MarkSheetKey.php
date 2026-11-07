<?php

namespace App\Support\Marks;

/** The natural key of a mark sheet (data-model uk_sheet). */
final readonly class MarkSheetKey
{
    public function __construct(
        public int $branchId,
        public int $academicYearId,
        public int $studyLevelId,
        public int $subjectId,
        public string $periodKey,
        public string $round = 'FIRST',
    ) {}
}
