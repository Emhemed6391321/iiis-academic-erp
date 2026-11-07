<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicReviewItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** T033 / research R6 / data-model 4.1 step 02: lifecycle backfill from the legacy flags (legacy columns never rewritten). */
class AcademicYearLifecycleMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_11_20_000002_extend_academic_years_with_lifecycle_and_labels.php');
    }

    /** @param array<string, mixed> $attrs */
    private function legacyYear(array $attrs): int
    {
        return DB::table('academic_years')->insertGetId(array_merge([
            'code' => 'X', 'name' => 'X', 'start_date' => '2020-09-01', 'end_date' => '2021-06-30',
            'is_current' => false, 'is_locked' => false, 'status' => 'DRAFT',
            'created_at' => now(), 'updated_at' => now(),
        ], $attrs));
    }

    public function test_legacy_columns_and_new_columns_exist(): void
    {
        foreach (['is_current', 'is_locked', 'status', 'lifecycle', 'label_gregorian', 'label_hijri', 'label_hijri_is_proposed', 'is_historical'] as $col) {
            $this->assertTrue(Schema::hasColumn('academic_years', $col), "column {$col}");
        }
    }

    public function test_conversion_table_and_anomalies(): void
    {
        DB::table('subject_year_names')->delete();
        DB::table('seat_number_patterns')->delete(); // feature 004 default rows reference the years (restrict)
        DB::table('academic_year_grade_systems')->delete();
        DB::table('academic_years')->delete();
        $active = $this->legacyYear(['code' => '2026-2027', 'name' => '1448هـ الموافق 2026/2027م', 'is_current' => true, 'status' => 'ACTIVE', 'activated_at' => '2026-09-01 08:00:00']);
        $locked = $this->legacyYear(['code' => '2025-2026', 'name' => 'قديم', 'is_locked' => true, 'status' => 'LOCKED']);
        $ambiguous = $this->legacyYear(['code' => '2024-2025', 'name' => 'مكرر', 'status' => 'ACTIVE']);
        $junk = $this->legacyYear(['code' => '27', 'name' => '2027-2026', 'status' => 'DRAFT']);

        $this->migration()->backfill();

        $rows = DB::table('academic_years')->get()->keyBy('id');
        $this->assertSame('ACTIVE', $rows[$active]->lifecycle);
        $this->assertSame('2026-2027', $rows[$active]->label_gregorian);
        $this->assertSame('1448-1449', $rows[$active]->label_hijri);
        $this->assertTrue((bool) $rows[$active]->label_hijri_is_proposed);

        $this->assertSame('CLOSED', $rows[$locked]->lifecycle);
        $this->assertSame('2025-2026', $rows[$locked]->label_gregorian);

        $this->assertSame('DRAFT', $rows[$ambiguous]->lifecycle, 'status ACTIVE without is_current is not guessed as active');
        $this->assertNotNull(AcademicReviewItem::where('kind', 'AMBIGUOUS_YEAR_STATE')->where('entity_id', $ambiguous)->first());

        $this->assertSame('DRAFT', $rows[$junk]->lifecycle);
        $this->assertNull($rows[$junk]->label_gregorian, 'junk year: label is never guessed');
        $this->assertSame('27', $rows[$junk]->code, 'junk year code untouched');
        $this->assertSame('2027-2026', $rows[$junk]->name, 'junk year name untouched');
        $this->assertNotNull(AcademicReviewItem::where('kind', 'YEAR_LABEL_INVALID')->where('entity_id', $junk)->first());
    }

    public function test_legacy_flags_are_never_rewritten_by_the_backfill(): void
    {
        DB::table('subject_year_names')->delete();
        DB::table('seat_number_patterns')->delete(); // feature 004 default rows reference the years (restrict)
        DB::table('academic_year_grade_systems')->delete();
        DB::table('academic_years')->delete();
        $this->legacyYear(['code' => '2026-2027', 'is_current' => true, 'status' => 'ACTIVE']);
        $this->legacyYear(['code' => '2024-2025', 'is_locked' => true, 'status' => 'LOCKED']);
        $cols = ['id', 'is_current', 'is_locked', 'status', 'code', 'name'];
        $before = DB::table('academic_years')->orderBy('id')->get($cols)->map(fn ($r) => (array) $r)->all();

        $this->migration()->backfill();

        $after = DB::table('academic_years')->orderBy('id')->get($cols)->map(fn ($r) => (array) $r)->all();
        $this->assertSame($before, $after);
    }

    public function test_two_current_years_keep_only_the_latest_activation_active(): void
    {
        DB::table('subject_year_names')->delete();
        DB::table('seat_number_patterns')->delete(); // feature 004 default rows reference the years (restrict)
        DB::table('academic_year_grade_systems')->delete();
        DB::table('academic_years')->delete();
        $older = $this->legacyYear(['code' => '2022-2023', 'is_current' => true, 'activated_at' => '2022-09-01 08:00:00']);
        $newer = $this->legacyYear(['code' => '2023-2024', 'is_current' => true, 'activated_at' => '2023-09-01 08:00:00']);

        $this->migration()->backfill();

        $this->assertSame('CLOSED', DB::table('academic_years')->where('id', $older)->value('lifecycle'));
        $this->assertSame('ACTIVE', DB::table('academic_years')->where('id', $newer)->value('lifecycle'));
        $this->assertNotNull(AcademicReviewItem::where('kind', 'AMBIGUOUS_YEAR_STATE')->where('entity_id', $older)->first());
    }

    public function test_backfill_is_idempotent(): void
    {
        DB::table('subject_year_names')->delete();
        DB::table('seat_number_patterns')->delete(); // feature 004 default rows reference the years (restrict)
        DB::table('academic_year_grade_systems')->delete();
        DB::table('academic_years')->delete();
        $this->legacyYear(['code' => '27', 'name' => '2027-2026', 'status' => 'DRAFT']);
        $this->migration()->backfill();
        $items = AcademicReviewItem::count();
        $snapshot = DB::table('academic_years')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->migration()->backfill();

        $this->assertSame($items, AcademicReviewItem::count(), 'no duplicate review items');
        $this->assertSame($snapshot, DB::table('academic_years')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
    }
}
