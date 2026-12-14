<?php

namespace Tests\Feature\Documents;

use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\StudentEnrollment;
use App\Services\Academic\RuleSetResolver;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Marks\BuildsSheets;
use Tests\Feature\Marks\MarksTestCase;

/** 2.23.0: the public first-semester / first-period card, academic number plus national id, approved sheets only. */
class PublicTermCardLookupTest extends MarksTestCase
{
    use BuildsSheets;

    private const NOT_FOUND = 'لا توجد بطاقة لهذه البيانات. تحقق من رقم القيد والرقم الوطني.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->readyMarks([]);
        foreach (['S1_COURSEWORK', 'S1_EXAM'] as $period) {
            $this->openPeriod($period);
        }
        FeatureSwitch::set('term_cards_lookup', true);
        RateLimiter::clear('results-lookup|127.0.0.1');
        RateLimiter::clear('results-lookup-global');
    }

    /** @return array{0: StudentEnrollment, 1: string, 2: string, 3: array<string, array<string, MarkSheet>>} enrollment, academic number, national id, sheets */
    private function student(float $share = 0.8): array
    {
        $e = $this->enrollmentFor($this->branchA);
        DB::table('students')->where('id', $e->student_id)->update(['academic_number' => '1260077', 'national_id' => '119990000077']);
        $manager = $this->branchUser('branch_manager');
        $sheets = [];
        foreach (app(RuleSetResolver::class)->effectiveFor($this->yearId)->subjectRules(1, 'REGULAR') as $rule) {
            foreach (['coursework' => 'S1_COURSEWORK', 'exam' => 'S1_EXAM'] as $field => $period) {
                if (! $rule->hasCell('S1', $field)) {
                    continue;
                }
                $sheet = $this->sheetFor($manager, $this->sheetPayload($period, 1, (int) $rule->officialCode));
                $max = (float) DB::table('marks')->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $e->id)->value('max_value');
                DB::table('marks')->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $e->id)->update(['raw_value' => round($max * $share, 2), 'entry_status' => Mark::VALUE]);
                DB::table('mark_sheets')->where('id', $sheet->id)->update(['status' => MarkSheet::STATUS_BRANCH_APPROVED, 'requires_central' => false]);
                $sheets[$rule->name][$period] = $sheet;
            }
        }

        return [$e, '1260077', '119990000077', $sheets];
    }

    private function lookup(string $number, string $id)
    {
        \Illuminate\Support\Facades\Auth::forgetGuards(); // the public is anonymous; the base class logged in the general manager
        return $this->post('/term-card-lookup', ['academic_number' => $number, 'identity' => $id]);
    }

    public function test_the_switch_is_closed_by_default(): void
    {
        FeatureSwitch::set('term_cards_lookup', false);
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->get('/term-card-lookup')->assertNotFound();
        $this->lookup('1', '1')->assertNotFound();
        $this->actingAs($this->superAdmin())->get('/term-card-lookup')->assertOk(); // the general manager sees a closed module to prepare it
    }

    public function test_the_card_shows_every_subject_with_its_grade_and_no_verdict(): void
    {
        [, $number, $id, $sheets] = $this->student();

        $html = $this->lookup($number, $id)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->getContent();

        $this->assertStringContainsString('الفصل الدراسي الأول', $html);
        foreach (array_keys($sheets) as $subject) {
            $this->assertStringContainsString($subject, $html);
        }
        $this->assertStringContainsString('أعمال الفصل', $html);
        $this->assertStringNotContainsString('راسب', $html);
        $this->assertStringNotContainsString(self::NOT_FOUND, $html);
    }

    public function test_the_academic_number_alone_or_a_wrong_id_shows_nothing(): void
    {
        [, $number] = $this->student();

        foreach ([[$number, ''], [$number, '119990000078'], ['9999999', '119990000077']] as [$n, $i]) {
            $html = $this->lookup($n, $i)->assertOk()->getContent();
            $this->assertStringContainsString(self::NOT_FOUND, $html);
            $this->assertStringNotContainsString('أعمال الفصل', $html);
        }
    }

    public function test_a_sheet_not_approved_yet_hides_the_whole_card(): void
    {
        [, $number, $id, $sheets] = $this->student();
        DB::table('mark_sheets')->where('id', reset($sheets)['S1_EXAM']->id)->update(['status' => MarkSheet::STATUS_DRAFT]);

        $html = $this->lookup($number, $id)->assertOk()->getContent();

        $this->assertStringContainsString('لم تكتمل بعد', $html);
        $this->assertStringNotContainsString('أعمال الفصل', $html);
    }

    public function test_arabic_indic_digits_are_accepted(): void
    {
        [, , $id] = $this->student();

        $this->lookup('١٢٦٠٠٧٧', $id)->assertOk()->assertSee('أعمال الفصل');
    }
}
