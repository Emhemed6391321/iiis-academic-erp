<?php

use App\Services\Academic\CourseSubjectLinker;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 003 / data-model 1.3 / research R8: courses.subject_id (nullable, indexed, NO foreign key).
 * Only this column is added; the link pass writes only subject_id and never guesses (unmatched -> review item).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('courses') || Schema::hasColumn('courses', 'subject_id')) {
            return;
        }

        Schema::table('courses', function (Blueprint $table): void {
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->index('subject_id', 'idx_courses_subject_id');
        });

        app(CourseSubjectLinker::class)->linkAll();
    }

    public function down(): void
    {
        // Additive link column: kept on rollback.
    }
};
