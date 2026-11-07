<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 004 / research R5: one default seat-number pattern per existing academic year and scope.
 * BRANCH uses the exam-center code of the branch (feature 003, branches.exam_center_code 201..320), the level and a
 * 3-digit sequence; CENTRAL (diploma) uses the level and a 5-digit sequence. Both stay editable until the first number
 * of that (year, scope) is issued. Only missing rows are inserted, so a second run changes nothing.
 */
return new class extends Migration
{
    private const DEFAULTS = [
        'BRANCH' => '{branch_code}{level}{seq:3}',
        'CENTRAL' => '{level}{seq:5}',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('seat_number_patterns') || ! Schema::hasTable('academic_years')) {
            return;
        }
        if (! Schema::hasColumn('branches', 'exam_center_code')) {
            throw new RuntimeException('الميزة 003 غير مطبّقة: العمود branches.exam_center_code غير موجود (بوابة النشر G4).');
        }

        $now = now();
        $existing = DB::table('seat_number_patterns')->get(['academic_year_id', 'scope'])
            ->mapWithKeys(fn ($r) => [$r->academic_year_id . '|' . $r->scope => true])->all();

        foreach (DB::table('academic_years')->orderBy('id')->pluck('id') as $yearId) {
            foreach (self::DEFAULTS as $scope => $pattern) {
                if (isset($existing[$yearId . '|' . $scope])) {
                    continue;
                }
                DB::table('seat_number_patterns')->insert([
                    'academic_year_id' => $yearId, 'scope' => $scope, 'pattern' => $pattern, 'sort_mode' => 'NAME_ALPHA',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Data migration: the rows belong to seat_number_patterns, which its own migration drops only while empty.
    }
};
