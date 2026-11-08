<?php

namespace App\Services\Documents;

use App\Models\DocumentType;
use App\Models\IssuedDocument;
use App\Services\Safety\SerialNumberAllocator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Serial numbers per (document type, serial year) over the 001 SerialNumberAllocator::issueInt (max + 1, unique index, bounded retry).
 * No row lock. The row is created ISSUING: a failed render later turns it VOID and the number stays consumed and visible.
 */
final class DocumentSerialAssigner
{
    public function __construct(private readonly SerialNumberAllocator $allocator) {}

    /**
     * @param  array<string, mixed>  $rowAttributes  branch_id, student_id, academic_year_id, issued_by and optionally enrollment_id, round, supersedes_id
     */
    public function allocate(DocumentType $type, int $serialYear, array $rowAttributes): IssuedDocument
    {
        return $this->allocator->issueInt(
            fn () => DB::table('issued_documents')->where('document_type_id', $type->id)->where('serial_year', $serialYear),
            'serial_no',
            fn (int $next) => IssuedDocument::create(array_merge($rowAttributes, [
                'document_uuid' => (string) Str::uuid(),
                'document_type_id' => $type->id,
                'serial_year' => $serialYear,
                'serial_no' => $next,
                'serial_label' => self::label($type->serial_prefix, $serialYear, $next),
                'status' => IssuedDocument::STATUS_ISSUING,
                'issued_at' => now(),
            ])),
        );
    }

    public static function label(string $prefix, int $year, int $number): string
    {
        return sprintf('%s-%d-%05d', $prefix, $year, $number);
    }
}
