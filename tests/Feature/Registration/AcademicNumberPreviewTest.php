<?php

namespace Tests\Feature\Registration;

use App\Models\AcademicYear;

/** Staging QA 2026-11-09: the form previewed a fixed 126 while the real numbers followed the active year's code. */
class AcademicNumberPreviewTest extends RegistrationTestCase
{
    public function test_the_form_previews_the_digits_the_generator_uses(): void
    {
        AcademicYear::where('is_current', true)->update(['code' => '2027-2026']);

        $this->actingAs($this->gm)->get('/')->assertSee('27XXXX', false)->assertSee('1270001', false);
    }
}
