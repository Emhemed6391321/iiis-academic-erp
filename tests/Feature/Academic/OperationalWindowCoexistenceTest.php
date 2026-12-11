<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicReviewItem;
use App\Models\AcademicYear;
use App\Models\OperationalWindow;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AcademicTestCase;

/** T058 / research R7: the twelve period keys live beside the legacy window types; window_type is never modified. */
class OperationalWindowCoexistenceTest extends AcademicTestCase
{
    private function migration(): object
    {
        return require database_path('migrations/2026_11_20_000009_extend_operational_windows_with_periods.php');
    }

    private function year(string $code): int
    {
        return (int) DB::table('academic_years')->insertGetId([
            'code' => $code, 'name' => $code, 'start_date' => '2040-09-01', 'end_date' => '2041-06-30',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function legacyWindow(int $yearId, string $type): int
    {
        return (int) DB::table('operational_windows')->insertGetId([
            'academic_year_id' => $yearId, 'window_type' => $type, 'title' => $type,
            'start_at' => now()->subDay(), 'end_at' => now()->addDay(), 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_new_columns_and_unique_index_exist(): void
    {
        foreach (['period_key', 'level_scope', 'sort_order'] as $column) {
            $this->assertTrue(Schema::hasColumn('operational_windows', $column), $column);
        }
        $unique = collect(Schema::getIndexes('operational_windows'))->contains(fn ($i) => $i['unique'] && $i['columns'] === ['academic_year_id', 'period_key']);
        $this->assertTrue($unique, 'unique (academic_year_id, period_key)');
    }

    public function test_the_unique_index_rejects_a_duplicate_key_but_allows_many_keyless_rows(): void
    {
        $year = $this->year('2040-2041');
        $a = $this->legacyWindow($year, 'S1_EXAM');
        $b = $this->legacyWindow($year, 'APPEALS');
        $c = $this->legacyWindow($year, 'TRANSFERS');
        DB::table('operational_windows')->where('id', $a)->update(['period_key' => 'S1_EXAM']);

        $this->expectException(QueryException::class);
        DB::table('operational_windows')->where('id', $b)->update(['period_key' => 'S1_EXAM']);
        $this->assertNotNull($c);
    }

    public function test_legacy_window_types_resolve_to_the_canonical_period_keys(): void
    {
        $y1 = $this->year('2040-2041');
        $y2 = $this->year('2041-2042');
        $y3 = $this->year('2042-2043');
        $s1 = $this->legacyWindow($y1, 'S1_FINAL');
        $s2 = $this->legacyWindow($y2, 'S2_FINAL');
        $s2b = $this->legacyWindow($y3, 'S2_FINAL_EXAM');
        $second = $this->legacyWindow($y1, 'SECOND_ROUND');
        $appeals = $this->legacyWindow($y1, 'APPEALS');
        $registration = $this->legacyWindow($y1, 'REGISTRATION');

        $this->migration()->mapLegacyKeys();

        $key = fn (int $id) => DB::table('operational_windows')->where('id', $id)->value('period_key');
        $this->assertSame('S1_EXAM', $key($s1));
        $this->assertSame('S2_EXAM', $key($s2));
        $this->assertSame('S2_EXAM', $key($s2b));
        $this->assertSame('SECOND_ROUND', $key($second));
        $this->assertSame('REGISTRATION', $key($registration));
        $this->assertNull($key($appeals), 'APPEALS has no canonical period');
        $this->assertSame('ALL', DB::table('operational_windows')->where('id', $s1)->value('level_scope'), 'legacy windows keep applying to every level');
    }

    public function test_duplicate_mapping_leaves_the_second_row_keyless_and_raises_a_review_item(): void
    {
        $year = $this->year('2040-2041');
        $first = $this->legacyWindow($year, 'S2_FINAL');
        $second = $this->legacyWindow($year, 'S2_FINAL_EXAM');

        $this->migration()->mapLegacyKeys();
        $this->migration()->mapLegacyKeys();

        $this->assertSame('S2_EXAM', DB::table('operational_windows')->where('id', $first)->value('period_key'));
        $this->assertNull(DB::table('operational_windows')->where('id', $second)->value('period_key'));
        $items = AcademicReviewItem::where('kind', 'WINDOW_KEY_CONFLICT')->where('entity_id', $second)->get();
        $this->assertCount(1, $items, 'one item, not duplicated by the second run');
    }

    public function test_window_type_is_never_modified(): void
    {
        $year = $this->year('2040-2041');
        foreach (['S1_FINAL', 'S2_FINAL', 'S2_FINAL_EXAM', 'SECOND_ROUND', 'APPEALS', 'TRANSFERS', 'REGISTRATION'] as $type) {
            $this->legacyWindow($year, $type);
        }
        $before = DB::table('operational_windows')->orderBy('id')->pluck('window_type', 'id')->all();

        $this->migration()->mapLegacyKeys();
        OperationalWindow::provisionPeriodsForYear($year);

        $after = DB::table('operational_windows')->whereIn('id', array_keys($before))->orderBy('id')->pluck('window_type', 'id')->all();
        $this->assertSame($before, $after);
    }

    public function test_provisioning_adopts_legacy_rows_instead_of_duplicating_them(): void
    {
        $year = $this->year('2040-2041');
        $legacy = $this->legacyWindow($year, 'S1_FINAL');

        $created = OperationalWindow::provisionPeriodsForYear($year);

        $this->assertNotContains('S1_EXAM', $created);
        $this->assertSame(count(OperationalWindow::PERIOD_KEYS) - 1, count($created));
        $this->assertSame(1, OperationalWindow::where('academic_year_id', $year)->where('period_key', 'S1_EXAM')->count());
        $this->assertSame('S1_EXAM', OperationalWindow::find($legacy)->period_key);
        $this->assertSame([], OperationalWindow::provisionPeriodsForYear($year), 'second call creates nothing');
    }

    public function test_check_window_with_a_legacy_name_still_works_and_also_finds_the_keyed_row(): void
    {
        Route::get('/__probe/legacy', fn () => response()->json(['ok' => true]))->middleware(['web', 'auth', 'check.window:S1_FINAL']);
        $registrar = \App\Models\User::where('email', 'registrar.tip@iiis.sch.ly')->firstOrFail();
        $year = AcademicYear::where('is_current', true)->firstOrFail();
        OperationalWindow::where('academic_year_id', $year->id)->where('window_type', 'S1_FINAL')->delete();

        $this->actingAs($registrar)->getJson('/__probe/legacy')->assertStatus(403)->assertJsonPath('window_status', 'NOT_CONFIGURED');

        // a keyed row created by the new period provisioning (window_type is the canonical key) now answers the legacy name
        OperationalWindow::create([
            'academic_year_id' => $year->id, 'window_type' => 'S1_EXAM', 'period_key' => 'S1_EXAM', 'title' => 'S1_EXAM',
            'start_at' => now()->subDay(), 'end_at' => now()->addDay(), 'is_active' => true,
        ]);
        $this->actingAs($registrar)->getJson('/__probe/legacy')->assertOk();

        // an exact window_type match still wins (no behaviour change for existing callers)
        OperationalWindow::where('period_key', 'S1_EXAM')->update(['is_active' => false]);
        OperationalWindow::create([
            'academic_year_id' => $year->id, 'window_type' => 'S1_FINAL', 'title' => 'S1_FINAL',
            'start_at' => now()->subDay(), 'end_at' => now()->addDay(), 'is_active' => true,
        ]);
        $this->actingAs($registrar)->getJson('/__probe/legacy')->assertOk();
    }
}
