<?php

namespace Tests\Feature\Documents;

use Tests\TestCase;

/** Documents, print sheets and the public pages print in their own font with no request to an outside font host. */
class LocalFontsTest extends TestCase
{
    private const VIEWS = [
        'documents/_style', 'documents/term_report_card', 'marks/print/level', 'marks/review-print',
        'partials/appearance', 'verify_document',
    ];

    public function test_the_pages_load_the_local_stylesheet_and_no_outside_font(): void
    {
        foreach (self::VIEWS as $view) {
            $source = file_get_contents(resource_path("views/{$view}.blade.php"));
            $this->assertStringContainsString('css/fonts.css', $source, $view);
            $this->assertStringNotContainsString('fonts.googleapis.com', $source, $view);
            $this->assertStringNotContainsString('fonts.gstatic.com', $source, $view);
        }
    }

    /** Every screen gets its font from the shared appearance partial, which loads the same local stylesheet. */
    public function test_the_screens_load_their_font_through_the_appearance_partial(): void
    {
        foreach (['partials/service-page', 'results_lookup', 'term_card_lookup', 'auth/login', 'auth/password_change', 'dashboard/partials/head'] as $view) {
            $source = file_get_contents(resource_path("views/{$view}.blade.php"));
            $this->assertStringContainsString("@include('partials.appearance')", $source, $view);
            $this->assertStringNotContainsString('fonts.googleapis.com', $source, $view);
        }
    }

    public function test_every_font_file_the_stylesheet_names_is_shipped(): void
    {
        $css = file_get_contents(public_path('css/fonts.css'));
        preg_match_all('~url\(\.\./fonts/([^)]+)\)~', $css, $m);
        $this->assertCount(38, $m[1], 'IBM Plex Sans Arabic, Amiri, Cairo, Readex Pro, Almarai and Tajawal, Arabic and Latin');
        foreach (config('appearance.fonts') as $font) {
            $this->assertStringContainsString("font-family: {$font['family']};", $css, $font['name']);
        }
        foreach ($m[1] as $file) {
            $this->assertFileExists(public_path("fonts/{$file}"));
        }
    }
}
