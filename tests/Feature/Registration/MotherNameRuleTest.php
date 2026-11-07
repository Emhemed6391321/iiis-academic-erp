<?php

namespace Tests\Feature\Registration;

use App\Services\AdminSettingsService;
use App\Services\Registration\RegistrationRequirementsRepository;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Registration\Concerns\BuildsRegistrationPayload;

/**
 * R-2 (client decision, docs/studies-exams/INTEGRATION.md section 12): the mother's name stays MANDATORY, but the
 * three-word rule is removed everywhere (server validation, requirements defaults and settings, wizard JS, copy).
 * Before this decision these tests asserted that "فاطمة محمد" was refused; they now assert the decided behaviour.
 */
class MotherNameRuleTest extends RegistrationTestCase
{
    use BuildsRegistrationPayload;

    private function submit(array $payload)
    {
        return $this->actingAs($this->managerA)->postJson('/api/v1/students', $payload);
    }

    #[Test]
    public function a_one_word_mother_name_is_accepted_r2(): void
    {
        // R-2: the three-word rule is gone; a single word is a valid mother's name.
        $this->submit($this->registrationPayload(['mother_name' => 'فاطمة'], $this->branchA->id))->assertCreated();
    }

    #[Test]
    public function the_mother_name_is_still_mandatory_r2(): void
    {
        // R-2: "keep it mandatory" - an empty value is still refused, on step 1.
        $this->submit($this->registrationPayload(['mother_name' => ''], $this->branchA->id))
            ->assertStatus(422)->assertJsonValidationErrors(['mother_name'])
            ->assertJsonStructure(['errors_by_step' => ['1']]);
    }

    #[Test]
    public function the_default_requirements_carry_no_word_count_rule_r2(): void
    {
        $mother = collect(RegistrationRequirementsRepository::defaults()['fields'])->firstWhere('key', 'mother_name');

        $this->assertTrue($mother['required'], 'R-2: still mandatory.');
        $this->assertArrayNotHasKey('min_words', $mother['rules'] ?? [], 'R-2: the three-word rule is removed from the defaults.');
    }

    #[Test]
    public function a_stored_requirement_with_the_old_word_rule_loads_without_it_and_round_trips_r2(): void
    {
        // Live rows written before R-2 still hold min_words: loading strips it, so the settings screen can save them back.
        $stored = RegistrationRequirementsRepository::defaults();
        foreach ($stored['fields'] as $i => $f) {
            if ($f['key'] === 'mother_name') {
                $stored['fields'][$i]['rules'] = ['min_words' => 3];
            }
        }
        AdminSettingsService::setSetting(RegistrationRequirementsRepository::KEY, $stored, 'registration', null, 'json', $this->gm->id);

        $loaded = $this->actingAs($this->gm)->getJson('/api/v1/settings/registration-requirements')->assertOk()->json('requirements');
        $mother = collect($loaded['fields'])->firstWhere('key', 'mother_name');
        $this->assertArrayNotHasKey('min_words', $mother['rules'] ?? [], 'R-2: the old rule is not offered any more.');

        $this->actingAs($this->gm)->putJson('/api/v1/settings/registration-requirements', [
            'requirements' => $loaded, 'reason' => 'حفظ المتطلبات بعد إلغاء قاعدة الكلمات الثلاث',
        ])->assertOk();
    }

    #[Test]
    public function the_word_rule_is_no_longer_accepted_from_a_client_r2(): void
    {
        $req = $this->actingAs($this->gm)->getJson('/api/v1/settings/registration-requirements')->json('requirements');
        foreach ($req['fields'] as $i => $f) {
            if ($f['key'] === 'mother_name') {
                $req['fields'][$i]['rules'] = ['min_words' => 3];
            }
        }

        $this->actingAs($this->gm)->putJson('/api/v1/settings/registration-requirements', [
            'requirements' => $req, 'reason' => 'محاولة إعادة قاعدة الكلمات الثلاث',
        ])->assertStatus(422);
    }

    #[Test]
    public function the_wizard_script_and_the_screens_no_longer_name_the_three_word_rule_r2(): void
    {
        $js = file_get_contents(public_path('js/registration-wizard.js'));
        $this->assertStringNotContainsString('min_words', $js, 'R-2: wizard JS has no word-count rule.');
        $this->assertStringNotContainsString('wordCount', $js);

        foreach ([
            resource_path('views/dashboard/sections/students.blade.php'),
            resource_path('views/dashboard/sections/procedures.blade.php'),
            resource_path('views/dashboard/sections/data_quality.blade.php'),
            app_path('Http/Controllers/Api/StudentDataQualityController.php'),
        ] as $file) {
            $this->assertStringNotContainsString('اسم الأم الثلاثي', (string) file_get_contents($file), basename($file) . ': R-2 label is «اسم الأم» only.');
            $this->assertStringNotContainsString('ثلاث كلمات', (string) file_get_contents($file), basename($file) . ': R-2 hint removed.');
        }
    }
}
