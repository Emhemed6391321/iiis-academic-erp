<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 007 / INTEGRATION 2: the historical-import provenance columns on the six live tables that an import writes.
 * 007 is their only owner (003/004/005 never add them).
 *
 *   import_batch_id   nullable, indexed   which batch created the row
 *   import_row_id     nullable, UNIQUE    which staged row created it (many NULLs allowed, one live row per staged row)
 *   import_voided_at  nullable, indexed   set by a rollback instead of deleting (the row stays, hidden by NotVoided)
 *
 * No foreign keys (SQLite cannot add them to an existing table). Every column and index is hasColumn/hasIndex-guarded,
 * no existing value is written, and the migration stops loudly, naming the table, when 003/004/005 are not deployed.
 */
return new class extends Migration
{
    private const TABLES = ['students', 'student_enrollments', 'mark_sheets', 'marks', 'enrollment_results', 'subject_results'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("ترحيل أعمدة مصدر الاستيراد يحتاج الجدول {$table} (يلزم نشر الميزات 003 و004 و005 قبل 007).");
            }
        }

        foreach (self::TABLES as $table) {
            foreach (['import_batch_id' => 'bigint', 'import_row_id' => 'bigint', 'import_voided_at' => 'datetime'] as $column => $type) {
                if (! Schema::hasColumn($table, $column)) {
                    Schema::table($table, function (Blueprint $t) use ($column, $type): void {
                        $type === 'datetime' ? $t->dateTime($column)->nullable() : $t->unsignedBigInteger($column)->nullable();
                    });
                }
            }
            if (! Schema::hasIndex($table, ['import_batch_id'])) {
                Schema::table($table, fn (Blueprint $t) => $t->index('import_batch_id', "idx_{$table}_import_batch"));
            }
            if (! Schema::hasIndex($table, ['import_row_id'], 'unique')) {
                Schema::table($table, fn (Blueprint $t) => $t->unique('import_row_id', "uk_{$table}_import_row"));
            }
            if (! Schema::hasIndex($table, ['import_voided_at'])) {
                Schema::table($table, fn (Blueprint $t) => $t->index('import_voided_at', "idx_{$table}_import_voided"));
            }
        }

        // The matcher looks students up by name + birth date.
        if (Schema::hasColumn('students', 'birth_date') && ! Schema::hasIndex('students', ['birth_date'])) {
            Schema::table('students', fn (Blueprint $t) => $t->index('birth_date', 'idx_students_birth_date'));
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'import_batch_id')
                && DB::table($table)->where(fn ($q) => $q->whereNotNull('import_batch_id')->orWhereNotNull('import_row_id')->orWhereNotNull('import_voided_at'))->exists()) {
                throw new RuntimeException("لا يمكن التراجع عن أعمدة مصدر الاستيراد: الجدول {$table} يحوي سجلات مستوردة (يتم التراجع عن الدفعات بأمر الاستيراد).");
            }
        }

        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ([["idx_{$table}_import_batch", 'import_batch_id', false], ["uk_{$table}_import_row", 'import_row_id', true], ["idx_{$table}_import_voided", 'import_voided_at', false]] as [$index, $column, $unique]) {
                if (Schema::hasColumn($table, $column)) {
                    if (Schema::hasIndex($table, $index)) {
                        Schema::table($table, fn (Blueprint $t) => $unique ? $t->dropUnique($index) : $t->dropIndex($index));
                    }
                    Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        }
        // idx_students_birth_date stays: it is additive and harmless.
    }
};
