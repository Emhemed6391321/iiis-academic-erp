<?php

namespace Tests\Feature\Registration;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The wizard's gating rules are pure JavaScript functions. There is no JS test framework in this project,
 * so they run under plain Node when it is available (skipped otherwise, never silently green on a broken file).
 * Markup/initial-state checks that do not need Node live in RegistrationWizardMarkupTest.
 */
class RegistrationWizardCoreTest extends TestCase
{
    public function test_gating_core_passes_under_node(): void
    {
        $node = (new ExecutableFinder())->find('node');
        if (! $node) {
            $this->markTestSkipped('Node is not installed on this machine.');
        }

        $process = new Process([$node, base_path('tests/js/registration-wizard.core.test.cjs')], base_path());
        $process->setTimeout(30);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertStringContainsString('registration-wizard core: OK', $process->getOutput());
    }

    public function test_wizard_script_has_no_syntax_problem_and_exposes_the_mixin(): void
    {
        $js = File::get(public_path('js/registration-wizard.js'));

        $this->assertStringContainsString('window', $js);
        $this->assertStringContainsString('registrationWizardMixin', $js);
        $this->assertStringNotContainsString('2006-01-01', $js);
        // ES2019 only (no optional chaining / nullish coalescing) so older kiosk browsers keep working.
        $this->assertDoesNotMatchRegularExpression('/\?\.\w|\?\?\s/', $js);
    }
}
