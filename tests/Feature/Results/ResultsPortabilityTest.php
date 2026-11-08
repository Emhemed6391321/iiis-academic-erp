<?php

namespace Tests\Feature\Results;

use Tests\TestCase;

/** T008 / Principle VIII: the 005 code is database-neutral (no SQLite-only SQL, no locks, no enums or CHECK). */
class ResultsPortabilityTest extends TestCase
{
    /** @return array<string, string> relative path => source without comments */
    private function sources(): array
    {
        $files = array_merge(
            glob(database_path('migrations/2026_12_10_*.php')) ?: [],
            glob(app_path('Services/Results/*.php')) ?: [],
            glob(app_path('Services/Results/Dto/*.php')) ?: [],
            glob(app_path('Services/Enrollment/*.php')) ?: [],
            glob(app_path('Services/Rollover/*.php')) ?: [],
            glob(app_path('Models/Results/*.php')) ?: [],
            glob(app_path('Contracts/Results/*.php')) ?: [],
            glob(app_path('Http/Controllers/Api/Results/*.php')) ?: [],
            glob(app_path('Http/Controllers/Api/Rollover/*.php')) ?: [],
        );
        $out = [];
        foreach ($files as $path) {
            $stripped = '';
            foreach (token_get_all(file_get_contents($path)) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $stripped .= str_repeat("\n", substr_count($token[1], "\n"));

                    continue;
                }
                $stripped .= is_array($token) ? $token[1] : $token;
            }
            $out[str_replace(base_path() . DIRECTORY_SEPARATOR, '', $path)] = $stripped;
        }

        return $out;
    }

    public function test_the_scanned_directories_are_populated(): void
    {
        $this->assertCount(8, glob(database_path('migrations/2026_12_10_*.php')), 'eight 005 migrations (the eighth is the additive rollover_items.legacy_before column of US7)');
        $this->assertNotEmpty(glob(app_path('Models/Results/*.php')));
        $this->assertNotEmpty(glob(app_path('Services/Results/Dto/*.php')));
    }

    public function test_no_database_specific_statements(): void
    {
        $forbidden = [
            '/json_extract|json_each|->>|JSON_VALUE/i' => 'database-specific JSON functions',
            '/INSERT\s+OR\s+(IGNORE|REPLACE)|ON\s+CONFLICT|ON\s+DUPLICATE\s+KEY|REPLACE\s+INTO/i' => 'database-specific upsert',
            '/PRAGMA|sqlite_master|sqlite_/i' => 'sqlite internals',
            '/lockForUpdate|sharedLock|FOR\s+UPDATE/i' => 'row locks (SQLite has none; concurrency is by unique keys and retry)',
            '/->enum\(|\bENUM\s*\(/i' => 'database enums',
            '/\bCHECK\s*\(/' => 'CHECK constraints',
            '/CREATE\s+(TEMP\w*\s+)?TRIGGER/i' => 'raw trigger DDL (only AppendOnlyGuard owns triggers)',
            '/GROUP_CONCAT|STRFTIME|DATETIME\(\'now\'\)/i' => 'sqlite-only functions',
            '/insertOrIgnore|upsert\(/' => 'silent duplicate swallowing: unique violations must be caught explicitly',
        ];
        foreach ($this->sources() as $path => $code) {
            foreach ($forbidden as $pattern => $why) {
                $this->assertDoesNotMatchRegularExpression($pattern, $code, "{$path}: {$why}");
            }
        }
    }

    public function test_foreign_keys_restrict_and_status_columns_are_plain_strings(): void
    {
        foreach (glob(database_path('migrations/2026_12_10_*.php')) as $path) {
            $code = file_get_contents($path);
            $this->assertStringNotContainsString('cascadeOnDelete', $code, basename($path));
            $this->assertStringNotContainsString('nullOnDelete', $code, basename($path));
            $this->assertStringNotContainsString('->onDelete(', $code, basename($path));
            $this->assertStringNotContainsString('->enum(', $code, basename($path));
        }
    }
}
