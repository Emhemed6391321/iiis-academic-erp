<?php

namespace Tests\Feature\Import;

use App\Services\Academic\RuleSetResolver;
use App\Services\Import\DiscrepancyAnalyzer;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsExecutionFixtures;
use Tests\Support\BuildsImportFixtures;

/**
 * T050: the official result of an old year is kept AS ISSUED; a parallel computation with that year's OWN published rules only
 * writes import_discrepancies for review. Computed mode (chosen per year at approval) stores COMPUTED rows beside the official ones.
 */
class DiscrepancyTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;
    use BuildsExecutionFixtures;
    use BuildsImportFixtures;

    private int $oldYear;

    protected function setUp(): void
    {
        parent::setUp();
        $this->execSetup();
        $this->actingAs($this->superAdmin());
        $this->oldYear = $this->yearId('2018-2019');
        $this->publishRulesFor($this->oldYear);
        // the CURRENT year gets its own, different pack: a discrepancy must be judged by the historical one
        $this->publishRulesFor($this->currentYear()->id);
    }

    protected function tearDown(): void
    {
        $this->cleanImport();
        parent::tearDown();
    }

    private function enrollRow(int $i, string $year, array $o = []): array
    {
        return $o + ['student_key' => $this->studentRow($i)['identity_national_id'], 'academic_year' => $year, 'study_level' => '1', 'branch_code' => '201', 'enrollment_type_code' => '1'];
    }

    /** every subject of level 1, both terms, each component at 80% of its cap (the year then computes to 80.00 %) */
    private function markRows(int $i, string $year = '2018-2019', ?int $skipSubjects = null): array
    {
        $snapshot = app(RuleSetResolver::class)->effectiveFor($this->yearId($year));
        $rows = [];
        $n = 0;
        foreach ($snapshot->subjectRules(1, 'REGULAR') as $rule) {
            if ($skipSubjects !== null && ++$n > count($snapshot->subjectRules(1, 'REGULAR')) - $skipSubjects) {
                break;
            }
            foreach (['S1', 'S2'] as $term) {
                $t = collect($rule->terms)->firstWhere('key', $term);
                $rows[] = ['student_key' => $this->studentRow($i)['identity_national_id'], 'academic_year' => $year, 'study_level' => '1', 'subject_code' => (string) $rule->officialCode,
                    'term' => $term, 'round' => '1', 'coursework_mark' => number_format($t->maxCoursework / 100 * 0.8, 2, '.', ''), 'exam_mark' => number_format($t->maxExam / 100 * 0.8, 2, '.', ''), 'absence_flag' => '0'];
            }
        }

        return $rows;
    }

    /** @return array{enrollments: int, marks: int} */
    private function load(int $students = 4, array $official = [], array $modes = [], ?int $skipSubjectsOfLast = null): array
    {
        $this->execute($this->stageApproved('students', array_map(fn ($i) => $this->studentRow($i), range(1, $students))))->assertExitCode(0);
        $official += [1 => ['ناجح', '80.00'], 2 => ['راسب', '79.95'], 3 => ['ناجح', '80.05'], 4 => ['ناجح', '70.00', '500.00']];
        $rows = [];
        foreach (range(1, $students) as $i) {
            [$text, $pct, $total] = ($official[$i] ?? ['ناجح', '80.00']) + [2 => ''];
            $rows[] = $this->enrollRow($i, '2018-2019', ['official_result' => $text, 'official_percentage' => $pct, 'official_total' => $total]);
        }
        $enrollments = $this->stageApproved('enrollments', $rows, $modes === [] ? [] : ['result_modes' => $modes]);
        $this->execute($enrollments)->assertExitCode(0);

        $marks = [];
        foreach (range(1, $students) as $i) {
            $marks = array_merge($marks, $this->markRows($i, '2018-2019', $i === $students ? $skipSubjectsOfLast : null));
        }
        $m = $this->stageApproved('marks', $marks, $modes === [] ? [] : ['result_modes' => $modes]);
        $this->execute($m)->assertExitCode(0);

        return ['enrollments' => $enrollments, 'marks' => $m];
    }

    private function flags(int $batch): \Illuminate\Support\Collection
    {
        return DB::table('import_discrepancies')->where('import_batch_id', $batch)->orderBy('id')->get();
    }

    public function test_the_parallel_computation_flags_differences_judged_by_the_historical_years_own_rules(): void
    {
        $ids = $this->load();
        $flags = $this->flags($ids['marks']);

        $byStudent = [];
        foreach ($flags as $f) {
            $student = DB::table('student_enrollments')->where('id', $f->student_enrollment_id)->value('student_id');
            $byStudent[$student][] = $f->kind;
        }
        $s = fn (int $i) => DB::table('students')->where('national_id', $this->studentRow($i)['identity_national_id'])->value('id');
        $this->assertArrayNotHasKey($s(1), $byStudent, 'official 80.00 equals the computed 80.00: nothing to review');
        $this->assertEqualsCanonicalizing(['percentage', 'pass_fail'], $byStudent[$s(2)], 'official FAILED at 79.95 against a computed pass at 80.00');
        $this->assertSame(['percentage'], $byStudent[$s(3)]);
        $this->assertEqualsCanonicalizing(['percentage', 'grade_band', 'total'], $byStudent[$s(4)], 'official 70.00 is another band than the computed 80.00; the stated total differs too');

        $pct = $flags->firstWhere('kind', 'percentage');
        $this->assertSame('open', $pct->review_status);
        $this->assertSame('79.95', $pct->official_value);
        $this->assertSame('80.00', $pct->computed_value);
        $this->assertSame((int) app(RuleSetResolver::class)->effectiveVersion($this->oldYear)->id, (int) $pct->rule_set_version_id, 'the version of 2018-2019, not the current year');
        $this->assertNotSame((int) app(RuleSetResolver::class)->effectiveVersion($this->currentYear()->id)->id, (int) $pct->rule_set_version_id);
    }

    public function test_the_official_results_stay_exactly_as_issued_and_nothing_else_is_written(): void
    {
        $this->execute($this->stageApproved('students', array_map(fn ($i) => $this->studentRow($i), range(1, 3))))->assertExitCode(0);
        $enr = $this->stageApproved('enrollments', array_map(fn ($i) => $this->enrollRow($i, '2018-2019', ['official_result' => $i === 2 ? 'راسب' : 'ناجح', 'official_percentage' => $i === 2 ? '79.95' : '80.00']), range(1, 3)));
        $this->execute($enr)->assertExitCode(0);
        $official = $this->rowSnapshot('enrollment_results');
        $this->assertCount(3, $official);
        $rules = DB::table('rule_set_versions')->count();

        $m = $this->stageApproved('marks', array_merge(...array_map(fn ($i) => $this->markRows($i), range(1, 3))));
        $this->execute($m)->assertExitCode(0);

        $this->assertSame($official, $this->rowSnapshot('enrollment_results'), 'IMPORTED_OFFICIAL rows are byte identical');
        $this->assertSame(0, DB::table('subject_results')->count());
        $this->assertSame(['IMPORTED_OFFICIAL'], DB::table('enrollment_results')->pluck('source')->unique()->values()->all());
        $this->assertSame($rules, DB::table('rule_set_versions')->count());
        $this->assertGreaterThan(0, DB::table('import_discrepancies')->count());
    }

    public function test_a_subject_without_marks_is_a_missing_subject_flag_and_an_enrollment_without_any_marks_is_not_compared(): void
    {
        $ids = $this->load(3, [], [], 1);
        $missing = $this->flags($ids['marks'])->where('kind', 'missing_subject');
        $this->assertCount(1, $missing, 'the last student lacks one subject');
        $this->assertNotNull($missing->first()->subject_id);

        // the enrollments batch ran before any mark existed: it compared nothing (no flags of its own)
        $this->assertSame(0, $this->flags($ids['enrollments'])->count());
    }

    public function test_a_year_without_a_published_pack_skips_the_comparison_with_a_no_rules_note_and_refuses_computed_mode(): void
    {
        $this->importYear('2019-2020');
        $this->execute($this->stageApproved('students', [$this->studentRow(1)]))->assertExitCode(0);
        $rows = [$this->enrollRow(1, '2019-2020', ['official_result' => 'راسب', 'official_percentage' => '10'])];
        $id = $this->stage('enrollments', $rows);
        $this->approveBatch($id, ['result_modes' => ['2019-2020' => 'computed']])->assertStatus(422)->assertJsonPath('code', 'RESULT_MODE_INVALID');
        $this->approveBatch($id)->assertOk();
        $this->execute($id)->assertExitCode(0);

        $this->assertArrayHasKey('W_NO_RULESET', $this->issueCodes($id));
        $this->assertSame(0, DB::table('import_discrepancies')->count());
        $this->assertSame(1, DB::table('enrollment_results')->count(), 'the official result is stored anyway');
        $issue = DB::table('import_issues')->where('import_batch_id', $id)->where('code', 'W_NO_RULESET')->latest('id')->first();
        $this->assertStringContainsString('2019-2020', (string) $issue->message_ar);
        $this->assertNull(app(DiscrepancyAnalyzer::class)->snapshotFor($this->yearId('2019-2020')), 'no pack: nothing to compare with');
    }

    public function test_computed_mode_stores_computed_rows_beside_the_official_ones_and_a_rollback_voids_them(): void
    {
        $ids = $this->load(2, [1 => ['ناجح', '80.00'], 2 => ['ناجح', '80.00']], ['2018-2019' => 'computed']);
        $this->assertSame(2, DB::table('enrollment_results')->where('source', 'IMPORTED_OFFICIAL')->where('round', 'FINAL')->count());
        $computed = DB::table('enrollment_results')->where('source', 'COMPUTED')->get();
        $this->assertCount(2, $computed);
        $this->assertSame(['FIRST'], $computed->pluck('round')->unique()->values()->all());
        $this->assertSame([$ids['marks']], $computed->pluck('import_batch_id')->map(fn ($v) => (int) $v)->unique()->values()->all(), 'stamped with the batch so it can be voided');
        $this->assertSame(12 * 2, DB::table('subject_results')->count());

        $this->artisan('import:rollback', ['batch' => $ids['marks'], '--reason' => 'تراجع عن دفعة الدرجات المحسوبة'])->assertExitCode(0);
        $this->assertSame(0, DB::table('enrollment_results')->where('source', 'COMPUTED')->whereNull('import_voided_at')->count());
        $this->assertSame(0, DB::table('subject_results')->whereNull('import_voided_at')->count());
        $this->assertSame(2, DB::table('enrollment_results')->where('source', 'IMPORTED_OFFICIAL')->whereNull('import_voided_at')->count(), 'the official rows belong to the other batch');
    }

    public function test_a_computed_row_that_existed_before_is_never_replaced(): void
    {
        $this->execute($this->stageApproved('students', [$this->studentRow(1)]))->assertExitCode(0);
        $enr = $this->stageApproved('enrollments', [$this->enrollRow(1, '2018-2019', ['official_result' => 'ناجح', 'official_percentage' => '80'])], ['result_modes' => ['2018-2019' => 'computed']]);
        $this->execute($enr)->assertExitCode(0);
        $e = DB::table('student_enrollments')->where('import_batch_id', $enr)->first();
        $now = now();
        DB::table('enrollment_results')->insert(['branch_id' => $e->branch_id, 'academic_year_id' => $e->academic_year_id, 'enrollment_id' => $e->id, 'round' => 'FIRST', 'source' => 'COMPUTED', 'state' => 'COMPUTED', 'outcome' => 'FAILED', 'created_at' => $now, 'updated_at' => $now]);
        $before = $this->rowSnapshot('enrollment_results');

        $m = $this->stageApproved('marks', $this->markRows(1), ['result_modes' => ['2018-2019' => 'computed']]);
        $this->execute($m)->assertExitCode(0);
        $first = DB::table('enrollment_results')->where('round', 'FIRST')->get();
        $this->assertCount(1, $first);
        $this->assertSame($before[(int) $first[0]->id], json_encode((array) $first[0], JSON_UNESCAPED_UNICODE), 'a result somebody else computed is left alone');
    }

    public function test_review_decisions_never_change_the_official_result_and_are_audited(): void
    {
        $ids = $this->load();
        $official = $this->rowSnapshot('enrollment_results');
        $flag = $this->flags($ids['marks'])->first();

        $this->actingAs($this->itUser())->postJson("/api/v1/import/discrepancies/{$flag->id}/review", ['review_status' => 'accepted_official', 'note' => ''])->assertStatus(422);
        $this->actingAs($this->itUser())->postJson("/api/v1/import/discrepancies/{$flag->id}/review", ['review_status' => 'wrong', 'note' => 'ملاحظة كافية'])->assertStatus(422);
        $this->actingAs($this->itUser())->postJson("/api/v1/import/discrepancies/{$flag->id}/review", ['review_status' => 'accepted_official', 'note' => 'النتيجة الرسمية القديمة هي المعتمدة'])->assertOk();

        $fresh = DB::table('import_discrepancies')->find($flag->id);
        $this->assertSame('accepted_official', $fresh->review_status);
        $this->assertNotNull($fresh->reviewed_by);
        $this->assertNotNull($fresh->reviewed_at);
        $this->assertSame($official, $this->rowSnapshot('enrollment_results'));
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'IMPORT_DISCREPANCY_REVIEWED')->count());

        $second = $this->flags($ids['marks'])->skip(1)->first();
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'))->postJson("/api/v1/import/discrepancies/{$second->id}/review", ['review_status' => 'escalated', 'note' => 'تُرفع للجنة المراجعة'])->assertOk();
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA))->postJson("/api/v1/import/discrepancies/{$second->id}/review", ['review_status' => 'escalated', 'note' => 'تُرفع للجنة المراجعة'])->assertStatus(403);
        $this->actingAs($this->itUser())->postJson('/api/v1/import/discrepancies/999999/review', ['review_status' => 'escalated', 'note' => 'تُرفع للجنة المراجعة'])->assertStatus(404);
    }

    public function test_the_list_filters_by_review_status_and_the_comparison_report_lists_every_flag(): void
    {
        $ids = $this->load();
        $total = DB::table('import_discrepancies')->where('import_batch_id', $ids['marks'])->count();
        $this->assertGreaterThan(0, $total);
        $first = $this->flags($ids['marks'])->first();
        $this->actingAs($this->itUser())->postJson("/api/v1/import/discrepancies/{$first->id}/review", ['review_status' => 'escalated', 'note' => 'تُرفع للجنة المراجعة'])->assertOk();

        $list = $this->actingAs($this->userWithRole('hq_studies_exams_office_director'))->getJson("/api/v1/import/batches/{$ids['marks']}/discrepancies")->assertOk();
        $this->assertSame($total, $list->json('data.total'));
        $this->assertNotEmpty($list->json('data.items.0.kind_label'));
        $this->assertNotEmpty($list->json('data.items.0.student_name'));
        $this->assertSame(1, $this->actingAs($this->itUser())->getJson("/api/v1/import/batches/{$ids['marks']}/discrepancies?review_status=escalated")->json('data.total'));

        $xlsx = $this->actingAs($this->itUser())->get("/api/v1/import/batches/{$ids['marks']}/discrepancies/report");
        $xlsx->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $xlsx->headers->get('Content-Type'));
        $this->assertStringStartsWith('PK', $xlsx->getContent());
        $this->assertCount($total, iterator_to_array(app(\App\Services\Import\DiscrepancyReportBuilder::class)->lines(\App\Models\Import\ImportBatch::findOrFail($ids['marks'])), false), 'SC-012: 100% of the flags are in the report');

        config(['import.report_xlsx_max' => 1]);
        $csv = $this->actingAs($this->itUser())->get("/api/v1/import/batches/{$ids['marks']}/discrepancies/report")->streamedContent();
        $lines = array_values(array_filter(explode("\n", trim(str_replace("\xEF\xBB\xBF", '', $csv)))));
        $this->assertCount($total + 1, $lines, 'header + one line per flag');
    }
}
