<?php

namespace Tests\Feature\Safety;

use PHPUnit\Framework\TestCase;

/** Static contract of deploy.ps1 (feature 001 US1, FR-001/003). */
class DeployScriptContractTest extends TestCase
{
    private string $script;

    protected function setUp(): void
    {
        parent::setUp();
        $this->script = file_get_contents(dirname(__DIR__, 3) . '/deploy.ps1');
    }

    private function remoteScript(): string
    {
        $start = strpos($this->script, 'REMOTE_BEGIN');
        $this->assertNotFalse($start, 'deploy.ps1 must delimit the remote script with REMOTE_BEGIN/REMOTE_END');
        $end = strpos($this->script, 'REMOTE_END', $start);
        $this->assertNotFalse($end);

        return substr($this->script, $start, $end - $start);
    }

    /**
     * Production runs classic FrankenPHP (no worker): pulled code is served on the next request.
     * Maintenance mode must cover the window where new code meets the old schema.
     */
    public function test_maintenance_mode_covers_the_code_schema_mismatch_window(): void
    {
        $r = $this->remoteScript();
        $down = strpos($r, 'artisan down');
        $this->assertNotFalse($down, 'maintenance mode must be enabled');
        $this->assertLessThan(strpos($r, 'git pull --ff-only'), $down, 'artisan down must run before git pull (old code)');
        $this->assertGreaterThan(strpos($r, 'git status --porcelain'), $down, 'do not take the site down for a dirty server');

        $up = strrpos($r, 'artisan up');
        $this->assertNotFalse($up);
        $this->assertGreaterThan(strpos($r, 'systemctl restart'), $up, 'artisan up only after a successful restart');
    }

    public function test_failure_before_migrate_rolls_code_back_and_reopens_site(): void
    {
        $r = $this->remoteScript();
        $this->assertStringContainsString('git reset --keep "$PREV_HEAD"', $r, 'pre-migrate failures restore the previous code without touching local changes');
        $this->assertStringNotContainsString('reset --hard', $r);
        $this->assertMatchesRegularExpression('/git-pull\|composer\|predeploy-backup/', $r, 'rollback limited to pre-migrate stages');
    }

    public function test_failure_at_or_after_migrate_keeps_site_in_maintenance(): void
    {
        $r = $this->remoteScript();
        $this->assertStringContainsString('still in maintenance mode', $r);
    }

    public function test_remote_steps_are_in_the_required_order(): void
    {
        $r = $this->remoteScript();
        $order = [
            'git status --porcelain',
            'PREV_HEAD=$(git rev-parse HEAD)',
            'git pull --ff-only',
            'composer install',
            'package:discover',
            'iiis:predeploy-backup',
            'migrate --force',
            'db:seed --class=SystemChangelogSeeder',
            'db:seed --class=OfficialSignatoriesSeeder',
            'view:clear',
            'systemctl restart',
        ];
        $last = -1;
        foreach ($order as $needle) {
            $p = strpos($r, $needle);
            $this->assertNotFalse($p, "missing step {$needle}");
            $this->assertGreaterThan($last, $p, "step out of order: {$needle}");
            $last = $p;
        }
    }

    public function test_composer_is_run_safely_when_lock_changed(): void
    {
        $r = $this->remoteScript();
        $this->assertStringContainsString('COMPOSER_ALLOW_SUPERUSER=1', $r);
        $this->assertStringContainsString('install --no-dev --no-interaction --no-scripts --optimize-autoloader', $r);
        $this->assertStringContainsString('composer.lock', $r);
        $this->assertStringContainsString('vendor/autoload.php', $r);
        $this->assertMatchesRegularExpression('/\$PHP artisan package:discover/', $r);
    }

    public function test_fail_fast_and_never_restarts_after_failure(): void
    {
        $r = $this->remoteScript();
        $this->assertStringContainsString('set -e', $r);
        $this->assertSame(1, substr_count($r, 'systemctl restart'), 'exactly one restart, at the very end');
        $this->assertGreaterThan(strpos($r, 'migrate --force'), strpos($r, 'systemctl restart'));
        $this->assertStringContainsString('trap', $r);
        $this->assertStringContainsString('restore', strtolower($r));
        $this->assertStringContainsString('NOT restarted', $r);
        foreach (explode("\n", $r) as $line) {
            foreach (['iiis:predeploy-backup', 'migrate --force', 'composer install', 'git pull'] as $needle) {
                if (str_contains($line, $needle) && !str_contains($line, 'echo')) {
                    $this->assertStringNotContainsString('|| true', $line);
                }
            }
        }
    }

    public function test_predeploy_precedes_migrate_in_remote_script(): void
    {
        $r = $this->remoteScript();
        $this->assertLessThan(strpos($r, 'migrate --force'), strpos($r, 'iiis:predeploy-backup'));
    }

    public function test_script_does_not_auto_commit_and_refuses_dirty_tree(): void
    {
        $this->assertStringNotContainsString('git add', $this->script);
        $this->assertStringNotContainsString('git commit', $this->script);
        $this->assertStringContainsString('git status --porcelain', $this->script);
        $this->assertStringContainsString('uncommitted', strtolower($this->script));
    }

    public function test_existing_safety_checks_are_kept(): void
    {
        $this->assertStringContainsString('"main"', $this->script);
        $this->assertStringContainsString('rev-list --count main..origin/main', $this->script);
        $this->assertStringContainsString('--untracked-files=no', $this->script);
        $this->assertStringContainsString('ssh -n', $this->script);
    }
}
