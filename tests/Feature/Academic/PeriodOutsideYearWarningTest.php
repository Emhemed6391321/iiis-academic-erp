<?php

namespace Tests\Feature\Academic;

use App\Services\Academic\AcademicYearLifecycleService;
use Tests\Support\AcademicTestCase;

/** Spec 003 edge case: a period starting outside the academic year is saved with a warning, not refused. */
class PeriodOutsideYearWarningTest extends AcademicTestCase
{
    public function test_start_outside_the_year_warns_and_still_saves(): void
    {
        $this->actingAs($this->superAdmin());
        $year = app(AcademicYearLifecycleService::class)->create([
            'code' => '2031-2032', 'name' => 'عام 2031-2032', 'start_date' => '2031-09-01', 'end_date' => '2032-06-30',
        ]);
        $url = "/api/v1/academic/years/{$year->id}/periods/S1_EXAM";

        // both bounds are inside the year
        foreach (['2031-09-01 00:00:00', '2032-06-30 23:00:00'] as $start) {
            $this->putJson($url, ['start_at' => $start, 'end_at' => '2032-07-20 08:00:00'])->assertOk()->assertJsonPath('data.warnings', []);
        }

        foreach (['2031-08-31 08:00:00', '2032-07-01 08:00:00'] as $start) {
            $data = $this->putJson($url, ['start_at' => $start, 'end_at' => '2032-07-20 08:00:00'])
                ->assertOk()->assertJsonPath('data.warnings.0.message', 'تحذير: بداية الفترة خارج حدود العام الدراسي.')->json('data');
            $this->assertStringStartsWith(substr($start, 0, 10), $data['start_at']);
        }

        // end before start is still refused
        $this->putJson($url, ['start_at' => '2031-08-20 08:00:00', 'end_at' => '2031-08-10 08:00:00'])->assertStatus(422);
    }
}
