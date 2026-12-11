<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2.18.0: each periodic assessment of grade 3 holds two marks, coursework and exam (owner decision 2026-12-11). The exam is
 * entered in its own assessment period: P1_EXAM beside P1_COURSEWORK, P2_EXAM beside P2_COURSEWORK.
 *
 * For every academic year that already owns the coursework period, the exam period is added with the SAME dates, activation
 * and level scope, so the office sees one "first period" that is open or closed as it left it. Then the display order of all
 * keyed periods is renumbered. Additive and idempotent: an existing row is never replaced, and no mark or sheet is touched.
 */
return new class extends Migration
{
    /** Display order of the period keys after this release (the same list as OperationalWindow::PERIOD_KEYS). */
    private const ORDER = [
        'REGISTRATION', 'S1_COURSEWORK', 'P1_COURSEWORK', 'P1_EXAM', 'P2_COURSEWORK', 'P2_EXAM', 'S1_EXAM', 'S2_COURSEWORK',
        'S2_EXAM', 'DIPLOMA_FINAL', 'SECOND_ROUND', 'SECOND_ROUND_DIPLOMA',
    ];

    private const NEW_PERIODS = [
        'P1_EXAM' => ['P1_COURSEWORK', 'امتحان الفترة الأولى'],
        'P2_EXAM' => ['P2_COURSEWORK', 'امتحان الفترة الثانية'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('operational_windows') || ! Schema::hasColumn('operational_windows', 'period_key')) {
            return;
        }

        $now = now();
        foreach (self::NEW_PERIODS as $key => [$siblingKey, $title]) {
            foreach (DB::table('operational_windows')->where('period_key', $siblingKey)->orderBy('id')->get() as $sibling) {
                $exists = DB::table('operational_windows')->where('academic_year_id', $sibling->academic_year_id)->where('period_key', $key)->exists();
                if ($exists) {
                    continue;
                }
                DB::table('operational_windows')->insert([
                    'academic_year_id' => $sibling->academic_year_id,
                    'window_type' => $key,
                    'period_key' => $key,
                    'title' => $title,
                    'level_scope' => $sibling->level_scope,
                    'start_at' => $sibling->start_at,
                    'end_at' => $sibling->end_at,
                    'is_active' => $sibling->is_active,
                    'created_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        foreach (self::ORDER as $index => $key) {
            DB::table('operational_windows')->where('period_key', $key)->where(function ($q) use ($index): void {
                $q->whereNull('sort_order')->orWhere('sort_order', '!=', $index + 1);
            })->update(['sort_order' => $index + 1]);
        }
    }

    public function down(): void
    {
        // Periods may already own sheets; a rollback removes nothing.
    }
};
