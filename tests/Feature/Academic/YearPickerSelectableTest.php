<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicYear;
use Tests\Support\AcademicTestCase;

/** T042 / R-7: historical years never reach the existing year dropdowns; operational years still do. */
class YearPickerSelectableTest extends AcademicTestCase
{
    public function test_selectable_scope_excludes_historical_years(): void
    {
        $codes = AcademicYear::selectable()->pluck('code')->all();

        $this->assertContains('2026-2027', $codes);
        $this->assertNotContains('2018-2019', $codes);
        $this->assertSame(0, AcademicYear::selectable()->where('is_historical', true)->count());
    }

    public function test_courses_page_year_picker_does_not_list_historical_years(): void
    {
        $this->actingAs($this->superAdmin());

        $years = collect($this->getJson('/api/v1/courses')->assertOk()->json('data.academic_years') ?? []);

        $this->assertNotContains('2018-2019', $years->pluck('code')->all());
        $this->assertContains('2026-2027', $years->pluck('code')->all());
    }
}
