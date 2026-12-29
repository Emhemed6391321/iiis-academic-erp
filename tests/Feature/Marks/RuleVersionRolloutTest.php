<?php

namespace Tests\Feature\Marks;

use App\Models\BranchNotice;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Models\RuleSetVersion;
use App\Services\Academic\RuleSetResolver;
use App\Services\Academic\RuleSetVersionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** 2.45.0: publishing a rule-set version moves the year's sheets to it, and marks it refuses go back to be corrected. */
class RuleVersionRolloutTest extends MarksTestCase
{
    use BuildsSheets;

    private const API = '/api/v1/academic';

    /** The first-semester exam of subject 1101 (regular) out of 20 instead of 28; the second semester takes the difference. */
    private static function lowerExam(array $terms): array
    {
        foreach ($terms as $i => $term) {
            $terms[$i]['max_exam'] = $term['key'] === 'S1' ? 20 : (float) $term['max_exam'] + 8;
        }

        return $terms;
    }

    private function draftWithLowerExam(): int
    {
        return $this->draftFromFixture($this->yearId, 'y2018_plus', function (array $raw): array {
            foreach ($raw['rules'] as $i => $rule) {
                if ((int) $rule['subject_id'] === 1101 && $rule['enrollment_type'] === 'REGULAR') {
                    $raw['rules'][$i]['terms'] = self::lowerExam($rule['terms']);
                }
            }

            return $raw;
        }, 2);
    }

    /** @param  array<int, int>  $values */
    private function sheetWithMarks(array $values, string $status = MarkSheet::STATUS_DRAFT, bool $branchB = false): MarkSheet
    {
        foreach ($values as $ignored) {
            $this->enrollmentFor($branchB ? $this->branchB : $this->branchA);
        }
        $sheet = $this->sheetFor($branchB ? $this->otherBranchManager() : $this->branchUser('branch_manager'), $this->sheetPayload('S1_EXAM'));
        foreach (Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->orderBy('id')->pluck('id') as $i => $id) {
            DB::table('marks')->where('id', $id)->update(['raw_value' => $values[$i], 'entry_status' => Mark::VALUE]);
        }
        DB::table('mark_sheets')->where('id', $sheet->id)->update(['status' => $status]);

        return $sheet->fresh();
    }

    /** @return float[] */
    private function column(MarkSheet $sheet, string $column): array
    {
        return Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->orderBy('id')->pluck($column)->map(fn ($v) => (float) $v)->all();
    }

    private function yearStatus(): array
    {
        return $this->actingAs($this->superAdmin())->getJson(self::API . "/rule-sets/{$this->yearId}/sheets")->assertOk()->json('data');
    }

    public function test_publishing_moves_the_sheets_and_sends_back_an_approved_one_with_refused_marks(): void
    {
        $this->readyMarks();
        $approved = $this->sheetWithMarks([25, 15], MarkSheet::STATUS_BRANCH_APPROVED);
        $fits = $this->sheetWithMarks([10, 20], MarkSheet::STATUS_BRANCH_APPROVED, branchB: true);
        $this->assertSame([28.0, 28.0], $this->column($approved, 'max_value'));
        $this->actingAs($this->superAdmin());
        $v2 = $this->draftWithLowerExam();

        // the impact is told before publishing, and telling it writes nothing
        $impact = $this->getJson(self::API . "/rule-versions/{$v2}/publish-impact")->assertOk()->json('data');
        $this->assertSame([2, 4, 1, 1], [$impact['sheets'], $impact['cells'], $impact['conflicts'], $impact['returned']]);
        $this->assertSame([28.0, 28.0], $this->column($approved, 'max_value'));
        $this->assertSame('branch_approved', $approved->fresh()->status);

        $this->postJson(self::API . "/rule-versions/{$v2}/publish")->assertOk();

        $this->assertSame('DRAFT', RuleSetVersion::find($this->version->id)->status, 'the version it replaces is withdrawn');
        $this->assertSame([20.0, 20.0], $this->column($approved, 'max_value'));
        $this->assertSame([25.0, 15.0], $this->column($approved, 'raw_value'), 'no mark is changed');
        $this->assertSame('returned', $approved->fresh()->status);
        $this->assertStringContainsString('عددها 1', $approved->fresh()->return_reason);
        $this->assertSame('branch_approved', $fits->fresh()->status, 'marks that fit stay approved');
        $this->assertSame([$v2, $v2], [(int) $approved->fresh()->rule_set_version_id, (int) $fits->fresh()->rule_set_version_id]);
        $this->assertEquals([$this->branchA->id], BranchNotice::pluck('branch_id')->all());

        $status = $this->yearStatus();
        $this->assertSame(0, $status['outdated']);
        $this->assertSame([[$approved->id, 1]], array_map(fn ($s) => [$s['id'], $s['marks']], $status['to_correct']));

        // the branch cannot approve before correcting; after it the sheet leaves the list
        $manager = $this->branchUser('branch_manager');
        $approve = fn () => $this->actingAs($manager)->postJson("/api/v1/marks/sheets/{$approved->id}/approve-branch", ['version' => $approved->fresh()->version]);
        $this->assertStringContainsString('أعلى من الحد', $approve()->assertStatus(422)->json('message'));
        $mark = Mark::withoutGlobalScopes()->where('mark_sheet_id', $approved->id)->orderBy('id')->first();
        $this->postJson("/api/v1/marks/sheets/{$approved->id}/marks", ['batch_uuid' => (string) Str::uuid(), 'cells' => [
            ['mark_id' => $mark->id, 'value' => 18, 'expected_version' => $mark->version],
        ]])->assertOk();
        $approve()->assertOk();
        $this->assertSame([], $this->yearStatus()['to_correct']);
    }

    public function test_a_used_version_is_withdrawn_corrected_and_published_again(): void
    {
        $this->readyMarks();
        $sheet = $this->sheetWithMarks([25]);
        $this->actingAs($this->superAdmin());
        $id = $this->version->id;
        $this->assertNotNull($this->version->fresh()->first_used_at);

        $this->postJson(self::API . "/rule-versions/{$id}/withdraw", ['reason' => 'خطأ في توزيع الدرجات'])->assertOk();

        $this->assertNull(app(RuleSetResolver::class)->effectiveVersion($this->yearId));
        $this->assertSame([25.0], $this->column($sheet, 'raw_value'));
        $manager = $this->branchUser('branch_manager');
        $this->actingAs($manager)->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk();
        $this->postJson("/api/v1/marks/sheets/{$sheet->id}/approve-branch", ['version' => $sheet->version])->assertStatus(422)
            ->assertJsonPath('message', 'قواعد هذا العام مسحوبة للتعديل. يُعتمد الكشف بعد نشرها.');

        $this->actingAs($this->superAdmin());
        $rule = DB::table('subject_rules')->where('rule_set_version_id', $id)->where('subject_id', $this->subjectByCode(1101))->where('enrollment_type', 'REGULAR')->first();
        app(RuleSetVersionService::class)->saveRule(RuleSetVersion::find($id), [
            'level' => 1, 'subject_id' => $rule->subject_id, 'enrollment_type' => 'REGULAR', 'terms' => self::lowerExam(json_decode($rule->terms, true)),
        ]);
        $this->postJson(self::API . "/rule-versions/{$id}/publish")->assertOk();

        $this->assertSame([20.0], $this->column($sheet, 'max_value'), 'the same version number, the corrected limit');
        $this->assertSame(1, $this->yearStatus()['to_correct'][0]['marks']);
    }

    public function test_results_wait_for_a_recompute_and_a_finally_approved_branch_is_left_alone(): void
    {
        $this->readyMarks();
        $open = $this->sheetWithMarks([25]);
        $final = $this->sheetWithMarks([25], MarkSheet::STATUS_BRANCH_APPROVED, branchB: true);
        foreach ([$open, $final] as $sheet) {
            EnrollmentResult::factory()->create([
                'enrollment_id' => Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->value('enrollment_id'), 'branch_id' => $sheet->branch_id,
                'academic_year_id' => $this->yearId, 'rule_set_version_id' => $this->version->id, 'state' => 'COMPUTED',
            ]);
        }
        ResultRelease::withoutGlobalScopes()->create(['branch_id' => $this->branchB->id, 'academic_year_id' => $this->yearId, 'round' => 'FIRST', 'state' => ResultRelease::STATE_CENTRAL_APPROVED]);
        $this->actingAs($this->superAdmin());
        app(RuleSetVersionService::class)->freeze($this->version, 'AD-1', auth()->id());
        $this->postJson(self::API . "/rule-versions/{$this->version->id}/withdraw", ['reason' => 'خطأ في توزيع الدرجات'])->assertStatus(409);

        $v2 = $this->draftWithLowerExam();
        $this->postJson(self::API . "/rule-versions/{$v2}/publish")->assertOk();

        $this->assertSame('FROZEN', $this->version->fresh()->status);
        $this->assertSame([20.0], $this->column($open, 'max_value'), 'a branch still open leaves the frozen version');
        $this->assertSame([28.0], $this->column($final, 'max_value'));
        $this->assertSame([$this->version->id, 'branch_approved'], [(int) $final->fresh()->rule_set_version_id, $final->fresh()->status]);
        $state = fn (MarkSheet $s) => EnrollmentResult::withoutGlobalScopes()->where('branch_id', $s->branch_id)->value('state');
        $this->assertSame(['STALE', 'COMPUTED'], [$state($open), $state($final)]);
        $this->assertSame($v2, app(RuleSetResolver::class)->effectiveVersion($this->yearId)->id);
    }

    public function test_sheets_left_on_an_older_version_can_be_moved_without_a_new_publish(): void
    {
        $this->readyMarks();
        $sheet = $this->sheetWithMarks([10]);
        $this->actingAs($this->superAdmin());
        $v2 = $this->draftWithLowerExam();
        $this->postJson(self::API . "/rule-versions/{$v2}/publish")->assertOk();
        // as the live sheets were before 2.45.0
        DB::table('mark_sheets')->where('id', $sheet->id)->update(['rule_set_version_id' => $this->version->id]);
        DB::table('marks')->where('mark_sheet_id', $sheet->id)->update(['max_value' => 28]);

        $this->assertSame(1, $this->yearStatus()['outdated']);
        $this->postJson(self::API . "/rule-versions/{$this->version->id}/apply")->assertStatus(409);
        $this->postJson(self::API . "/rule-versions/{$v2}/apply")->assertOk()->assertJsonPath('data.cells', 1);

        $this->assertSame([20.0], $this->column($sheet, 'max_value'));
        $this->assertSame(0, $this->yearStatus()['outdated']);
    }

    public function test_the_year_lists_the_one_version_in_force_and_an_empty_draft_cannot_replace_it(): void
    {
        $this->readyMarks();
        $sheet = $this->sheetWithMarks([10], MarkSheet::STATUS_BRANCH_APPROVED);
        $this->actingAs($this->superAdmin());
        $empty = $this->postJson(self::API . "/rule-sets/{$this->yearId}/versions", ['mode' => 'blank', 'reason' => 'مسودة فارغة'])->assertCreated()->json('data.id');

        $this->getJson(self::API . "/rule-versions/{$empty}/publish-impact")->assertOk();
        $this->postJson(self::API . "/rule-versions/{$empty}/publish")->assertStatus(422);

        $set = $this->getJson(self::API . "/rule-sets?year_id={$this->yearId}")->assertOk()->json('data.0');
        $this->assertSame([$this->version->id], collect($set['versions'])->where('in_force', true)->pluck('id')->values()->all());
        $this->assertNotEmpty($set['subjects'][$this->subjectByCode(1101)]);
        $this->assertSame(['branch_approved', 28.0], [$sheet->fresh()->status, $this->column($sheet, 'max_value')[0]], 'a refused publish changes nothing');
    }

    public function test_reading_and_applying_need_their_permissions(): void
    {
        $this->readyMarks();
        $viewer = $this->userWithPermissions(['rules.view'], null, 'GLOBAL_SCOPE');
        $id = $this->version->id;

        $this->actingAs($viewer)->getJson(self::API . "/rule-sets/{$this->yearId}/sheets")->assertOk();
        $this->getJson(self::API . "/rule-versions/{$id}/publish-impact")->assertForbidden();
        $this->postJson(self::API . "/rule-versions/{$id}/apply")->assertForbidden();
        $this->actingAs($this->userWithPermissions(['marks.view'], $this->branchA))->getJson(self::API . "/rule-sets/{$this->yearId}/sheets")->assertForbidden();
    }
}
