<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 005 US4: the vault returns a path (it has no table of ids), so the appeal keeps where its detailed branch report
 * lives (path, original name, mime, hash), the grounds the student gave when filing, and each appealed subject keeps the cell (mark) the reviewer wants corrected, which is
 * what the central decision turns into a 004 unlock request. Additive and guarded; the existing report_file_id stays unused.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('appeals')) {
            Schema::table('appeals', function (Blueprint $table): void {
                if (! Schema::hasColumn('appeals', 'filing_reason')) {
                    $table->text('filing_reason')->nullable();
                }
                if (! Schema::hasColumn('appeals', 'report_file_path')) {
                    $table->string('report_file_path', 255)->nullable();
                }
                if (! Schema::hasColumn('appeals', 'report_file_name')) {
                    $table->string('report_file_name', 255)->nullable();
                }
                if (! Schema::hasColumn('appeals', 'report_file_mime')) {
                    $table->string('report_file_mime', 80)->nullable();
                }
                if (! Schema::hasColumn('appeals', 'report_file_hash')) {
                    $table->string('report_file_hash', 64)->nullable();
                }
            });
        }

        if (Schema::hasTable('appeal_subjects') && ! Schema::hasColumn('appeal_subjects', 'mark_id')) {
            Schema::table('appeal_subjects', function (Blueprint $table): void {
                $table->unsignedBigInteger('mark_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        // Additive columns are kept: dropping them would lose report locations of an audited process.
    }
};
