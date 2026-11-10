<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicYear;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;

/** Client decision 2026-11-10: the academic years are managed, edits included, from the studies-and-exams screen. */
class AcademicYearDetailsEditTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;

    private function body(AcademicYear $year, array $more = []): array
    {
        return $more + [
            'code' => $year->code, 'name' => 'اسم معدّل', 'start_date' => '2026-09-01', 'end_date' => '2027-06-30',
            'notes' => 'ملاحظة', 'reason' => 'تصحيح بيانات العام',
        ];
    }

    public function test_the_year_is_updated_and_audited_with_the_reason(): void
    {
        $year = $this->currentYear();

        $this->actingAs($this->superAdmin(), 'web')->patchJson("/api/v1/academic/years/{$year->id}", $this->body($year))
            ->assertOk()->assertJsonPath('data.name', 'اسم معدّل')->assertJsonPath('data.notes', 'ملاحظة');

        $row = DB::table('system_audit_trails')->where('event_type', 'ACADEMIC_YEAR_UPDATED')->orderByDesc('id')->first();
        $this->assertNotNull($row);
        $this->assertStringContainsString('تصحيح بيانات العام', (string) json_encode($row, JSON_UNESCAPED_UNICODE));
    }

    public function test_the_reason_is_mandatory(): void
    {
        $year = $this->currentYear();

        $this->actingAs($this->superAdmin(), 'web')->patchJson("/api/v1/academic/years/{$year->id}", $this->body($year, ['reason' => '']))->assertStatus(422);
        $this->assertNotSame('اسم معدّل', $year->fresh()->name);
    }

    public function test_a_closed_year_is_not_edited(): void
    {
        $year = $this->currentYear();
        DB::table('academic_years')->where('id', $year->id)->update(['is_locked' => true]);

        $this->actingAs($this->superAdmin(), 'web')->patchJson("/api/v1/academic/years/{$year->id}", $this->body($year))
            ->assertStatus(422)->assertJsonPath('code', 'YEAR_CLOSED');
    }

    public function test_a_code_already_used_is_refused(): void
    {
        $year = $this->currentYear();
        $other = $this->otherYear();

        $this->actingAs($this->superAdmin(), 'web')->patchJson("/api/v1/academic/years/{$year->id}", $this->body($year, ['code' => $other->code]))->assertStatus(422);
    }

    public function test_a_branch_manager_cannot_edit_a_year(): void
    {
        $year = $this->currentYear();

        $this->actingAs($this->userWithRole('branch_manager', $this->branchA), 'web')->patchJson("/api/v1/academic/years/{$year->id}", $this->body($year))->assertForbidden();
    }

    public function test_the_general_calendar_screen_no_longer_offers_the_years_tab(): void
    {
        $html = $this->actingAs($this->superAdmin(), 'web')->get('/')->assertOk()->getContent();

        $this->assertStringNotContainsString('دورة حياة الأعوام الدراسية</span>', $html);
        $this->assertStringContainsString('data-ac-form="year-edit"', $html);
    }
}
