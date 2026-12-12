<?php

namespace Tests\Feature\Reports;

use App\Models\ReportRun;
use App\Models\Results\ResultRelease;
use App\Services\Audit\AuditLedger;
use App\Services\Reports\Exporters\ReportTable;
use App\Services\Reports\ReportRegistry;
use App\Services\Reports\ReportResult;
use Illuminate\Support\Facades\DB;
use Shuchkin\SimpleXLSX;

/** T039 (US8): the exported file carries exactly the numbers on screen; a branch export has no foreign rows; named lists are audited first. */
class ExportParityTest extends ReportsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        [$s1, $s2, $s3] = $this->subjectIds(3);
        foreach ([[$this->branchA, 'ليث'], [$this->branchA, 'مروان'], [$this->branchB, 'غريب']] as $i => [$branch, $name]) {
            $e = $this->makeResult($branch, ['name' => $name, 'stat' => $i === 1 ? 'FAILED' : 'PASSED', 'pct' => 80 - $i, 'subjects' => [$s1 => $i === 1 ? 'FAIL' : 'PASS', $s2 => $i === 1 ? 'FAIL' : 'PASS']]);
            $sheet = DB::table('mark_sheets')->where('branch_id', $branch->id)->value('id') ?? DB::table('mark_sheets')->insertGetId([
                'branch_id' => $branch->id, 'academic_year_id' => $this->yearId, 'study_level_id' => $this->level(1)->id, 'subject_id' => $s1,
                'period_key' => 'S1_EXAM', 'round' => 'FIRST', 'component' => 'EXAM', 'status' => 'branch_approved', 'requires_central' => false, 'version' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('marks')->insert([
                'mark_sheet_id' => $sheet, 'enrollment_id' => $e->id, 'branch_id' => $branch->id, 'raw_value' => 0, 'entry_status' => 'VALUE', 'max_value' => 100,
                'is_required' => true, 'roster_state' => 'ACTIVE', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->release($this->branchB, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->rebuildAll();
    }

    /** @return array<string, string> */
    private function params(string $code, $branch = null): array
    {
        $q = ['academic_year_id' => $this->yearId];
        if ($branch !== null) {
            $q['branch_id'] = $branch->id;
        }
        if ($code === 'lists.branch-marks') {
            $q['study_level_id'] = $this->level(1)->id;
        }
        if (str_starts_with($code, 'comparison.years')) {
            $q = ['year_from' => $this->yearId, 'year_to' => $this->yearId];
        }

        return $q;
    }

    /** @return list<list<mixed>> */
    private function sheet(string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'rep') . '.xlsx';
        file_put_contents($path, $bytes);
        $x = SimpleXLSX::parse($path);
        @unlink($path);
        $this->assertNotFalse($x, 'a readable xlsx');

        return $x->rows();
    }

    private function export(string $code, array $q, $user, string $format = 'xlsx')
    {
        return $this->actingAs($user)->get('/api/v1/reports/' . $code . '/export?' . http_build_query($q + ['format' => $format]));
    }

    public function test_the_file_equals_the_screen_for_every_report(): void
    {
        $checked = 0;
        foreach (array_keys(app(ReportRegistry::class)->all()) as $code) {
            $q = $this->params($code, str_starts_with($code, 'comparison') || $code === 'periodic' || $code === 'reconciliation.post-promotion' || $code === 'admin.completion' || $code === 'admin.student-counts' ? null : $this->branchA);
            $path = $this->screenPath($code);
            $screen = $this->actingAs($this->superAdmin())->getJson('/api/v1/reports/' . $path . '?' . http_build_query($q))->assertOk()->json('data');
            $response = $this->export($code, $q, $this->superAdmin())->assertOk();
            $this->assertStringContainsString('spreadsheetml', (string) $response->headers->get('Content-Type'), $code);
            $this->assertStringContainsString('filename*=UTF-8', (string) $response->headers->get('Content-Disposition'), $code);

            $rows = $this->sheet($response->getContent());
            $result = ReportResult::fromArray($screen);
            $this->assertSame($result->title, $rows[0][0], "$code title in row 1");
            $this->assertStringStartsWith('المرشحات:', $rows[1][0], $code);
            $this->assertStringStartsWith('تاريخ التوليد:', $rows[2][0], $code);
            $this->assertStringStartsWith('المنفِّذ:', $rows[3][0], $code);
            $this->assertStringStartsWith('آخر تحديث للبيانات:', $rows[4][0], $code);
            $this->assertSame(ReportTable::header($result), array_slice($rows[6], 0, count(ReportTable::header($result))), "$code header");

            $expected = ReportTable::rows($result);
            foreach ($expected as $i => $line) {
                foreach ($line as $j => $value) {
                    $got = $rows[7 + $i][$j] ?? '';
                    is_numeric($value) ? $this->assertEqualsWithDelta((float) $value, (float) $got, 0.0051, "$code r$i c$j") : $this->assertSame((string) $value, (string) $got, "$code r$i c$j");
                }
            }
            if (($totals = ReportTable::totals($result)) !== null) {
                $this->assertSame((string) $totals[0], (string) $rows[7 + count($expected)][0], "$code totals row");
            }
            $checked++;
        }
        $this->assertGreaterThanOrEqual(18, $checked);
    }

    private function screenPath(string $code): string
    {
        return match ($code) {
            'comparison.branches' => 'comparison/branches', 'comparison.years' => 'comparison/years', 'comparison.subjects' => 'comparison/subjects',
            'lists.passed' => 'lists/passed', 'lists.failed' => 'lists/failed', 'lists.general-result' => 'lists/general-result',
            'lists.branch-marks' => 'lists/branch-marks', 'lists.suspended' => 'lists/suspended', 'lists.exceptional-year' => 'lists/exceptional-year', 'lists.failed-subjects' => 'lists/failed-subjects', 'lists.exhausted-years' => 'lists/exhausted-years',
            'reconciliation.post-promotion' => 'reconciliation/post-promotion',
            default => str_starts_with($code, 'admin.') ? 'admin/' . substr($code, 6) : $code,
        };
    }

    public function test_numbers_are_real_numbers_and_percentages_have_two_decimals(): void
    {
        $rows = $this->sheet($this->export('gender', $this->params('gender'), $this->hq())->assertOk()->getContent());

        $header = array_flip($rows[6]);
        $data = $rows[7];
        $this->assertTrue(is_int($data[$header['الطلبة']]) || is_float($data[$header['الطلبة']]), 'students is numeric, not text');
        $this->assertTrue(is_numeric($data[$header['نسبة النجاح']]));
        $this->assertSame(round((float) $data[$header['نسبة النجاح']], 2), (float) $data[$header['نسبة النجاح']]);
    }

    public function test_a_branch_export_has_no_foreign_rows_for_any_report(): void
    {
        $manager = $this->userWithRole('branch_manager', $this->branchA);
        $checked = 0;
        foreach (array_keys(app(ReportRegistry::class)->all()) as $code) {
            if (! $manager->hasPermission(app(ReportRegistry::class)->find($code)['permission']) || app(ReportRegistry::class)->find($code)['central_only']) {
                $this->export($code, $this->params($code), $manager)->assertStatus(403);
                continue;
            }
            $response = $this->export($code, $this->params($code), $manager);
            if ($response->status() === 422) {
                continue; // e.g. a report that needs a state the fixture lacks; it must not leak either
            }
            $response->assertOk();
            $text = implode(' ', array_map(fn ($r) => implode(' ', array_map('strval', $r)), $this->sheet($response->getContent())));
            $this->assertStringNotContainsString($this->branchB->name, $text, "$code leaks the other branch name");
            $this->assertStringNotContainsString('غريب', $text, "$code leaks a foreign student");
            $checked++;
        }
        $this->assertGreaterThanOrEqual(8, $checked);
        $this->export('gender', $this->params('gender', $this->branchB), $manager)->assertStatus(403);
    }

    public function test_export_needs_the_export_permission_and_the_report_permission(): void
    {
        $this->export('gender', $this->params('gender'), $this->userWithRole('hq_it_office'))->assertStatus(403);
        $docs = $this->userWithRole('hq_documents_unit_head'); // holds reports.export + reports.stats.lists only
        $this->export('gender', $this->params('gender'), $docs)->assertStatus(403);
        $this->export('lists.passed', $this->params('lists.passed', $this->branchA), $docs)->assertOk();
        $this->export('nope', [], $this->hq())->assertStatus(404);
        $this->export('gender', $this->params('gender'), $this->hq(), 'docx')->assertStatus(422);
        $this->closeModule();
        $this->export('gender', $this->params('gender'), $this->hq())->assertStatus(423);
        // 2.18.5: the general manager sees a closed module to prepare it
        $this->assertNotSame(423, $this->export('gender', $this->params('gender'), $this->superAdmin())->getStatusCode());
    }

    public function test_above_the_row_cap_the_export_is_refused_with_a_narrowing_message(): void
    {
        DB::table('report_settings')->where('key', 'export_row_cap')->update(['value' => json_encode(1)]);

        $r = $this->export('lists.general-result', $this->params('lists.general-result', $this->branchA), $this->hq())->assertStatus(422);

        $r->assertJsonPath('code', 'ROW_CAP_EXCEEDED');
        $this->assertSame(0, ReportRun::count(), 'a refused export leaves no run row');
    }

    public function test_a_named_list_export_is_audited_before_the_file(): void
    {
        $this->export('lists.passed', $this->params('lists.passed', $this->branchA), $this->hq())->assertOk();

        $run = ReportRun::where('is_named_list', true)->sole();
        $this->assertSame(['lists.passed', 'xlsx'], [$run->report_code, $run->format]);
        $this->assertNotNull($run->audit_entry_id);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'REPORT_NAMED_LIST_EXPORTED')->count());

        $this->export('gender', $this->params('gender'), $this->hq())->assertOk();
        $this->assertSame(1, ReportRun::where('is_named_list', true)->count(), 'an aggregate report is logged but not as a named list');
        $this->assertSame(2, ReportRun::count());
    }

    public function test_when_the_audit_fails_no_file_is_produced(): void
    {
        $this->mock(AuditLedger::class, fn ($m) => $m->shouldReceive('record')->andThrow(new \App\Exceptions\AuditWriteFailedException('x')));

        $response = $this->export('lists.passed', $this->params('lists.passed', $this->branchA), $this->hq());

        $this->assertNotSame(200, $response->status());
        $this->assertStringNotContainsString('spreadsheetml', (string) $response->headers->get('Content-Type'));
        $this->assertSame(0, ReportRun::count());
    }

    public function test_every_named_report_is_audited_on_export_and_absence_only_with_names(): void
    {
        $this->export('admin.zeros', $this->params('admin.zeros', $this->branchA), $this->hq())->assertOk();
        $this->export('top-students', $this->params('top-students', $this->branchA), $this->hq())->assertOk();
        $this->export('admin.absence', $this->params('admin.absence'), $this->hq())->assertOk();
        $this->export('admin.absence', $this->params('admin.absence', $this->branchA) + ['with_names' => 1], $this->hq())->assertOk();

        $this->assertSame(['admin.absence', 'admin.zeros', 'top-students'], ReportRun::where('is_named_list', true)->orderBy('report_code')->pluck('report_code')->all());
    }
}
