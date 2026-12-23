<?php

namespace Tests\Feature\Results;

use App\Models\Student;
use App\Services\Results\ResultComputationService;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;

/**
 * The year-end results sheets (term-marks sheet=YEAR and YEAR2): the students of the branch level grouped by the centrally approved
 * result of the round, each subject split into its columns, the round statistics and the four signatures.
 */
class YearEndSheetTest extends ResultsTestCase
{
    use BuildsAppeals;
    use BuildsRounds;

    private function sheet(string $sheet, int $levelId): string
    {
        FeatureSwitch::set('official_documents', true);
        $url = '/api/v1/documents/sheets/term-marks?' . http_build_query([
            'sheet' => $sheet, 'year' => $this->yearId, 'level' => $levelId, 'branch_id' => $this->branchA->id,
        ]);

        return $this->actingAs($this->superAdmin())->get($url)->assertOk()->getContent();
    }

    private function number($enrollment): string
    {
        return (string) Student::withoutGlobalScopes()->find($enrollment->student_id)->academic_number;
    }

    public function test_the_first_round_sheet_groups_the_students_by_result_with_the_statistics_and_the_signatures(): void
    {
        $s = $this->announcedWorld();

        $html = $this->sheet('YEAR', $s['pass']->study_year_id);

        $this->assertStringContainsString('الكشف النهائي للعام الدراسي - الدور الأول', $html);
        $this->assertStringContainsString('أولاً: الناجحون', $html);
        $this->assertStringContainsString('طلاب الدور الثاني', $html);
        $this->assertStringContainsString('مقررات الدور الثاني:', $html);
        foreach (['pass', 'fail1'] as $key) {
            $this->assertStringContainsString('(' . $this->number($s[$key]) . ')', $html);
        }
        $this->assertStringContainsString('>ناجح<', $html);
        $this->assertStringContainsString('sub-total fail', $html, 'a failed subject is marked');
        // 2.30.0: three lines a student, no total for a failed subject, and the second round before those who failed
        $students = substr_count($html, 'data-row="student"');
        $this->assertGreaterThanOrEqual(2, $students);
        foreach (['الأعمال', 'الامتحان', 'المجموع'] as $line) {
            $this->assertSame($students, substr_count($html, '<td class="part-name">' . $line . '</td>'), $line);
        }
        $this->assertMatchesRegularExpression('/<td class="num [^"]*sub-total fail"[^>]*><\/td>/', $html);
        $this->assertDoesNotMatchRegularExpression('/<td class="num [^"]*sub-total fail"[^>]*>[^<]/', $html);
        preg_match_all('/class="band band-(\w+)"/', $html, $bands);
        $order = ['passed', 'second', 'special', 'supplementary', 'failed', 'absent', 'pending'];
        $this->assertSame(array_values(array_intersect($order, $bands[1])), array_values(array_unique($bands[1])));
        $this->assertStringContainsString('الإحصائية العامة للدور الأول', $html);
        foreach (['مدير مكتب الدراسة والامتحانات', 'المدير العام'] as $title) {
            $this->assertStringContainsString($title, $html);
        }
        $this->assertStringNotContainsString('لم تُعتمد نتيجتهم بعد', $html, 'every student has an approved result');
        $this->assertSame(1, DB::table('system_audit_trails')->where('entity_id', 'like', 'term_marks:YEAR:%')->count());
    }

    public function test_the_second_round_sheet_lists_only_the_students_sent_to_it_with_their_second_round_result(): void
    {
        $this->publishBothYears();
        $this->openResultsModule();
        $s = $this->firstRound($this->branchA, ['fail' => 'fail1', 'pass' => 'pass']);
        $this->announce($this->branchA, $this->yearId);
        $this->confirmAll($this->branchA);
        $this->roundMark($this->branchA, $s['fail'], 1101, $this->examMax(1101, $this->yearId) * 0.8);
        app(ResultComputationService::class)->computeBranch($this->branchA->id, $this->yearId, 'SECOND');
        $this->announce($this->branchA, $this->yearId, 'SECOND');

        $html = $this->sheet('YEAR2', $s['fail']->study_year_id);

        $this->assertStringContainsString('الكشف النهائي للعام الدراسي - الدور الثاني', $html);
        $this->assertStringContainsString('(' . $this->number($s['fail']) . ')', $html);
        $this->assertStringNotContainsString('(' . $this->number($s['pass']) . ')', $html, 'a student who passed the first round is not on it');
        $this->assertStringContainsString('أولاً: الناجحون', $html);
        $this->assertStringContainsString('resit', $html, 'the second-round exam is marked');
        // 2.30.0: the first round, then the second, then the total, for every student
        $students = substr_count($html, 'data-row="student"');
        foreach (['الدور الأول', 'الدور الثاني', 'المجموع'] as $line) {
            $this->assertSame($students, substr_count($html, '<td class="part-name">' . $line . '</td>'), $line);
        }
        $this->assertSame(1, preg_match_all('/<td class="num [^"]*resit"[^>]*>[\d.]+<\/td>/', $html), 'the one subject sat again, in its own line');
        $this->assertStringContainsString('الإحصائية العامة للدور الثاني', $html);
    }
}
