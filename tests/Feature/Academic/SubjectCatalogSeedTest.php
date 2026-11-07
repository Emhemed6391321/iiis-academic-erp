<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicReviewItem;
use App\Models\AcademicYear;
use App\Models\Subject;
use App\Models\SubjectYearName;
use Tests\Support\AcademicTestCase;

/** T046 / FR-014..019 / research R8: official 36 subjects, legacy subjects, rename identity, idempotent seed. */
class SubjectCatalogSeedTest extends AcademicTestCase
{
    private function official(): array
    {
        return Subject::where('kind', 'CURRENT')->orderBy('official_code')->get()->keyBy('official_code')->all();
    }

    public function test_thirty_six_official_subjects_with_codes_1101_to_3112(): void
    {
        $codes = Subject::where('kind', 'CURRENT')->whereNotNull('official_code')->pluck('official_code')->sort()->values()->all();
        $expected = [];
        foreach ([1, 2, 3] as $level) {
            for ($n = 101; $n <= 112; $n++) {
                $expected[] = $level * 1000 + $n;
            }
        }
        $this->assertSame($expected, $codes);
        $this->assertCount(36, $codes);
    }

    public function test_legacy_subjects_have_no_official_code_and_an_internal_code(): void
    {
        $legacy = Subject::where('kind', 'LEGACY')->get();
        $this->assertCount(5, $legacy);
        foreach ($legacy as $s) {
            $this->assertNull($s->official_code);
            $this->assertStringStartsWith('LEG-', $s->internal_code);
        }
        $this->assertNotNull(Subject::where('internal_code', 'LEG-FIQH-MUQARAN')->first());
    }

    public function test_renamed_subjects_keep_their_identity_and_carry_the_old_name(): void
    {
        $quran = Subject::where('official_code', 1101)->firstOrFail();
        $this->assertSame('القرآن الكريم وأحكام التجويد', $quran->default_name);
        $this->assertSame('القرآن الكريم وأحكامه', SubjectYearName::where('subject_id', $quran->id)
            ->where('academic_year_id', AcademicYear::where('code', '2015-2016')->value('id'))->value('name'));

        $usul = Subject::where('official_code', 1105)->firstOrFail();
        $this->assertSame('أصول الفقه وقواعده', SubjectYearName::where('subject_id', $usul->id)
            ->where('academic_year_id', AcademicYear::where('code', '2016-2017')->value('id'))->value('name'));
    }

    public function test_pre_2018_only_subject_is_present_for_its_years_and_absent_later(): void
    {
        $fiqh = Subject::where('internal_code', 'LEG-FIQH-MUQARAN')->firstOrFail();
        $present = fn (string $code) => SubjectYearName::where('subject_id', $fiqh->id)
            ->where('academic_year_id', AcademicYear::where('code', $code)->value('id'))->exists();

        $this->assertTrue($present('2016-2017'));
        $this->assertFalse($present('2020-2021'));
    }

    public function test_seed_assumptions_are_recorded_for_review(): void
    {
        $this->assertNotNull(AcademicReviewItem::where('kind', 'SEED_ASSUMPTION')->where('entity_type', 'subject')->first());
    }

    public function test_second_seed_run_changes_nothing(): void
    {
        $ids = Subject::orderBy('id')->pluck('id')->all();
        $names = SubjectYearName::count();
        $items = AcademicReviewItem::count();

        app(\App\Services\Academic\SubjectCatalogSeeder::class)->run();

        $this->assertSame($ids, Subject::orderBy('id')->pluck('id')->all());
        $this->assertSame($names, SubjectYearName::count());
        $this->assertSame($items, AcademicReviewItem::count());
    }
}
