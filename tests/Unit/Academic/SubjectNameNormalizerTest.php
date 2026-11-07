<?php

namespace Tests\Unit\Academic;

use App\Services\Academic\SubjectNameNormalizer;
use PHPUnit\Framework\TestCase;

/** T046/T047 (pure part) / research R8: Arabic name normalisation for course-to-subject matching. */
class SubjectNameNormalizerTest extends TestCase
{
    public function test_alef_hamza_forms_tashkeel_and_tatweel_are_folded(): void
    {
        $this->assertSame(
            SubjectNameNormalizer::normalize('أصول الفقه'),
            SubjectNameNormalizer::normalize('اصُول الفِقـــه'),
        );
        $this->assertSame(
            SubjectNameNormalizer::normalize('إسلامية'),
            SubjectNameNormalizer::normalize('اسلامية'),
        );
    }

    public function test_taa_marbuta_and_alef_maksura_are_folded_and_spacing_collapses(): void
    {
        $this->assertSame(SubjectNameNormalizer::normalize('الدعوة'), SubjectNameNormalizer::normalize('  الدعوه '));
        $this->assertSame(SubjectNameNormalizer::normalize('الهدى'), SubjectNameNormalizer::normalize('الهدي'));
    }

    public function test_different_subjects_stay_different(): void
    {
        $this->assertNotSame(
            SubjectNameNormalizer::normalize('الدراسات اللغوية'),
            SubjectNameNormalizer::normalize('الدراسات الأدبية'),
        );
    }
}
