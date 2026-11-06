<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lookup indexes needed by the branch-isolation scopes (feature 001, US6). Pure performance, additive.
 */
return new class extends Migration
{
    /** @var array<string, array<string, string>> table => [index name => column] */
    private array $indexes = [
        'student_documents' => ['idx_student_documents_student' => 'student_id'],
        'enrollment_status_requests' => ['idx_enrollment_status_requests_student' => 'student_id'],
        'study_type_change_requests' => ['idx_study_type_change_requests_student' => 'student_id'],
        'student_transfers' => [
            'idx_student_transfers_from_branch' => 'from_branch_id',
            'idx_student_transfers_to_branch' => 'to_branch_id',
        ],
        'administrative_requests' => ['idx_administrative_requests_branch' => 'branch_id'],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $tableName => $defs) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }
            foreach ($defs as $name => $column) {
                if (! Schema::hasColumn($tableName, $column) || Schema::hasIndex($tableName, $name)) {
                    continue;
                }
                Schema::table($tableName, function (Blueprint $table) use ($column, $name) {
                    $table->index($column, $name);
                });
            }
        }
    }

    public function down(): void
    {
        // Indexes are harmless; not dropped.
    }
};
