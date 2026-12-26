<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\MarkSheet;
use App\Models\Role;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** 2.35.1: trial students take no diploma number, each sheet shows the number of its own exam, and the institutes' new rights stay in their branch. */
class DeliveryFixesTest extends MarksTestCase
{
    use BuildsSeats;
    use BuildsSheets;

    public function test_trial_branches_take_no_central_number_and_are_not_counted_as_missing(): void
    {
        $this->seatWorld();
        DB::table('branches')->where('id', $this->branchB->id)->update(['name' => 'تجريبي']);
        $real = $this->named($this->branchA, 'بلال', 3);
        $trial = $this->named($this->branchB, 'أحمد', 3);
        $hq = $this->hqDirector();

        $this->actingAs($hq)->postJson('/api/v1/marks/seats/generate-central', ['year' => $this->yearId])->assertOk()
            ->assertJsonPath('data.issued', 1)->assertJsonPath('data.total', 1);
        $this->assertSame('300001', $this->seatOf($real, 'CENTRAL'));
        $this->assertNull($this->seatOf($trial, 'CENTRAL'));
        $this->getJson("/api/v1/marks/seats/summary?scope=CENTRAL&year={$this->yearId}")->assertOk()
            ->assertJsonPath('data.levels.0.total', 1)->assertJsonPath('data.levels.0.numbered', 1);
        $this->getJson("/api/v1/marks/confidential?year={$this->yearId}")->assertOk()->assertJsonPath('total', 1);

        // the trial branch still numbers its own students, to practise
        $this->generateSeats($this->branchUser('branch_manager', $this->branchB), 3)->assertOk()->assertJsonPath('data.issued', 1);
    }

    public function test_a_period_sheet_shows_the_branch_number_and_a_diploma_sheet_the_central_one(): void
    {
        $this->seatWorld();
        $this->readyMarks(['P1_COURSEWORK', 'DIPLOMA_FINAL']);
        FeatureSwitch::set('official_documents', true);
        $e = $this->named($this->branchA, 'خالد', 3);
        $manager = $this->branchUser('branch_manager');
        $hq = $this->hqDirector();
        $this->generateSeats($manager, 3)->assertOk();
        $this->actingAs($hq)->postJson('/api/v1/marks/seats/generate-central', ['year' => $this->yearId])->assertOk();
        $branchNo = $this->seatOf($e);
        $centralNo = $this->seatOf($e, 'CENTRAL');

        // the fixture rules do not split the period, so its exam sheet is made from the work sheet
        $period = $this->sheetFor($manager, $this->sheetPayload('P1_COURSEWORK', 3, 3101));
        DB::table('mark_sheets')->where('id', $period->id)->update(['period_key' => 'P1_EXAM', 'component' => MarkSheet::COMPONENT_PERIOD_EXAM]);
        $diploma = $this->sheetFor($hq, $this->sheetPayload('DIPLOMA_FINAL', 3, 3101, ['branch_id' => $this->branchA->id]));
        $print = fn ($user, string $kind, $sheet) => $this->actingAs($user)->get("/api/v1/documents/sheets/{$kind}/{$sheet->id}")->assertOk()->getContent();

        foreach (['roll-call', 'mark-sheet'] as $kind) {
            $html = $print($manager, $kind, $period);
            $this->assertStringContainsString($branchNo, $html, $kind);
            $this->assertStringNotContainsString($centralNo, $html, $kind);
            $html = $print($hq, $kind, $diploma);
            $this->assertStringContainsString($centralNo, $html, $kind);
            $this->assertStringNotContainsString($branchNo, $html, $kind);
        }
        $this->assertStringNotContainsString($centralNo, $print($manager, 'roll-call', $diploma), 'not sent to the branch yet');
        $this->actingAs($hq)->postJson('/api/v1/marks/seats/send-central', ['year' => $this->yearId])->assertOk();
        $this->assertStringContainsString($centralNo, $print($manager, 'roll-call', $diploma));
        $cells = $this->actingAs($manager)->getJson("/api/v1/marks/sheets/{$period->id}")->assertOk()->json('data.cells');
        $this->assertSame($branchNo, $cells[0]['seat_number']);
    }

    public function test_an_institute_account_records_excuses_and_behaviours_and_sends_requests_for_its_own_branch_only(): void
    {
        Storage::fake('local');
        $mine = $this->named($this->branchA, 'خالد')->student_id;
        $other = $this->named($this->branchB, 'سالم')->student_id;
        $role = Role::where('name', 'branch_exams_officer')->firstOrFail();
        $role->permissions()->syncWithoutDetaching(DB::table('permissions')->where('code', 'attendance.record')->pluck('id')); // as on the live system
        $this->actingAs($this->branchUser('branch_exams_officer'));

        $behaviour = ['violation_type' => 'تأخر', 'warning_level' => 'LEVEL_1'];
        $excuse = fn () => ['start_date' => '2026-12-01', 'reason' => 'مراجعة طبيب', 'document' => UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF")];
        $this->postJson("/api/v1/students/{$mine}/file/behaviors", $behaviour)->assertSuccessful();
        $this->post("/api/v1/students/{$mine}/file/excuses", $excuse(), ['Accept' => 'application/json'])->assertSuccessful();
        $this->assertContains($this->postJson("/api/v1/students/{$other}/file/behaviors", $behaviour)->status(), [403, 404]);
        $this->assertContains($this->post("/api/v1/students/{$other}/file/excuses", $excuse(), ['Accept' => 'application/json'])->status(), [403, 404]);

        $ticket = ['branch_id' => $this->branchB->id, 'category' => 'صيانة', 'priority' => 'medium', 'title' => 'مقاعد', 'description' => 'نقص في المقاعد'];
        $this->postJson('/api/v1/branches/requests', $ticket)->assertCreated()->assertJsonPath('data.branch_id', $this->branchA->id);
        $this->getJson('/api/v1/branches/requests')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/branches/directory')->assertForbidden();
        $this->getJson('/api/v1/branches/contracts')->assertForbidden();
        $this->postJson("/api/v1/students/{$mine}/file/notes", ['content' => 'x'])->assertForbidden();
    }
}
