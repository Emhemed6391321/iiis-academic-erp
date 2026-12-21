<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\MarkSheet;
use App\Models\OfficialDocumentSignatory;
use App\Services\AdminSettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** T049: the printable review sheet (US3.2, FR-011): GET /api/v1/marks/sheets/{id}/review-print and its Arabic print page. */
class ReviewPrintTest extends MarksTestCase
{
    use BuildsSheets;

    /** @return array{0: MarkSheet, 1: \App\Models\User, 2: array<int, \App\Models\StudentEnrollment>} */
    private function world(): array
    {
        $this->readyMarks();
        $enrollments = [$this->enrollmentFor($this->branchA, 'REGULAR', 1, ['first_name' => 'سالم']), $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['first_name' => 'عمر']),
            $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['first_name' => 'خالد']), $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['first_name' => 'يوسف'])];
        $user = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($user, $this->sheetPayload('S1_EXAM', 1, 1101, ['teacher_name' => 'الأستاذ محمد المدرس']));
        $ids = array_column($this->markRows($sheet), 'mark_id');
        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['batch_uuid' => (string) Str::uuid(), 'cells' => [
            ['mark_id' => $ids[0], 'value' => 27.5, 'expected_version' => 1],
            ['mark_id' => $ids[1], 'status' => 'ABSENT_EXCUSED', 'expected_version' => 1],
            ['mark_id' => $ids[2], 'status' => 'CHEATING', 'expected_version' => 1],
        ]])->assertOk();

        return [$sheet, $user, $enrollments];
    }

    private function signatories(): void
    {
        foreach ([['verified_by', 'رئيس قسم الدراسة', 'عنوان رئيس القسم المعتمد'], ['approved_by', 'مدير الفرع', 'عنوان المدير المعتمد']] as [$slot, $label, $title]) {
            OfficialDocumentSignatory::updateOrCreate(['document_code' => 'grade_review_sheet', 'slot_key' => $slot], [
                'slot_label' => $label, 'custom_title_override' => $title, 'is_active' => true, 'show_name' => true, 'show_title' => true,
            ]);
        }
        AdminSettingsService::clearCache();
    }

    public function test_the_payload_carries_the_sheet_identity_and_only_raw_values_with_markers(): void
    {
        [$sheet, $user] = $this->world();

        $data = $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$sheet->id}/review-print")->assertOk()->assertJson(['success' => true])->json('data');

        $this->assertSame('الأستاذ محمد المدرس', $data['sheet']['teacher_name']);
        $this->assertSame('امتحان الفصل الأول', $data['sheet']['period_label']);
        $this->assertSame('الدور الأول', $data['sheet']['round_label']);
        $this->assertSame($this->branchA->name, $data['sheet']['branch_name']);
        $this->assertNotEmpty($data['sheet']['subject_name']);
        $this->assertNotEmpty($data['sheet']['academic_year_name']);
        $this->assertNotEmpty($data['sheet']['level_name']);
        $this->assertCount(4, $data['students']);
        // rows come in alphabetical order, not enrollment order
        $pairs = array_map(fn ($s) => $s['mark'] . '|' . $s['status'], $data['students']);
        $this->assertEqualsCanonicalizing(['27.5|VALUE', 'غ|ABSENT_EXCUSED', 'غش|CHEATING', '|EMPTY'], $pairs);
        $names = array_column($data['students'], 'name');
        $sorted = $names;
        usort($sorted, [\App\Services\Marks\SeatNumberGenerator::class, 'compareNames']);
        $this->assertSame($sorted, $names);
        $this->assertSame([1, 2, 3, 4], array_column($data['students'], 'index'));
        $json = json_encode($data);
        foreach (['subject_total', 'derived', 'percentage', 'result', 'band'] as $derivedKey) {
            $this->assertStringNotContainsString($derivedKey, $json, 'raw values only: nothing computed is printed');
        }
        $this->assertArrayHasKey('stamp', $data['signatures']);
        $this->assertSame('الأستاذ محمد المدرس', $data['signatures']['teacher']['name']);
    }

    public function test_printed_signatory_names_come_from_the_server_directory_not_from_admin_settings(): void
    {
        [$sheet, $user] = $this->world();
        $this->signatories();

        // a branch manager cannot read the admin-only settings endpoint, yet the print carries the configured titles
        $this->actingAs($user)->getJson('/api/v1/admin/settings/all')->assertStatus(403);
        $data = $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$sheet->id}/review-print")->assertOk()->json('data');

        $this->assertArrayNotHasKey('department_head', $data['signatures']);
        $this->assertSame('عنوان المدير المعتمد', $data['signatures']['branch_director']['title']);
    }

    public function test_the_print_page_is_a_proper_arabic_rtl_printable_document(): void
    {
        [$sheet, $user] = $this->world();
        $this->signatories();

        $html = $this->actingAs($user)->get("/marks/sheets/{$sheet->id}/review-print")->assertOk()->getContent();

        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('lang="ar"', $html);
        $this->assertStringContainsString('@page', $html);
        foreach (['كشف رصد الدرجات للمراجعة', 'الأستاذ محمد المدرس', 'امتحان الفصل الأول', 'الدور الأول', 'توقيع المدرس', 'عنوان المدير المعتمد', 'ختم المعهد', 'غش', '27.5', 'window.print'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertStringNotContainsString('عنوان رئيس القسم المعتمد', $html);
        foreach (['S1_EXAM', 'ABSENT_EXCUSED', 'CHEATING', 'draft'] as $code) {
            $this->assertStringNotContainsString($code, $html, "no raw code {$code} is visible");
        }
        $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'), 'balanced divs');
    }

    /** @isolates GET api/v1/marks/sheets/{id}/review-print */
    public function test_branch_isolation_and_permission(): void
    {
        [$sheet, $user] = $this->world();
        $this->enrollmentFor($this->branchB);

        $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$sheet->id}/review-print")->assertOk();
        $this->actingAs($this->otherBranchManager())->getJson("/api/v1/marks/sheets/{$sheet->id}/review-print")->assertStatus(404);
        $this->actingAs($this->otherBranchManager())->get("/marks/sheets/{$sheet->id}/review-print")->assertStatus(404);
        $this->actingAs($this->userWithRole('hq_it_office'))->getJson("/api/v1/marks/sheets/{$sheet->id}/review-print")->assertStatus(403);
        $this->actingAs($this->userWithRole('hq_it_office'))->get("/marks/sheets/{$sheet->id}/review-print")->assertStatus(403);
        $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'like', 'SHEET_%')->count());
    }

    public function test_the_diploma_review_sheet_is_hidden_from_a_branch_without_diploma_entry(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA, 'REGULAR', 3);
        $hq = $this->hqExamsDirector();
        $sheet = $this->sheetFor($hq, $this->sheetPayload('DIPLOMA_FINAL', 3, 3101, ['branch_id' => $this->branchA->id]));

        $this->actingAs($this->branchUser('branch_manager'))->getJson("/api/v1/marks/sheets/{$sheet->id}/review-print")->assertStatus(404);
    }
}
