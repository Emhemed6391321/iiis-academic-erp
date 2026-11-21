<?php

namespace Tests\Feature\Marks;

use App\Contracts\Marks\SheetRosterResolver;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\StudentEnrollment;
use App\Support\Marks\MarkSheetKey;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Sheet opening guards: LEGACY years, cells with no rule, and a second-round sheet opened before its roster exists. */
class SheetOpenGuardsTest extends MarksTestCase
{
    use BuildsSheets;

    /** A subject added to the curriculum after the rules were published has no rule in the frozen version; returns its official code. */
    private function subjectAddedAfterPublish(): int
    {
        $row = (array) DB::table('subjects')->where('official_code', 1101)->first();
        unset($row['id']);
        DB::table('subjects')->insert(array_merge($row, ['official_code' => 1199, 'default_name' => 'مقرر مضاف بعد النشر', 'internal_code' => 'S1199']));

        return 1199;
    }

    private function enter($sheet, $user, array $cells)
    {
        return $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['batch_uuid' => (string) Str::uuid(), 'cells' => $cells]);
    }

    public function test_a_cell_without_a_rule_refuses_a_value_and_blocks_branch_approval(): void
    {
        $this->readyMarks();
        $code = $this->subjectAddedAfterPublish();
        $this->enrollmentFor($this->branchA, 'REGULAR');
        $user = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($user, $this->sheetPayload('S1_EXAM', 1, $code));
        $noRule = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->whereNull('max_value')->firstOrFail();

        $r = $this->enter($sheet, $user, [['mark_id' => $noRule->id, 'value' => 5000, 'expected_version' => 1]]);
        $r->assertStatus(422);
        $this->assertStringContainsString('لا توجد قاعدة', (string) $r->json('message'));

        $view = $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk();
        $cell = collect($view->json('data.cells'))->firstWhere('mark_id', $noRule->id);
        $this->assertTrue($cell['no_rule']);
        $this->assertFalse($cell['editable']);

        $fresh = MarkSheet::withoutGlobalScopes()->find($sheet->id);
        $a = $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/approve-branch", ['version' => $fresh->version]);
        $a->assertStatus(422);
        $this->assertStringContainsString('الإدارة العامة', (string) $a->json('message'));
        $this->assertSame('draft', MarkSheet::withoutGlobalScopes()->find($sheet->id)->status);
    }

    public function test_a_legacy_year_opens_no_sheet(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        DB::table('academic_year_grade_systems')->where('academic_year_id', $this->yearId)->update(['system' => 'LEGACY']);

        $r = $this->createSheet($this->branchUser('branch_manager'), $this->sheetPayload('S1_EXAM', 1, 1101));

        $r->assertStatus(422);
        $this->assertStringContainsString('النظام القديم', (string) $r->json('message'));
        $this->assertSame(0, MarkSheet::withoutGlobalScopes()->count());
    }

    public function test_reopening_a_draft_second_round_sheet_picks_up_students_confirmed_later(): void
    {
        $this->readyMarks(['SECOND_ROUND']);
        $a = $this->enrollmentFor($this->branchA);
        $confirmed = new \ArrayObject;
        $this->app->bind(SheetRosterResolver::class, fn () => new class($confirmed) implements SheetRosterResolver
        {
            public function __construct(private \ArrayObject $ids) {}

            public function enrollmentsFor(MarkSheetKey $key): Collection
            {
                return StudentEnrollment::query()->active()->whereIn('id', $this->ids->getArrayCopy())->orderBy('id')->get();
            }
        });
        $user = $this->branchUser('branch_manager');
        $payload = $this->sheetPayload('SECOND_ROUND', 1, 1101, ['round' => 'SECOND']);

        $sheet = $this->sheetFor($user, $payload);
        $this->assertSame(0, Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->count());

        $confirmed->append($a->id);
        $this->sheetFor($user, $payload);

        $this->assertSame([$a->id], Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->pluck('enrollment_id')->all());
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'SHEET_ROSTER_SYNCED')->count());
    }
}
