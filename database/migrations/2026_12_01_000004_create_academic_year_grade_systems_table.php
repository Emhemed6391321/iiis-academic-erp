<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 004 / FR-029: which grade system governs each academic year. A year that already holds at least one legacy
 * grade_batches row is LEGACY (read-only view of the old screens); every other year is MARKS (this feature).
 * The backfill only READS grade_batches and only inserts missing year rows, so a second run changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('academic_year_grade_systems')) {
            Schema::create('academic_year_grade_systems', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('academic_year_id')->unique()->constrained('academic_years')->restrictOnDelete();
                $table->string('system', 10);
                $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('decided_at')->nullable();
                $table->text('note')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('academic_years')) {
            return;
        }
        $legacyYears = Schema::hasTable('grade_batches')
            ? DB::table('grade_batches')->select('academic_year_id')->distinct()->pluck('academic_year_id')->flip()->all()
            : [];
        $existing = DB::table('academic_year_grade_systems')->pluck('academic_year_id')->flip()->all();
        $now = now();

        foreach (DB::table('academic_years')->orderBy('id')->pluck('id') as $yearId) {
            if (isset($existing[$yearId])) {
                continue;
            }
            $isLegacy = isset($legacyYears[$yearId]);
            DB::table('academic_year_grade_systems')->insert([
                'academic_year_id' => $yearId,
                'system' => $isLegacy ? 'LEGACY' : 'MARKS',
                'decided_at' => $now,
                'note' => $isLegacy ? 'سنة تحتوي دفعات درجات من النظام القديم (للقراءة فقط)' : 'سنة بنظام رصد الدرجات الجديد',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('academic_year_grade_systems') && DB::table('academic_year_grade_systems')->exists()) {
            throw new RuntimeException('لا يمكن التراجع: الجدول academic_year_grade_systems يحتوي بيانات. تُستعاد النسخة الاحتياطية بدلاً من ذلك.');
        }
        Schema::dropIfExists('academic_year_grade_systems');
    }
};
