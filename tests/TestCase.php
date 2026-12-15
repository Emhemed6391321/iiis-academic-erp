<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** The main page with its separately served script put back in place, for tests that read the script's text. */
    protected function withDashboardScript(string $html): string
    {
        $view = (string) file_get_contents(resource_path('views/dashboard/modals/scripts.blade.php'));

        return preg_replace_callback('#<script src="[^"]*/dashboard-scripts\.js[^"]*"></script>#', fn () => substr($view, 0, strpos($view, '</script>') + 9), $html, 1);
    }
}
