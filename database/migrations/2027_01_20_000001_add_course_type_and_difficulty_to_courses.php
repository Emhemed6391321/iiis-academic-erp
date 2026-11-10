<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('courses')) {
            return;
        }

        if (! Schema::hasColumn('courses', 'course_type')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->string('course_type', 30)->nullable()->default('SPECIALIZED');
            });
        }

        if (! Schema::hasColumn('courses', 'difficulty_level')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->unsignedTinyInteger('difficulty_level')->nullable()->default(5);
            });
        }
    }

    public function down(): void
    {
        // Additive only: columns are never dropped by a rollback.
    }
};
