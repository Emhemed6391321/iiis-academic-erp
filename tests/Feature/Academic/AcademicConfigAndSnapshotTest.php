<?php

namespace Tests\Feature\Academic;

use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\DbSnapshot;

/** T003 (config holds only operational knobs) and T004 (DbSnapshot detects any changed row). */
class AcademicConfigAndSnapshotTest extends AcademicTestCase
{
    public function test_academic_config_has_operational_knobs_and_no_academic_values(): void
    {
        $this->assertSame(200, config('academic.backfill.chunk_size'));
        $this->assertTrue((bool) config('academic.enrollment_ledger_on_promotion'));
        $this->assertArrayNotHasKey('marks', config('academic'));
        $this->assertArrayNotHasKey('limits', config('academic'));
        $this->assertArrayNotHasKey('percentages', config('academic'));
    }

    public function test_db_snapshot_is_stable_and_flags_a_tampered_row(): void
    {
        $before = DbSnapshot::capture(['branches', 'roles', 'table_that_does_not_exist']);
        $this->assertSame(['branches', 'roles'], array_keys(array_filter($before, fn ($v) => $v !== null)));
        $this->assertNull($before['table_that_does_not_exist']);

        $this->assertSame([], DbSnapshot::changed($before, DbSnapshot::capture(['branches', 'roles', 'table_that_does_not_exist'])));

        DB::table('branches')->where('id', $this->branchA->id)->update(['name' => 'اسم معدل']);
        $this->assertSame(['branches'], DbSnapshot::changed($before, DbSnapshot::capture(['branches', 'roles', 'table_that_does_not_exist'])));
    }
}
