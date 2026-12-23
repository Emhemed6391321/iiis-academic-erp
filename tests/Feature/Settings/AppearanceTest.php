<?php

namespace Tests\Feature\Settings;

use App\Models\AdministrativeSetting;
use App\Models\Branch;
use App\Models\SystemAuditTrail;
use App\Services\AppearanceService;
use Symfony\Component\Finder\Finder;
use Tests\Support\AcademicTestCase;

/** 2.28.0: «المظهر والخطوط» sets the colours, font and text size of every screen for every user. */
class AppearanceTest extends AcademicTestCase
{
    private const LOOK = ['primary' => '#9d174d', 'dark' => '#500724', 'font' => 'cairo', 'size' => 'comfortable'];

    /** Printed official forms keep their approved look; the other two are not used by any route. */
    private const OWN_LOOK = '~^(documents/|marks/print/|marks/review-print|teachers/print/|reports/print|academic/rule_version_print|results/rollover-reconciliation|layouts/|welcome)~';

    public function test_a_saved_look_reaches_the_dashboard_the_service_pages_and_the_login_page(): void
    {
        $this->get('/login')->assertOk()->assertSee('--primary-rgb:43 120 165', false);

        $admin = $this->superAdmin();
        $this->actingAs($admin, 'web')->postJson('/api/v1/admin/settings/appearance', self::LOOK)->assertOk()->assertJsonPath('appearance.font', 'cairo');

        foreach (['/', '/marks/sheets', '/results'] as $page) {
            $html = $this->actingAs($admin, 'web')->get($page)->assertOk()->getContent();
            $this->assertStringContainsString('--primary-rgb:157 23 77', $html, $page);
            $this->assertStringContainsString('--primary-dark-rgb:80 7 36', $html, $page);
            $this->assertStringContainsString("--app-font-family:'Cairo'", $html, $page);
            $this->assertStringContainsString('--ui-scale:1.08', $html, $page);
        }
        auth()->logout();
        $this->get('/login')->assertOk()->assertSee('--primary-rgb:157 23 77', false);
    }

    public function test_saving_is_recorded_with_the_old_and_the_new_value(): void
    {
        $admin = $this->superAdmin();
        $this->actingAs($admin, 'web')->postJson('/api/v1/admin/settings/appearance', self::LOOK)->assertOk();

        $row = SystemAuditTrail::where('event_type', 'update_setting')->latest('id')->firstOrFail();
        $this->assertSame($admin->id, (int) $row->user_id);
        $this->assertStringContainsString('#2b78a5', json_encode($row->toArray()));
        $this->assertStringContainsString('#9d174d', json_encode($row->toArray()));
    }

    public function test_the_preview_changes_nothing_that_is_saved(): void
    {
        $this->actingAs($this->superAdmin(), 'web')->getJson('/api/v1/admin/settings/appearance/preview?' . http_build_query(self::LOOK))
            ->assertOk()->assertJsonStructure(['css']);

        $this->assertDatabaseMissing('administrative_settings', ['key' => AppearanceService::KEY]);
        $this->assertSame(config('appearance.default'), AppearanceService::current());
    }

    public function test_wrong_values_are_refused(): void
    {
        $admin = $this->superAdmin();
        foreach ([['primary' => '#ffee00'], ['dark' => '#8fb8ff'], ['primary' => 'red;}body{display:none'], ['primary' => "#2b78a5\n"], ['font' => 'comic'], ['size' => '9'], ['font' => ['cairo']]] as $bad) {
            foreach ([fn ($d) => $this->postJson('/api/v1/admin/settings/appearance', $d), fn ($d) => $this->getJson('/api/v1/admin/settings/appearance/preview?' . http_build_query($d))] as $send) {
                $this->actingAs($admin, 'web');
                // TrimStrings removes the line break of a query or body value, so that case is accepted as the plain colour
                $bad === ['primary' => "#2b78a5\n"] ? $send($bad + self::LOOK)->assertOk() : $send($bad + self::LOOK)->assertStatus(422)->assertJsonValidationErrors(array_keys($bad));
            }
        }
    }

    public function test_only_a_user_who_may_edit_the_settings_can_change_or_preview_it(): void
    {
        $manager = $this->userWithRole('branch_manager', Branch::firstOrFail());
        $this->actingAs($manager, 'web')->postJson('/api/v1/admin/settings/appearance', self::LOOK)->assertForbidden();
        $this->actingAs($manager, 'web')->getJson('/api/v1/admin/settings/appearance/preview?' . http_build_query(self::LOOK))->assertForbidden();

        // he still has the screen, with the light and dark choice only (the account menu links to it)
        $html = $this->actingAs($manager, 'web')->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('data-appearance-section', $html);
        $this->assertStringNotContainsString('data-appearance-save', $html);
    }

    public function test_a_damaged_saved_value_falls_back_to_the_default(): void
    {
        foreach (['not json', '{"primary":"x"}', json_encode(['font' => 'gone'] + self::LOOK), json_encode(['primary' => ['a']] + self::LOOK)] as $value) {
            AdministrativeSetting::updateOrCreate(['key' => AppearanceService::KEY], ['value' => $value, 'setting_group' => 'appearance', 'label' => 'x', 'type' => 'json']);
            \App\Services\AdminSettingsService::clearCache();
            $this->assertSame(config('appearance.default'), AppearanceService::current(), $value);
        }
    }

    /** Transcripts and cards are printed from the dashboard page itself, so the print rules put the approved look back. */
    public function test_a_printed_page_keeps_the_approved_look(): void
    {
        [$screen, $print] = explode('@media print', AppearanceService::css(self::LOOK));
        $this->assertStringContainsString('--primary-rgb:157 23 77', $screen);
        $this->assertStringContainsString('--primary-rgb:43 120 165', $print);
        $this->assertStringContainsString("--app-font-family:'IBM Plex Sans Arabic'", $print);
        $this->assertStringContainsString('--ui-scale:1;', $print);
        preg_match_all('/--(?:shade|primary-(?:soft|light))[a-z0-9-]*(?=:)/', $screen, $tints);
        $this->assertCount(24, array_unique($tints[0]));
        foreach ($tints[0] as $tint) {
            $this->assertStringContainsString("{$tint}:initial;", $print);
        }
    }

    public function test_every_ready_pair_is_accepted_by_the_same_rule(): void
    {
        foreach (config('appearance.colors') as $pair) {
            $this->assertGreaterThanOrEqual(config('appearance.min_contrast'), AppearanceService::contrastWithWhite($pair['primary']), $pair['name']);
            $this->assertGreaterThanOrEqual(config('appearance.min_contrast'), AppearanceService::contrastWithWhite($pair['dark']), $pair['name']);
        }
    }

    public function test_no_screen_writes_a_brand_colour_or_an_outside_font_of_its_own(): void
    {
        $wrong = [];
        $files = (new Finder())->files()->in(resource_path('views'))->name('*.blade.php');
        foreach ($files as $file) {
            $name = str_replace('\\', '/', $file->getRelativePathname());
            if (!preg_match(self::OWN_LOOK, $name) && preg_match('~#(2b78a5|14268d|0f1d6b)\b|fonts\.googleapis~i', $file->getContents(), $m)) {
                $wrong[] = "{$name}: {$m[0]}";
            }
        }
        foreach (glob(public_path('js/*.js')) as $file) {
            if (preg_match('~#(2b78a5|14268d|0f1d6b)\b~i', (string) file_get_contents($file), $m) && !str_contains($file, 'tailwind.min')) {
                $wrong[] = basename($file) . ": {$m[0]}";
            }
        }
        $this->assertSame([], $wrong, 'use primary / primary-dark (Tailwind) or var(--primary) / var(--primary-dark), so the page follows «المظهر والخطوط»');
    }

    public function test_every_page_that_uses_the_variables_loads_them(): void
    {
        $files = (new Finder())->files()->in(resource_path('views'))->name('*.blade.php');
        foreach ($files as $file) {
            $html = $file->getContents();
            if (str_contains($html, '<html') && preg_match('~var\(--(primary|app-font)~', preg_replace('~`.*?`~s', '', $html))) {
                $this->assertMatchesRegularExpression("~partials\.(appearance|service-page)|dashboard\.partials\.head~", $html, $file->getRelativePathname());
            }
        }
    }

    /** On a phone the menu opens as a drawer with the names; from 768 pixels it is always on the screen. */
    public function test_the_sidebar_script_keeps_the_names_in_the_phone_drawer(): void
    {
        $js = file_get_contents(resource_path('views/dashboard/modals/scripts.blade.php'));
        $this->assertStringContainsString("sidebarCollapsed: window.innerWidth >= 768 && (", $js);
        $this->assertSame(1, preg_match('/toggleSidebar\(\) \{.*?\} else \{\s*this\.sidebarCollapsed = false;/s', $js));
        $this->assertStringContainsString("closest('button, a')) closeMobileSidebar()", file_get_contents(resource_path('views/dashboard/partials/sidebar.blade.php')));
    }
}
