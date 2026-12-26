<?php

namespace Tests\Feature\Reports;

use App\Models\Department;
use App\Models\ReportRun;
use App\Models\Results\ResultRelease;
use App\Models\User;
use App\Services\Reports\ReportRegistry;
use App\Services\Reports\SectionReportScope;
use Illuminate\Support\Facades\DB;
use Shuchkin\SimpleXLSX;

/** Owner decision 2026-11-12: a user assigned to sections sees only their students in reports; whole-branch reports are refused. */
class SectionScopeReportsTest extends ReportsTestCase
{
    private const OWN = ['ليث', 'نور'];

    private const FOREIGN = ['مروان', 'هدى', 'سالم', 'رامي'];

    private const NAMED = ['lists.passed', 'lists.failed', 'lists.general-result', 'lists.branch-marks', 'top-students', 'admin.zeros', 'admin.outliers', 'admin.struggling', 'admin.absence', 'admin.dropout-risk'];

    private Department $secA;

    private Department $secB;

    private User $restricted;

    /** @var array<int, int> */
    private array $sheets = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->secA = Department::create(['name' => 'شعبة أ', 'code' => 'SA']);
        $this->secB = Department::create(['name' => 'شعبة ب', 'code' => 'SB']);
        [$s1, $s2] = $this->subjectIds(2);
        $sheet = $this->sheet($s1);
        $people = [['ليث', $this->secA->id, 'FAILED'], ['مروان', $this->secB->id, 'FAILED'], ['سالم', null, 'FAILED'],
            ['نور', $this->secA->id, 'PASSED'], ['هدى', $this->secB->id, 'PASSED'], ['رامي', null, 'PASSED']];
        foreach ($people as $i => [$name, $dept, $stat]) {
            $e = $this->makeResult($this->branchA, ['name' => $name, 'stat' => $stat, 'pct' => 80 - $i, 'subjects' => [$s1 => $stat === 'FAILED' ? 'FAIL' : 'PASS', $s2 => $stat === 'FAILED' ? 'FAIL' : 'PASS']]);
            DB::table('student_enrollments')->where('id', $e->id)->update(['department_id' => $dept]);
            foreach ([[$sheet, 'VALUE', 0], [$this->sheet($s2), 'ABSENT_UNEXCUSED', null]] as [$sh, $status, $raw]) {
                DB::table('marks')->insert([
                    'mark_sheet_id' => $sh, 'enrollment_id' => $e->id, 'branch_id' => $this->branchA->id, 'raw_value' => $raw, 'entry_status' => $status,
                    'max_value' => 100, 'is_required' => true, 'roster_state' => 'ACTIVE', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->rebuildAll();
        $this->restricted = $this->userWithRole('branch_manager', $this->branchA);
        DB::table('user_sections')->insert(['user_id' => $this->restricted->id, 'department_id' => $this->secA->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function sheet(int $subject): int
    {
        return $this->sheets[$subject] ??= DB::table('mark_sheets')->insertGetId([
            'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId, 'study_level_id' => $this->level(1)->id, 'subject_id' => $subject,
            'period_key' => 'S1_EXAM', 'round' => 'FIRST', 'component' => 'EXAM', 'status' => 'branch_approved', 'requires_central' => false, 'version' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function path(string $code): string
    {
        return match ($code) {
            'lists.passed' => 'lists/passed', 'lists.failed' => 'lists/failed', 'lists.general-result' => 'lists/general-result', 'lists.branch-marks' => 'lists/branch-marks',
            'lists.suspended' => 'lists/suspended', 'lists.exceptional-year' => 'lists/exceptional-year', 'lists.failed-subjects' => 'lists/failed-subjects', 'lists.exhausted-years' => 'lists/exhausted-years',
            default => str_starts_with($code, 'admin.') ? 'admin/' . substr($code, 6) : $code,
        };
    }

    /** @return array<string, mixed> */
    private function q(string $code, array $extra = []): array
    {
        $q = ['academic_year_id' => $this->yearId, 'branch_id' => $this->branchA->id];
        if ($code === 'lists.branch-marks') {
            $q['study_level_id'] = $this->level(1)->id;
        }
        if ($code === 'admin.absence') {
            $q['with_names'] = 1;
        }
        if ($code === 'admin.struggling') {
            $q['min_failed'] = 1;
        }

        return $extra + $q;
    }

    private function screen(string $code, User $u, array $extra = [])
    {
        return $this->actingAs($u)->getJson('/api/v1/reports/' . $this->path($code) . '?' . http_build_query($this->q($code, $extra)));
    }

    private function exportText(string $code, string $format): string
    {
        $r = $this->actingAs($this->restricted)->get('/api/v1/reports/' . $code . '/export?' . http_build_query($this->q($code) + ['format' => $format]))->assertOk();
        if ($format === 'print') {
            return $r->getContent();
        }
        $path = tempnam(sys_get_temp_dir(), 'rep') . '.xlsx';
        file_put_contents($path, $r->getContent());
        $rows = SimpleXLSX::parse($path)->rows();
        @unlink($path);

        return json_encode($rows, JSON_UNESCAPED_UNICODE);
    }

    private function assertOnlyOwn(string $text, string $code, bool $needOwn = true): void
    {
        foreach (self::FOREIGN as $n) {
            $this->assertStringNotContainsString($n, $text, "$code leaks $n");
        }
        if ($needOwn) {
            $this->assertTrue(str_contains($text, 'ليث') || str_contains($text, 'نور'), "$code shows own students");
        }
    }

    public function test_unrestricted_branch_user_is_unchanged(): void
    {
        $plain = $this->userWithRole('branch_manager', $this->branchA);
        $listed = array_column(app(ReportRegistry::class)->catalogFor($plain), 'code');
        foreach (array_keys(app(ReportRegistry::class)->all()) as $code) {
            $def = app(ReportRegistry::class)->find($code);
            if ($def['central_only'] || ! $plain->hasPermission($def['permission'])) {
                continue;
            }
            $this->assertContains($code, $listed, $code);
            $r = $this->screen($code, $plain);
            $this->assertContains($r->status(), [200, 422], $code . ' ' . $r->getContent());
            $this->assertStringNotContainsString(SectionReportScope::NOTE, $r->getContent(), $code);
        }
        $json = json_encode($this->screen('lists.failed', $plain)->assertOk()->json('data.rows'), JSON_UNESCAPED_UNICODE);
        foreach (['ليث', 'مروان', 'سالم'] as $n) {
            $this->assertStringContainsString($n, $json);
        }
        $this->assertContains('gender', $listed);
    }

    public function test_named_reports_show_only_own_section_and_carry_the_note(): void
    {
        foreach (self::NAMED as $code) {
            $r = $this->screen($code, $this->restricted);
            $this->assertSame(200, $r->status(), "$code " . $r->getContent());
            $data = $r->json('data');
            $this->assertContains(SectionReportScope::NOTE, $data['meta']['notes'], $code);
            $this->assertOnlyOwn(json_encode($data['rows'], JSON_UNESCAPED_UNICODE), $code, $code !== 'admin.outliers');
            $this->assertSame(count($data['rows']), $data['totals']['count'], "$code totals follow the rows");
            if ($data['pagination'] !== null) {
                $this->assertSame(count($data['rows']), $data['pagination']['total'], "$code pagination follows the rows");
            }
        }
    }

    public function test_top_students_rank_is_within_own_sections(): void
    {
        $rows = $this->screen('top-students', $this->restricted)->assertOk()->json('data.rows');
        $this->assertCount(1, $rows);
        $this->assertSame(1, $rows[0]['rank']);
    }

    public function test_export_and_print_match_the_screen_and_the_audit_is_written(): void
    {
        foreach (['lists.failed', 'lists.passed', 'admin.zeros', 'admin.absence', 'lists.branch-marks', 'top-students'] as $code) {
            $screen = $this->screen($code, $this->restricted)->assertOk()->json('data');
            $before = ReportRun::query()->where('report_code', $code)->where('is_named_list', true)->count();
            foreach (['print', 'xlsx'] as $format) {
                $text = $this->exportText($code, $format);
                $this->assertOnlyOwn($text, "$code $format");
                $this->assertStringContainsString($format === 'print' ? SectionReportScope::NOTE : 'شعبك', $text, "$code $format note");
            }
            $this->assertSame($before + 2, ReportRun::query()->where('report_code', $code)->where('is_named_list', true)->count(), "$code audit");
            $run = ReportRun::query()->where('report_code', $code)->latest('id')->first();
            $this->assertSame(count($screen['rows']), (int) $run->row_count, "$code export row count equals the screen");
        }
    }

    public function test_aggregate_reports_are_refused_and_not_listed(): void
    {
        $listed = array_column(app(ReportRegistry::class)->catalogFor($this->restricted), 'code');
        foreach (['gender', 'subjects', 'grade-bands', 'admin.completion', 'admin.student-counts', 'periodic'] as $code) {
            $this->assertNotContains($code, $listed, $code);
            $r = $this->screen($code, $this->restricted);
            $r->assertStatus(403);
            $this->assertSame(SectionReportScope::REFUSED, $r->json('message'), $code);
            $this->actingAs($this->restricted)->get('/api/v1/reports/' . $code . '/export?' . http_build_query($this->q($code) + ['format' => 'xlsx']))->assertStatus(403);
        }
        $this->screen('admin.absence', $this->restricted, ['with_names' => 0])->assertStatus(403);
        foreach (self::NAMED as $code) {
            $this->assertContains($code, $listed, $code);
        }
    }

    public function test_hq_is_unaffected_even_with_section_rows(): void
    {
        $hq = $this->hq();
        DB::table('user_sections')->insert(['user_id' => $hq->id, 'department_id' => $this->secA->id, 'created_at' => now(), 'updated_at' => now()]);
        $data = $this->screen('lists.failed', $hq)->assertOk()->json('data');
        $this->assertCount(3, $data['rows']);
        $this->assertNotContains(SectionReportScope::NOTE, $data['meta']['notes']);
        $this->screen('gender', $hq)->assertOk();
    }
}
