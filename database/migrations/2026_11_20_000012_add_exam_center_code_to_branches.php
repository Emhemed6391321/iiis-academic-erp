<?php

use App\Services\Academic\BranchExamCodeService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 003 / data-model 1.4 / research R9: branches.exam_center_code (nullable, unique; 201..320 enforced in PHP).
 * Additive and guarded. branches.code is never touched. The seed writes only the new column, only on a 1:1 normalized
 * name match, never over a non-empty value; every branch left without a code becomes a BRANCH_CODE_UNMATCHED review item.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('branches')) {
            return;
        }

        if (! Schema::hasColumn('branches', 'exam_center_code')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->unsignedSmallInteger('exam_center_code')->nullable();
                $table->unique('exam_center_code', 'uq_branches_exam_center_code');
            });
        }

        if (Schema::hasTable('academic_review_items') && Schema::hasTable('system_audit_trails')) {
            app(BranchExamCodeService::class)->seed();
        }
    }

    public function down(): void
    {
        // Additive column: kept on rollback.
    }
};
