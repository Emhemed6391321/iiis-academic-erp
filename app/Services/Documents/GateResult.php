<?php

namespace App\Services\Documents;

use App\Models\DocumentTemplate;
use App\Models\DocumentType;
use App\Models\Student;
use App\Models\StudentEnrollment;

/** What the gate resolved while checking: the template to use and the signatories that will be printed. */
final class GateResult
{
    /**
     * @param  array<int, array{slot_key:string,title:string,name:string,show_name:bool,show_title:bool}>  $signatories  in template order
     */
    public function __construct(
        public readonly DocumentType $type,
        public readonly Student $student,
        public readonly ?StudentEnrollment $enrollment,
        public readonly DocumentTemplate $template,
        public readonly array $signatories,
        public readonly ?string $round,
        public readonly string $term = 'YEAR',
    ) {}
}
