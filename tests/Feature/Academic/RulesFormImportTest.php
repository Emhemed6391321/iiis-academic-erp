<?php

namespace Tests\Feature\Academic;

use App\Models\RuleSetVersion;
use App\Services\Academic\RuleSetVersionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Shuchkin\SimpleXLSX;
use Shuchkin\SimpleXLSXGen;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsRuleSets;

/** The yearly courses and rules form: template download and all-or-nothing import into the DRAFT. */
class RulesFormImportTest extends AcademicTestCase
{
    use BuildsRuleSets;

    private const BASE = '/api/v1/academic';

    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** @var string[] */
    private array $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function draft(string $year = '2019-2020'): int
    {
        return $this->draftFromFixture($this->yearId($year));
    }

    private function dept(): string
    {
        $name = DB::table('departments')->value('name');
        if ($name === null) {
            DB::table('departments')->insert(['code' => 'T1', 'name' => 'شعبة الاختبار', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            $name = 'شعبة الاختبار';
        }

        return $name;
    }

    /** The downloaded template as rows, with code / department / hours filled where the template leaves them empty. */
    private function filledRows(int $versionId): array
    {
        $res = $this->actingAs($this->director())->get(self::BASE . "/rule-versions/{$versionId}/import-template")->assertOk();
        $path = $this->tempFile($res->getContent());
        $rows = SimpleXLSX::parse($path)->rows(0);
        $dept = $this->dept();
        foreach ($rows as $i => $row) {
            if ($i === 0) {
                continue;
            }
            $rows[$i][2] = $row[2] !== '' ? $row[2] : 'C' . $row[1];
            $rows[$i][4] = $row[4] !== '' ? $row[4] : $dept;
            $rows[$i][5] = $row[5] !== '' ? $row[5] : 2;
        }

        return $rows;
    }

    private function tempFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rf') . '.xlsx';
        file_put_contents($path, $content);
        $this->tmp[] = $path;

        return $path;
    }

    private function upload(int $versionId, array $rows, ?object $as = null)
    {
        $path = $this->tempFile((string) SimpleXLSXGen::fromArray($rows, 'المقررات'));
        $file = new UploadedFile($path, 'form.xlsx', self::XLSX, null, true);

        return $this->actingAs($as ?? $this->director())->post(self::BASE . "/rule-versions/{$versionId}/import", ['file' => $file], ['Accept' => 'application/json']);
    }

    /** Index of the data row of an official subject code and enrollment type ("منتظم" / "انتساب"). */
    private function at(array $rows, int $code, string $type): int
    {
        foreach ($rows as $i => $row) {
            if ($i > 0 && (int) $row[1] === $code && $row[6] === $type) {
                return $i;
            }
        }
        $this->fail("row {$code} {$type} not in the template");
    }

    private function director()
    {
        return $this->userWithRole('hq_studies_exams_office_director');
    }

    private function rule(int $versionId, int $code, string $type): object
    {
        return DB::table('subject_rules as r')->join('subjects as s', 's.id', '=', 'r.subject_id')
            ->where('r.rule_set_version_id', $versionId)->where('s.official_code', $code)->where('r.enrollment_type', $type)->first(['r.*']);
    }

    public function test_template_has_one_row_per_rule_of_the_version(): void
    {
        $id = $this->draft();
        $res = $this->actingAs($this->director())->get(self::BASE . "/rule-versions/{$id}/import-template")->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $res->headers->get('Content-Disposition'));

        $xlsx = SimpleXLSX::parse($this->tempFile($res->getContent()));
        $this->assertSame(['المقررات', 'تعليمات'], array_values($xlsx->sheetNames()));
        $rows = $xlsx->rows(0);
        $this->assertSame('المرحلة', $rows[0][0]);
        $this->assertCount(DB::table('subject_rules')->where('rule_set_version_id', $id)->count(), array_slice($rows, 1));

        $first = $rows[$this->at($rows, 1101, 'منتظم')];
        $this->assertSame(['1', '80', '24', '56', '40'], [(string) $first[0] === '1' ? '1' : $first[0], (string) $first[7], (string) $first[8], (string) $first[9], (string) $first[10]]);
        $this->assertSame('40', (string) $first[11]);
    }

    public function test_import_changes_a_rule_splits_semesters_adds_and_links_a_course_and_keeps_the_version_a_draft(): void
    {
        $id = $this->draft();
        $yearId = $this->yearId('2019-2020');
        $subject1102 = (int) DB::table('subjects')->where('official_code', 1102)->value('id');
        $dept = DB::table('departments')->where('name', $this->dept())->value('id');
        $existing = DB::table('courses')->insertGetId([
            'academic_year_id' => $yearId, 'study_year_id' => DB::table('study_years')->where('level_order', 1)->value('id'),
            'department_id' => $dept, 'semester' => 1, 'code' => 'EXIST1', 'name' => 'اسم قديم', 'credit_hours' => 1, 'weekly_hours' => 1,
            'assessment_system' => 'SEMESTER_SYSTEM', 'max_score' => 40, 'pass_min_score' => 20, 'pass_grade' => 20, 'second_round_max' => 20,
            'subject_id' => $subject1102, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // a rule that is missing from the version: the form adds it from a reference rule of its level and enrollment type
        DB::table('subject_rules')->where('rule_set_version_id', $id)->whereIn('subject_id', DB::table('subjects')->where('official_code', 3101)->pluck('id'))
            ->where('enrollment_type', 'INTISAB')->delete();

        $rows = $this->filledRows($id);
        $this->assertSame('EXIST1', $rows[$this->at($rows, 1102, 'منتظم')][2]);
        $a = $this->at($rows, 1101, 'منتظم');
        $rows[$a][8] = 32;
        $rows[$a][9] = 48;
        $rows[$a][10] = 41;
        $rows[$a][11] = 50;
        $rows[$this->at($rows, 1102, 'منتظم')][3] = 'اسم جديد لا يُحفظ';
        $rows[] = [3, 3101, 'C3101', 'مقرر', $this->dept(), 2, 'انتساب', 80, 0, 80, 40, '', '', '', 'لا'];

        $before = $this->rule($id, 1101, 'REGULAR');
        $coursesBefore = DB::table('courses')->count();
        $res = $this->upload($id, $rows)->assertOk()->assertJsonPath('success', true)->assertJsonPath('message', 'تم الاستيراد. راجع القواعد ثم انشرها.');
        $this->assertSame(1, $res->json('data.rules_saved') >= 2 ? 1 : 0);
        $this->assertGreaterThan(0, $res->json('data.courses_added'));

        $rule = $this->rule($id, 1101, 'REGULAR');
        $this->assertEquals([32, 48, 41], [(float) $rule->max_coursework, (float) $rule->max_exam, (float) $rule->min_mark]);
        $this->assertSame('PERCENT', $rule->exam_min_mode);
        $this->assertSame(5000, (int) $rule->exam_min_percent_bp);
        $this->assertSame($before->row_version + 1, (int) $rule->row_version);
        $terms = json_decode($rule->terms, true);
        $this->assertSame(['S1', 'S2'], array_column($terms, 'key'));
        $this->assertEquals([16, 16], array_column($terms, 'max_coursework'));
        $this->assertEquals([24, 24], array_column($terms, 'max_exam'));

        // the new rule came from the PERIODS reference of level 3
        $new = $this->rule($id, 3101, 'INTISAB');
        $this->assertNotNull($new);
        $this->assertSame('PERIODS', $new->term_scheme);
        $final = collect(json_decode($new->terms, true))->firstWhere('key', 'FINAL');
        $this->assertEquals(80, $final['max_exam']);

        // a missing course is created for the year and linked; the existing one is untouched
        $created = DB::table('courses')->where('code', 'C1101')->first();
        $this->assertNotNull($created);
        $this->assertSame($yearId, (int) $created->academic_year_id);
        $this->assertSame((int) DB::table('subjects')->where('official_code', 1101)->value('id'), (int) $created->subject_id);
        $this->assertSame('اسم قديم', DB::table('courses')->where('id', $existing)->value('name'));
        $this->assertSame(0, DB::table('courses')->where('code', 'EXIST1')->count() - 1);
        $this->assertGreaterThan($coursesBefore, DB::table('courses')->count());

        $audit = DB::table('system_audit_trails')->where('event_type', 'RULES_FORM_IMPORTED')->first();
        $this->assertNotNull($audit);
        $payload = json_decode($audit->payload, true);
        $this->assertSame('form.xlsx', $payload['file_name']);
        $this->assertSame(64, strlen($payload['sha256']));
        $this->assertSame($res->json('data.rules_saved'), $payload['rules_saved']);
        $this->assertSame(RuleSetVersion::DRAFT, RuleSetVersion::find($id)->status);
    }

    public function test_a_wrong_row_saves_nothing_and_reports_its_row_number(): void
    {
        $id = $this->draft();
        $rows = $this->filledRows($id);
        $good = $this->at($rows, 1101, 'منتظم');
        $bad = $this->at($rows, 1102, 'منتظم');
        $rows[$good][10] = 45;
        $rows[$bad][9] = 50; // coursework + exam no longer equal the maximum
        $before = DB::table('subject_rules')->where('rule_set_version_id', $id)->orderBy('id')->get()->toArray();
        $coursesBefore = DB::table('courses')->count();

        $res = $this->upload($id, $rows)->assertStatus(422)
            ->assertJsonPath('success', false)->assertJsonPath('message', 'لم يُحفظ شيء. صحّح الأخطاء ثم أعد الرفع.');
        $this->assertSame([$bad + 1], array_column($res->json('errors'), 'row'));
        $this->assertSame($coursesBefore, DB::table('courses')->count());
        $this->assertEquals($before, DB::table('subject_rules')->where('rule_set_version_id', $id)->orderBy('id')->get()->toArray());
        $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'RULES_FORM_IMPORTED')->count());
    }

    public function test_a_text_file_named_xlsx_is_refused_by_content(): void
    {
        $id = $this->draft();
        $path = $this->tempFile('هذا نص عادي وليس ملف إكسل');
        $file = new UploadedFile($path, 'form.xlsx', self::XLSX, null, true);
        $this->actingAs($this->director())->post(self::BASE . "/rule-versions/{$id}/import", ['file' => $file], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_a_workbook_with_more_than_2000_rows_is_refused(): void
    {
        $id = $this->draft();
        $rows = $this->filledRows($id);
        for ($i = 0; $i < 2001; $i++) {
            $rows[] = [9, 1101, 'X' . $i, 'مقرر', $this->dept(), 1, 'منتظم', 80, 0, 80, 40, '', '', '', 'لا'];
        }
        $this->upload($id, $rows)->assertStatus(422)->assertJsonPath('code', 'FORM_TOO_LARGE');
    }

    public function test_a_published_version_is_refused(): void
    {
        $id = $this->draft();
        $rows = $this->filledRows($id);
        $this->actingAs($this->superAdmin());
        app(RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($id));

        $this->upload($id, $rows)->assertStatus(409)->assertJsonPath('code', 'VERSION_NOT_EDITABLE');
    }

    public function test_a_closed_year_is_refused(): void
    {
        $id = $this->draft();
        $rows = $this->filledRows($id);
        DB::table('academic_years')->where('id', $this->yearId('2019-2020'))->update(['is_locked' => true, 'is_historical' => false]);

        $this->upload($id, $rows)->assertStatus(422)->assertJsonPath('code', 'YEAR_CLOSED');
        $this->assertSame(0, DB::table('courses')->where('code', 'C1101')->count());
    }

    public function test_a_branch_user_is_refused(): void
    {
        $id = $this->draft();
        $rows = $this->filledRows($id);
        $branch = $this->userWithRole('branch_manager', $this->branchA);

        $this->upload($id, $rows, $branch)->assertForbidden();
        $this->actingAs($branch)->get(self::BASE . "/rule-versions/{$id}/import-template")->assertForbidden();
        $this->assertSame(0, DB::table('courses')->where('code', 'C1101')->count());
    }

    public function test_intisab_with_coursework_is_refused(): void
    {
        $id = $this->draft();
        $rows = $this->filledRows($id);
        $i = $this->at($rows, 1101, 'انتساب');
        $rows[$i][8] = 10;
        $rows[$i][9] = 70;

        $res = $this->upload($id, $rows)->assertStatus(422);
        $this->assertSame([$i + 1], array_column($res->json('errors'), 'row'));
        $this->assertStringContainsString('الانتساب', $res->json('errors.0.message'));
    }

    public function test_coursework_plus_exam_must_equal_the_maximum(): void
    {
        $id = $this->draft();
        $rows = $this->filledRows($id);
        $i = $this->at($rows, 1101, 'منتظم');
        $rows[$i][7] = 90;

        $res = $this->upload($id, $rows)->assertStatus(422);
        $this->assertSame([$i + 1], array_column($res->json('errors'), 'row'));
    }

    public function test_an_odd_split_on_a_two_semester_course_is_refused(): void
    {
        $id = $this->draft();
        $rows = $this->filledRows($id);
        $i = $this->at($rows, 1101, 'منتظم');
        $rows[$i][8] = 25;
        $rows[$i][9] = 55;

        $res = $this->upload($id, $rows)->assertStatus(422);
        $this->assertSame([$i + 1], array_column($res->json('errors'), 'row'));
        $this->assertStringContainsString('القسمة على 2', $res->json('errors.0.message'));
        $this->assertSame(24.0, (float) $this->rule($id, 1101, 'REGULAR')->max_coursework);
    }
}
