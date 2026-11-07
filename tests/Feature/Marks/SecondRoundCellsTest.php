<?php

namespace Tests\Feature\Marks;

use App\Contracts\Marks\SheetRosterResolver;
use App\Models\Marks\Mark;
use App\Models\StudentEnrollment;
use App\Support\Marks\MarkSheetKey;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** T078: a second-round sheet holds only the (student, subject) pairs that failed, and only while SECOND_ROUND is open (US7.3, FR-010). */
class SecondRoundCellsTest extends MarksTestCase
{
    use BuildsSheets;

    /** Fake of 005's resolver: enrollment ids that failed each subject id. */
    private function fakeResolver(array $failed): void
    {
        $this->app->bind(SheetRosterResolver::class, fn () => new class($failed) implements SheetRosterResolver
        {
            public function __construct(private array $failed) {}

            public function enrollmentsFor(MarkSheetKey $key): Collection
            {
                return StudentEnrollment::query()->active()->whereIn('id', $this->failed[$key->subjectId] ?? [])->orderBy('id')->get();
            }
        });
    }

    public function test_only_the_failed_pairs_get_cells_on_a_second_round_sheet(): void
    {
        $this->readyMarks(['SECOND_ROUND']);
        $a = $this->enrollmentFor($this->branchA);
        $b = $this->enrollmentFor($this->branchA);
        $this->enrollmentFor($this->branchA);
        $c = $this->enrollmentFor($this->branchA);
        $s1 = $this->subjectByCode(1101);
        $s2 = $this->subjectByCode(1102);
        $this->fakeResolver([$s1 => [$a->id, $c->id], $s2 => [$b->id]]);
        $user = $this->branchUser('branch_manager');

        $one = $this->sheetFor($user, $this->sheetPayload('SECOND_ROUND', 1, 1101, ['round' => 'SECOND']));
        $two = $this->sheetFor($user, $this->sheetPayload('SECOND_ROUND', 1, 1102, ['round' => 'SECOND']));

        $this->assertEqualsCanonicalizing([$a->id, $c->id], Mark::withoutGlobalScopes()->where('mark_sheet_id', $one->id)->pluck('enrollment_id')->all());
        $this->assertSame([$b->id], Mark::withoutGlobalScopes()->where('mark_sheet_id', $two->id)->pluck('enrollment_id')->all());
    }

    public function test_the_cells_are_closed_when_the_second_round_window_is_closed(): void
    {
        $this->readyMarks(['SECOND_ROUND']);
        $a = $this->enrollmentFor($this->branchA);
        $this->fakeResolver([$this->subjectByCode(1101) => [$a->id]]);
        $user = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($user, $this->sheetPayload('SECOND_ROUND', 1, 1101, ['round' => 'SECOND']));
        $cell = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->firstOrFail();

        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['batch_uuid' => (string) Str::uuid(), 'cells' => [
            ['mark_id' => $cell->id, 'value' => 10, 'expected_version' => 1],
        ]])->assertOk();

        $this->openPeriod('SECOND_ROUND', null, false);
        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['batch_uuid' => (string) Str::uuid(), 'cells' => [
            ['mark_id' => $cell->id, 'value' => 12, 'expected_version' => 2],
        ]])->assertStatus(422)->assertJson(['code' => 'period_closed']);

        $view = $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk();
        $this->assertFalse($view->json('data.period.open'));
        $this->assertFalse($view->json('data.cells.0.editable'));
    }

    public function test_while_only_the_first_round_period_is_open_the_second_round_stays_closed(): void
    {
        $this->readyMarks(['S2_EXAM']);
        $this->enrollmentFor($this->branchA);
        $this->openPeriod('SECOND_ROUND', null, false);

        $this->createSheet($this->branchUser('branch_manager'), $this->sheetPayload('SECOND_ROUND', 1, 1101, ['round' => 'SECOND']))
            ->assertStatus(422)->assertJson(['code' => 'period_closed']);
    }
}
