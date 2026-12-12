<?php

namespace Tests\Feature\Results;

use App\Models\Branch;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Models\Results\SubjectResult;
use App\Models\StudentEnrollment;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/** The public «الاستعلام عن النتيجة» page: seat number plus national id, announced results only. */
class PublicResultLookupTest extends ResultsTestCase
{
    private const MESSAGE = 'لا توجد نتيجة معلنة لهذه البيانات. تحقق من رقم الجلوس والرقم الوطني.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->publishBothYears();
        FeatureSwitch::set('results_lookup', true);
        RateLimiter::clear('results-lookup|127.0.0.1');
        RateLimiter::clear('results-lookup-global');
    }

    private function seeded(string $seat = '501', string $state = 'ANNOUNCED', ?Branch $branch = null, string $round = 'FIRST'): StudentEnrollment
    {
        $branch ??= $this->branchA;
        $e = $this->enrollIn($this->yearId, $branch);
        DB::table('student_enrollments')->where('id', $e->id)->update(['seat_number' => $seat]);
        EnrollmentResult::factory()->outcome('PROMOTED')->round($round)->create([
            'enrollment_id' => $e->id, 'branch_id' => $branch->id, 'academic_year_id' => $this->yearId, 'percentage' => 77.5,
        ]);
        SubjectResult::factory()->create([
            'enrollment_id' => $e->id, 'branch_id' => $branch->id, 'subject_id' => \App\Models\Subject::query()->value('id'), 'round' => $round,
            'detail' => ['name' => 'مادة اختبار', 'max' => 10000, 'mark' => 7750],
        ]);
        $this->release($branch, $state, $round);

        return $e->fresh();
    }

    private function release(Branch $branch, string $state, string $round = 'FIRST'): void
    {
        ResultRelease::withoutGlobalScopes()->updateOrCreate(
            ['branch_id' => $branch->id, 'academic_year_id' => $this->yearId, 'round' => $round],
            ['state' => $state, 'announced_at' => $state === 'ANNOUNCED' ? now() : null, 'appeal_deadline_at' => $state === 'ANNOUNCED' ? now()->addDays(3) : null],
        );
    }

    private function lookup(string $seat, string $id)
    {
        return $this->post('/results-lookup', ['seat_number' => $seat, 'identity' => $id]);
    }

    public function test_closed_switch_returns_404_for_get_and_post(): void
    {
        FeatureSwitch::set('results_lookup', false);
        // the public is anonymous; the base class logged in the general manager to build the data
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->get('/results-lookup')->assertNotFound();
        $this->lookup('501', '1')->assertNotFound();

        // 2.18.5: the general manager sees a closed module to prepare it
        $this->actingAs($this->superAdmin())->get('/results-lookup')->assertOk();
    }

    public function test_announced_result_is_shown_without_the_national_id(): void
    {
        $e = $this->seeded();
        $nid = $e->student->national_id;
        DB::table('students')->where('id', $e->student_id)->update(['family_name' => 'الاختبار']);
        $e = $e->fresh();

        $r = $this->lookup('501', $nid)->assertOk()->assertSee($e->student->full_name)->assertSee('مادة اختبار')->assertSee('ناجح');
        $this->assertStringNotContainsString($nid, $r->getContent());
        $r->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
    }

    public function test_unannounced_result_gives_the_generic_message(): void
    {
        $e = $this->seeded('502', 'CENTRAL_APPROVED');
        $this->lookup('502', $e->student->national_id)->assertOk()->assertSee(self::MESSAGE)->assertDontSee('مادة اختبار');
    }

    public function test_wrong_id_and_unknown_seat_give_the_same_message(): void
    {
        $e = $this->seeded('503');
        $wrong = $this->lookup('503', '999')->assertSee(self::MESSAGE)->getContent();
        $unknown = $this->lookup('99999', $e->student->national_id)->assertSee(self::MESSAGE)->getContent();
        $strip = fn ($h) => preg_replace('/name="_token" value="[^"]*"|value="[^"]*"/', '', $h);
        $this->assertSame($strip($wrong), $strip($unknown));
    }

    public function test_passport_number_is_accepted(): void
    {
        $e = $this->seeded('504');
        DB::table('students')->where('id', $e->student_id)->update(['passport_number' => 'P1234567']);
        $this->lookup('504', 'P1234567')->assertSee('مادة اختبار');
    }

    public function test_arabic_indic_digits_are_accepted(): void
    {
        $e = $this->seeded('505');
        DB::table('students')->where('id', $e->student_id)->update(['national_id' => '119900112233']);
        $this->lookup(' ٥٠٥ ', '١١٩٩٠٠١١٢٢٣٣')->assertSee('مادة اختبار');
    }

    public function test_voided_enrollment_never_shows(): void
    {
        $e = $this->seeded('506');
        DB::table('student_enrollments')->where('id', $e->id)->update(['voided_at' => now()]);
        $this->lookup('506', $e->student->national_id)->assertSee(self::MESSAGE)->assertDontSee('مادة اختبار');
    }

    public function test_second_round_is_preferred_when_announced(): void
    {
        $e = $this->seeded('507');
        EnrollmentResult::factory()->outcome('PROMOTED')->round('SECOND')->create([
            'enrollment_id' => $e->id, 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId,
        ]);
        $this->release($this->branchA, 'ANNOUNCED', 'SECOND');
        $this->lookup('507', $e->student->national_id)->assertSee('الدور الثاني');
    }

    public function test_same_seat_in_two_branches_resolves_by_national_id(): void
    {
        $a = $this->seeded('600', 'ANNOUNCED', $this->branchA);
        $b = $this->seeded('600', 'ANNOUNCED', $this->branchB);
        $this->lookup('600', $b->student->national_id)->assertSee($b->student->full_name)->assertDontSee($a->student->full_name);
    }

    public function test_throttle_returns_429_after_the_limit(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->lookup('1', '1')->assertOk();
        }
        $this->lookup('1', '1')->assertStatus(429);
    }
}
