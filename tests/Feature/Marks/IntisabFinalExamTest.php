<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\Mark;
use App\Models\RuleSetVersion;
use App\Services\Academic\RuleSetResolver;
use App\Services\Academic\RuleSetSnapshotBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * An Intisab student has no coursework and sits one exam at the end of the year, out of the whole maximum (studies office,
 * 2026-12-09). Rule sets made before that split his exam between the two semesters; rules:intisab-final-exam corrects a year,
 * and an open first-semester sheet lets him go at its next sync.
 */
class IntisabFinalExamTest extends MarksTestCase
{
    use BuildsSheets;

    /** The published version as the live site had it: the Intisab exam of levels 1-2 split 50/50 between the semesters. */
    private function splitIntisabExam(RuleSetVersion $version): void
    {
        $split = function (array $terms, $exam): array {
            foreach ($terms as $i => $t) {
                if (in_array($t['key'] ?? '', ['S1', 'S2'], true)) {
                    $terms[$i]['max_exam'] = $exam / 2;
                }
            }

            return $terms;
        };
        foreach (DB::table('subject_rules')->where('rule_set_version_id', $version->id)->where('enrollment_type', 'INTISAB')->where('term_scheme', 'SEMESTRAL')->get() as $r) {
            DB::table('subject_rules')->where('id', $r->id)->update(['terms' => json_encode($split(json_decode($r->terms, true), (float) $r->max_exam), JSON_UNESCAPED_UNICODE)]);
        }
        $content = $version->fresh()->snapshot;
        foreach ($content['rules'] as $i => $rule) {
            if ($rule['enrollment_type'] === 'INTISAB' && ($rule['term_scheme'] ?? '') === 'SEMESTRAL') {
                $content['rules'][$i]['terms'] = $split($rule['terms'], (float) $rule['max_exam']);
            }
        }
        DB::table('rule_set_versions')->where('id', $version->id)->update([
            'snapshot' => json_encode($content, JSON_UNESCAPED_UNICODE), 'content_hash' => app(RuleSetSnapshotBuilder::class)->hash($content),
        ]);
    }

    public function test_the_command_corrects_the_year_and_an_open_first_semester_sheet_lets_the_intisab_student_go(): void
    {
        $this->readyMarks();
        $this->splitIntisabExam($this->version);
        $reg = $this->enrollmentFor($this->branchA);
        $int = $this->enrollmentFor($this->branchA, 'INTISAB');
        $manager = $this->branchUser('branch_manager');

        // under the old rules he is in the first-semester exam out of 40, and a mark is entered for him
        $s1 = $this->sheetFor($manager, $this->sheetPayload('S1_EXAM', 1, 1101));
        $cell = Mark::withoutGlobalScopes()->where('mark_sheet_id', $s1->id)->where('enrollment_id', $int->id)->firstOrFail();
        $this->assertSame('40.00', $cell->max_value);
        $this->actingAs($manager)->postJson("/api/v1/marks/sheets/{$s1->id}/marks", ['batch_uuid' => (string) Str::uuid(), 'cells' => [
            ['mark_id' => $cell->id, 'value' => 30, 'expected_version' => 1],
        ]])->assertOk();

        $this->artisan('rules:intisab-final-exam', ['year' => (string) $this->yearId, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(1, RuleSetVersion::count(), 'a dry run writes nothing');

        $this->artisan('rules:intisab-final-exam', ['year' => (string) $this->yearId, '--reason' => 'الانتساب امتحان واحد في نهاية العام', '--by' => (string) $this->superAdmin()->id, '--publish' => true])
            ->assertSuccessful();
        $new = app(RuleSetResolver::class)->effectiveVersion($this->yearId);
        $this->assertNotSame($this->version->id, $new->id);
        $rule = app(RuleSetResolver::class)->snapshotOf($new)->rule(1, $this->subjectByCode(1101), 'INTISAB');
        $this->assertSame(0, $rule->capOf('S1', 'exam'));
        $this->assertSame(8000, $rule->capOf('S2', 'exam'));
        $this->assertSame(2800, app(RuleSetResolver::class)->snapshotOf($new)->rule(1, $this->subjectByCode(1101), 'REGULAR')->capOf('S1', 'exam'), 'regular rules unchanged');

        // the open sheet lets him go at its next sync; his row and the entered value stay (nothing is deleted)
        $this->actingAs($manager)->postJson("/api/v1/marks/sheets/{$s1->id}/sync-roster")->assertOk();
        $cell->refresh();
        $this->assertSame(Mark::ROSTER_EXCLUDED, $cell->roster_state);
        $this->assertSame('30.00', $cell->raw_value);
        $this->assertSame(Mark::ROSTER_ACTIVE, Mark::withoutGlobalScopes()->where('mark_sheet_id', $s1->id)->where('enrollment_id', $reg->id)->value('roster_state'));

        // the end-of-year exam takes him out of the whole maximum
        $s2 = $this->sheetFor($manager, $this->sheetPayload('S2_EXAM', 1, 1101));
        $this->assertSame('80.00', Mark::withoutGlobalScopes()->where('mark_sheet_id', $s2->id)->where('enrollment_id', $int->id)->value('max_value'));

        // running it again finds nothing to correct
        $this->artisan('rules:intisab-final-exam', ['year' => (string) $this->yearId, '--reason' => 'مرة ثانية للتأكد', '--by' => (string) $this->superAdmin()->id])
            ->expectsOutputToContain('تحتاج التصحيح: 0')->assertSuccessful();
    }

    public function test_by_student_entry_offers_an_intisab_student_only_the_end_of_year_exam(): void
    {
        $this->readyMarks();
        $int = $this->enrollmentFor($this->branchA, 'INTISAB');
        $reg = $this->enrollmentFor($this->branchA);
        $manager = $this->branchUser('branch_manager');
        $preparer = app(\App\Services\Marks\StudentSheetsPreparer::class);

        $this->assertSame(['S2_EXAM'], array_values(array_unique(array_column($preparer->missing($int, $manager), 'period_key'))));
        $this->assertEqualsCanonicalizing(['S1_COURSEWORK', 'S1_EXAM', 'S2_EXAM'], array_values(array_unique(array_column($preparer->missing($reg, $manager), 'period_key'))));
    }
}
