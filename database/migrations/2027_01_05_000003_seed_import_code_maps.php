<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 007 / FR-002: the code tables that translate the numbers of the old files into this system's records.
 * Idempotent insert-only seed (a row that exists is never rewritten, so a later manual correction survives a re-run):
 *
 *   branch          201..320  matched by branches.exam_center_code (003); a code with no branch is kept INACTIVE with a note (C-16)
 *   subject         official_code of every catalogued subject (003), including LEGACY ones
 *   enrollment_type 1 REGULAR, 2 INTISAB
 *   gender          1 MALE, 2 FEMALE   (confirmed by the client, H-1)
 *   section         1 -> the department whose section_code is 1, inactive when none
 *   year            one row per academic year; hijri / gregorian labels are PROPOSALS flagged for correction
 *                   (the 2018-2019 gap and the 1438-1440 shift of the minutes)
 *
 * Every row written here carries a note starting with "seed:" so that down() removes exactly what up() added.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('import_code_maps')) {
            throw new RuntimeException('جدول import_code_maps غير موجود: شغّل ترحيل إنشاء جداول الاستيراد أولاً.');
        }

        $now = now();

        if (Schema::hasTable('branches') && Schema::hasColumn('branches', 'exam_center_code')) {
            $byCode = DB::table('branches')->whereNotNull('exam_center_code')->pluck('id', 'exam_center_code')->all();
            for ($code = 201; $code <= 320; $code++) {
                $branchId = $byCode[$code] ?? null;
                $this->put('branch', (string) $code, null, [
                    'target_type' => 'branch', 'target_id' => $branchId, 'is_active' => $branchId !== null,
                    'note' => $branchId !== null ? 'seed: رمز مركز الامتحان من الميزة 003' : 'seed: لا فرع مطابق لهذا الرمز بعد (C-16)',
                ], $now);
            }
        }

        if (Schema::hasTable('subjects') && Schema::hasColumn('subjects', 'official_code')) {
            foreach (DB::table('subjects')->whereNotNull('official_code')->get(['id', 'official_code']) as $subject) {
                $this->put('subject', (string) $subject->official_code, null, [
                    'target_type' => 'subject', 'target_id' => $subject->id, 'is_active' => true, 'note' => 'seed: الرمز الرسمي للمقرر من الكتالوج',
                ], $now);
            }
        }

        foreach ([['1', 'REGULAR'], ['2', 'INTISAB']] as [$external, $internal]) {
            $this->put('enrollment_type', $external, null, ['target_type' => 'enrollment_type', 'internal_code' => $internal, 'is_active' => true, 'note' => 'seed: صفة القيد'], $now);
        }
        foreach ([['1', 'MALE'], ['2', 'FEMALE']] as [$external, $internal]) {
            $this->put('gender', $external, null, ['target_type' => 'gender', 'internal_code' => $internal, 'is_active' => true, 'note' => 'seed: ترميز الجنس في الملفات القديمة (1 ذكر، 2 أنثى) - مؤكد من العميل'], $now);
        }

        $department = Schema::hasTable('departments') && Schema::hasColumn('departments', 'section_code')
            ? DB::table('departments')->where('section_code', 1)->first(['id'])
            : null;
        $this->put('section', '1', null, [
            'target_type' => 'department', 'target_id' => $department?->id, 'is_active' => $department !== null,
            'note' => $department ? 'seed: القسم صاحب رمز الشعبة 1' : 'seed: لا قسم برمز الشعبة 1 بعد',
        ], $now);

        if (Schema::hasTable('academic_years')) {
            $hasHijri = Schema::hasColumn('academic_years', 'label_hijri');
            foreach (DB::table('academic_years')->get() as $year) {
                $start = $this->firstYear((string) ($year->code ?? ''));
                if ($start === null) {
                    continue;
                }
                $hijri = $hasHijri ? $this->firstYear((string) ($year->label_hijri ?? '')) : null;
                $this->put('year', (string) $start, (int) $year->id, [
                    'target_type' => 'academic_year', 'target_id' => $year->id, 'gregorian_year' => $start, 'hijri_year' => $hijri,
                    'is_active' => true, 'note' => 'seed: قيم مقترحة للمطابقة تحتاج مراجعة ضد محضر العميل (فجوة 2018-2019 وإزاحة 1438-1440)',
                ], $now);
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('import_code_maps')) {
            return;
        }
        if (Schema::hasTable('import_rows') && DB::table('import_rows')->exists()) {
            throw new RuntimeException('لا يمكن التراجع عن بذر جداول الرموز بعد وجود صفوف استيراد.');
        }
        DB::table('import_code_maps')->where('note', 'like', 'seed:%')->delete();
    }

    /** Inserts one row unless the (type, code, year) combination already exists. NULL years never collide in SQL, hence the explicit check. */
    private function put(string $type, string $external, ?int $yearId, array $values, $now): void
    {
        $existing = DB::table('import_code_maps')->where('map_type', $type)->where('external_code', $external)
            ->when($yearId === null, fn ($q) => $q->whereNull('academic_year_id'), fn ($q) => $q->where('academic_year_id', $yearId))->first();
        if ($existing !== null) {
            // A still-unmatched seed row becomes active once its target appears; anything a person touched is left alone.
            if ($existing->target_id === null && str_starts_with((string) $existing->note, 'seed:') && ($values['target_id'] ?? null) !== null) {
                DB::table('import_code_maps')->where('id', $existing->id)->update([
                    'target_type' => $values['target_type'] ?? $existing->target_type, 'target_id' => $values['target_id'],
                    'is_active' => $values['is_active'] ?? true, 'note' => $values['note'] ?? $existing->note, 'updated_at' => $now,
                ]);
            }

            return;
        }
        DB::table('import_code_maps')->insert($values + [
            'map_type' => $type, 'external_code' => $external, 'academic_year_id' => $yearId,
            'target_type' => null, 'target_id' => null, 'internal_code' => null, 'historical_name' => null,
            'hijri_year' => null, 'gregorian_year' => null, 'is_active' => true, 'note' => null,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function firstYear(string $text): ?int
    {
        return preg_match('/(\d{4})/', $text, $m) === 1 ? (int) $m[1] : null;
    }
};
