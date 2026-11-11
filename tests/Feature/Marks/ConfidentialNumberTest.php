<?php

namespace Tests\Feature\Marks;

use Illuminate\Support\Facades\DB;

/** T071: confidential (blind marking) numbers are entered by the central committee and never reach a branch user. */
class ConfidentialNumberTest extends MarksTestCase
{
    use BuildsEntryModes;
    use BuildsSeats;
    use BuildsSheets;

    private const CODE = 'QX7391';

    private function url(int $enrollmentId): string
    {
        return "/api/v1/marks/confidential/{$enrollmentId}";
    }

    public function test_only_the_committee_reads_and_enters(): void
    {
        $this->seatWorld();
        $e = $this->named($this->branchA, 'أحمد', 3);
        $dir = $this->hqDirector();

        $this->actingAs($dir)->putJson($this->url($e->id), ['code' => self::CODE])->assertOk();
        $list = $this->actingAs($dir)->getJson("/api/v1/marks/confidential?year={$this->yearId}")->assertOk()->json('data');
        $this->assertSame(self::CODE, collect($list)->firstWhere('enrollment_id', $e->id)['code']);

        foreach ([$this->branchUser('branch_manager'), $this->branchUser('branch_exams_officer'), $this->userWithRole('hq_exams_director'), $this->userWithRole('hq_it_office')] as $user) {
            $this->actingAs($user)->getJson("/api/v1/marks/confidential?year={$this->yearId}")->assertStatus(403);
            $this->actingAs($user)->putJson($this->url($e->id), ['code' => 'ZZ1'])->assertStatus(403);
        }
        $this->assertSame(self::CODE, DB::table('confidential_numbers')->where('enrollment_id', $e->id)->value('code'));
    }

    public function test_the_value_never_appears_in_any_branch_payload(): void
    {
        $this->seatWorld();
        $this->readyMarks();
        $e = $this->named($this->branchA, 'أحمد');
        $this->actingAs($this->hqDirector())->putJson($this->url($e->id), ['code' => self::CODE])->assertOk();
        $manager = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($manager, $this->sheetPayload('S1_EXAM', 1, 1101));
        $this->generateSeats($manager)->assertOk();
        $this->actingAs($this->hqDirector())->postJson('/api/v1/marks/seats/generate-central', ['year' => $this->yearId])->assertOk();

        $payloads = [
            $this->actingAs($manager)->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk()->getContent(),
            $this->actingAs($manager)->getJson('/api/v1/marks/sheets')->assertOk()->getContent(),
            $this->actingAs($manager)->getJson("/api/v1/marks/by-student/{$e->id}")->assertOk()->getContent(),
            $this->actingAs($manager)->getJson("/api/v1/marks/seats/summary?year={$this->yearId}")->assertOk()->getContent(),
            $this->actingAs($manager)->getJson("/api/v1/marks/seats/pattern?year={$this->yearId}&scope=BRANCH")->assertOk()->getContent(),
            $this->actingAs($manager)->get("/marks/sheets/{$sheet->id}")->assertOk()->getContent(),
            $this->actingAs($manager)->get("/marks/sheets/{$sheet->id}/review-print")->assertOk()->getContent(),
            $this->actingAs($manager)->get('/marks/seats')->assertOk()->getContent(),
            $this->generateSeats($manager)->getContent(),
        ];
        foreach ($payloads as $i => $body) {
            $this->assertStringNotContainsString(self::CODE, $body, "branch payload #{$i}");
            if (str_starts_with($body, '{')) {
                $this->assertStringNotContainsStringIgnoringCase('confidential', $body, "branch payload #{$i} carries no confidential field");
            }
        }
        $this->actingAs($manager)->getJson("/api/v1/marks/sheets/{$sheet->id}?blind=1")->assertStatus(403);
    }

    public function test_a_duplicate_code_in_a_year_is_refused_but_can_repeat_in_another_year(): void
    {
        $this->seatWorld();
        $one = $this->named($this->branchA, 'أحمد', 3);
        $two = $this->named($this->branchB, 'بلال', 3);
        $dir = $this->hqDirector();

        $this->actingAs($dir)->putJson($this->url($one->id), ['code' => self::CODE])->assertOk();
        $this->actingAs($dir)->putJson($this->url($two->id), ['code' => strtolower(self::CODE)])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->actingAs($dir)->putJson($this->url($two->id), ['code' => self::CODE])->assertStatus(422);
        $this->assertSame(1, DB::table('confidential_numbers')->count());
        // the same student keeps the same code without a duplicate error and without a second audit entry
        $audit = DB::table('system_audit_trails')->where('event_type', 'CONFIDENTIAL_SET')->count();
        $this->actingAs($dir)->putJson($this->url($one->id), ['code' => self::CODE])->assertOk();
        $this->assertSame($audit, DB::table('system_audit_trails')->where('event_type', 'CONFIDENTIAL_SET')->count());
        $this->actingAs($dir)->putJson($this->url($one->id), ['code' => 'NEW55'])->assertOk();
        $this->actingAs($dir)->putJson($this->url($two->id), ['code' => self::CODE])->assertOk();
    }

    public function test_the_code_is_validated(): void
    {
        $this->seatWorld();
        $e = $this->named($this->branchA, 'أحمد', 3);
        foreach (['', 'a b', 'ع١٢', str_repeat('9', 21)] as $bad) {
            $this->actingAs($this->hqDirector())->putJson($this->url($e->id), ['code' => $bad])->assertStatus(422)->assertJsonValidationErrors('code');
        }
        $this->actingAs($this->hqDirector())->putJson($this->url(999999), ['code' => 'A1'])->assertStatus(404);
        $this->assertSame(0, DB::table('confidential_numbers')->count());
    }

    public function test_there_is_no_auto_generation_endpoint(): void
    {
        $paths = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map->uri()->filter(fn ($u) => str_starts_with($u, 'api/') && str_contains($u, 'marks/confidential'))->values()->all();
        sort($paths);
        $this->assertSame(['api/v1/marks/confidential', 'api/v1/marks/confidential/sheet', 'api/v1/marks/confidential/{enrollment}'], $paths);
    }

    public function test_setting_a_code_is_audited_without_leaking_the_value_into_the_ledger(): void
    {
        $this->seatWorld();
        $e = $this->named($this->branchA, 'أحمد', 3);
        $this->actingAs($this->hqDirector())->putJson($this->url($e->id), ['code' => self::CODE])->assertOk();
        $this->actingAs($this->hqDirector())->putJson($this->url($e->id), ['code' => 'CHG42'])->assertOk();

        $rows = DB::table('system_audit_trails')->where('event_type', 'CONFIDENTIAL_SET')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame($e->branch_id, (int) $rows[0]->branch_id);
        foreach ($rows as $row) {
            $this->assertStringNotContainsString(self::CODE, json_encode($row));
            $this->assertStringNotContainsString('CHG42', json_encode($row));
        }
    }

    public function test_blind_mode_shows_the_code_instead_of_the_name_for_the_committee_only(): void
    {
        $this->seatWorld();
        $this->readyMarks();
        $e = $this->enrollmentFor($this->branchA, 'REGULAR', 3, ['first_name' => 'عبدالرحمن']);
        $this->actingAs($this->hqDirector())->putJson($this->url($e->id), ['code' => self::CODE])->assertOk();
        $sheet = $this->sheetFor($this->hqExamsDirector(), $this->sheetPayload('DIPLOMA_FINAL', 3, 3101, ['branch_id' => $this->branchA->id]));

        $blind = $this->actingAs($this->hqDirector())->getJson("/api/v1/marks/sheets/{$sheet->id}?blind=1")->assertOk();
        $cell = $blind->json('data.cells.0');
        $this->assertSame(self::CODE, $cell['confidential_code']);
        $this->assertNull($cell['student_name']);
        $this->assertNull($cell['academic_number']);
        $this->assertTrue($blind->json('data.blind'));
        $this->assertStringNotContainsString('عبدالرحمن', json_encode($blind->json(), JSON_UNESCAPED_UNICODE));

        // HQX enters diploma marks but is not the committee: no blind view, and the normal view carries no code
        $this->actingAs($this->hqExamsDirector())->getJson("/api/v1/marks/sheets/{$sheet->id}?blind=1")->assertStatus(403);
        $plain = $this->actingAs($this->hqExamsDirector())->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk();
        $this->assertStringNotContainsString(self::CODE, $plain->getContent());
        $this->assertStringStartsWith('عبدالرحمن', $plain->json('data.cells.0.student_name'));

        // entering through the blind payload works with the mark ids
        $this->saveSheet($this->hqDirector(), $sheet, [['mark_id' => $cell['mark_id'], 'value' => 11, 'expected_version' => $cell['version']]])->assertOk();
    }

    public function test_the_confidential_page_renders_for_the_committee_only(): void
    {
        $this->seatWorld();
        $e = $this->named($this->branchA, 'أحمد', 3);
        $this->actingAs($this->hqDirector())->putJson($this->url($e->id), ['code' => self::CODE])->assertOk();

        $html = $this->actingAs($this->hqDirector())->get('/marks/confidential')->assertOk()->assertSee('confidentialPage()', false)->getContent();
        $this->assertStringContainsString('dir="rtl"', $html);
        foreach (['الأرقام السرية للدبلوم', 'الرقم السري', 'الطالب', 'حفظ'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (['conf-filters', 'conf-table', 'filter-year', 'filter-branch', 'filter-level'] as $id) {
            $this->assertStringContainsString('id="' . $id . '"', $html);
        }
        $this->assertStringContainsString('/api/v1/marks/confidential', $html);
        $this->assertStringNotContainsString(self::CODE, $html, 'codes arrive through the API only');
        $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'));
        $this->actingAs($this->branchUser('branch_manager'))->get('/marks/confidential')->assertStatus(403);
        $this->actingAs($this->hqExamsDirector())->get('/marks/confidential')->assertStatus(403);
    }
}
