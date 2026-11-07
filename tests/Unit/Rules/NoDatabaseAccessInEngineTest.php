<?php

namespace Tests\Unit\Rules;

use PHPUnit\Framework\TestCase;

/** T014 / G20a: app/Domain/Rules is pure PHP: no framework, model, service, database, clock or request access. */
final class NoDatabaseAccessInEngineTest extends TestCase
{
    private const FORBIDDEN = [
        '/^\s*use\s+Illuminate\x5C/m' => 'Illuminate import',
        '/^\s*use\s+App\x5C(Models|Services)\x5C/m' => 'App Models/Services import',
        '/\bDB::/' => 'DB facade',
        '/(?<![\w>:$])now\s*\(/' => 'now() call',
        '/(?<![\w>:$])config\s*\(/' => 'config() call',
        '/(?<![\w>:$])request\s*\(/' => 'request() call',
        '/Carbon::now/' => 'Carbon::now',
        '/\bAuth::/' => 'Auth facade',
    ];

    public function test_engine_sources_have_no_framework_database_or_clock_access(): void
    {
        $files = self::engineFiles();
        $this->assertNotEmpty($files, 'app/Domain/Rules must contain the pure engine sources');

        $violations = [];
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            foreach (self::FORBIDDEN as $pattern => $label) {
                if (preg_match($pattern, $source) === 1) {
                    $violations[] = basename($file) . ': ' . $label;
                }
            }
        }

        $this->assertSame([], $violations);
    }

    public function test_engine_tests_run_without_the_application_container(): void
    {
        $this->assertSame(TestCase::class, get_parent_class($this));
    }

    /** @return string[] */
    public static function engineFiles(): array
    {
        $root = dirname(__DIR__, 3) . '/app/Domain/Rules';
        if (! is_dir($root)) {
            return [];
        }
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $out[] = $file->getPathname();
            }
        }
        sort($out);

        return $out;
    }
}
