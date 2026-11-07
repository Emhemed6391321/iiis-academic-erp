<?php

namespace Tests\Feature\Academic;

use App\Services\Academic\CountsSnapshot;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\AcademicTestCase;

/**
 * T132 / FR-075 / Constitution I and VIII: every 2026_11_20_* migration is additive and portable.
 * Static scan of the files (comments stripped) plus a behavioural check: running every migration's up() a second time on
 * the migrated, seeded database changes no row of any table.
 */
class MigrationsAreAdditiveAndPortableTest extends AcademicTestCase
{
    /** @return array<string, string> file name => source without comments */
    private function sources(): array
    {
        $out = [];
        foreach (glob(database_path('migrations/2026_11_20_*.php')) as $path) {
            $code = file_get_contents($path);
            $stripped = '';
            foreach (token_get_all($code) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $stripped .= str_repeat("\n", substr_count($token[1], "\n"));

                    continue;
                }
                $stripped .= is_array($token) ? $token[1] : $token;
            }
            $out[basename($path)] = $stripped;
        }
        ksort($out);

        return $out;
    }

    public function test_the_003_migrations_are_present_and_sort_after_feature_002(): void
    {
        $names = array_keys($this->sources());
        $this->assertGreaterThanOrEqual(13, count($names));

        $last002 = collect(glob(database_path('migrations/2026_11_12_*.php')))->map('basename')->sort()->last();
        $this->assertNotNull($last002);
        foreach ($names as $name) {
            $this->assertGreaterThan($last002, $name, "{$name} must sort after 002's migrations");
            $this->assertMatchesRegularExpression('/^2026_11_20_\d{6}_[a-z0-9_]+\.php$/', $name);
        }
    }

    public function test_every_schema_change_is_guarded_by_an_existence_check(): void
    {
        foreach ($this->sources() as $name => $code) {
            preg_match_all('/Schema::(create|table)\(/', $code, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [$text, $offset]) {
                $before = substr($code, max(0, $offset - 500), min(500, $offset));
                $this->assertMatchesRegularExpression(
                    '/Schema::(hasTable|hasColumn|hasColumns|hasIndex)\(|Schema::getIndexes\(|Schema::getColumns\(/',
                    $before,
                    "{$name}: {$text} at byte {$offset} must be preceded by a hasTable/hasColumn/index guard (idempotent, repeat-safe)",
                );
            }
        }
    }

    public function test_no_destructive_or_non_portable_statements(): void
    {
        $forbidden = [
            '/->dropColumn\(|->dropColumns\(|Schema::drop|Schema::dropIfExists|->dropIfExists\(|->drop\(|->dropForeign\(|->dropIndex\(|->dropUnique\(|->dropPrimary\(/i' => 'drops schema objects',
            '/->truncate\(|\bTRUNCATE\b/i' => 'truncates data',
            '/->delete\(\)|\bDELETE\s+FROM\b|\bDROP\s+(TABLE|COLUMN|INDEX|TRIGGER)\b/i' => 'deletes data or drops DDL',
            '/->renameColumn\(|Schema::rename\(|->rename\(|->change\(\)/' => 'renames or changes existing columns',
            '/->enum\(/' => 'uses enum (not portable; use string + validation)',
            '/PRAGMA|INSERT\s+OR\s+(IGNORE|REPLACE)|sqlite_|\bAUTOINCREMENT\b|\bON\s+CONFLICT\b/i' => 'SQLite-specific SQL',
            // Raw trigger DDL is forbidden; the append-only triggers come only from 001's AppendOnlyGuard service.
            '/CREATE\s+(TEMP\w*\s+)?TRIGGER/i' => 'raw trigger DDL (only 001\'s AppendOnlyGuard owns triggers)',
        ];

        foreach ($this->sources() as $name => $code) {
            foreach ($forbidden as $pattern => $why) {
                $this->assertDoesNotMatchRegularExpression($pattern, $code, "{$name} {$why}");
            }
        }
    }

    public function test_foreign_keys_to_academic_records_restrict_deletes(): void
    {
        foreach ($this->sources() as $name => $code) {
            foreach (preg_split('/\R/', $code) as $i => $line) {
                if (preg_match('/->(constrained|foreign|references)\(/', $line)) {
                    $this->assertStringContainsString('restrictOnDelete()', $line, "{$name} line " . ($i + 1) . ': foreign keys must be restrictOnDelete');
                }
                $this->assertDoesNotMatchRegularExpression('/cascadeOnDelete|nullOnDelete|->onDelete\(/', $line, "{$name} line " . ($i + 1) . ': no cascading/nulling deletes');
            }
        }
    }

    public function test_running_every_migration_again_changes_nothing(): void
    {
        $snapshot = app(CountsSnapshot::class);
        $skip = fn (array $tables) => array_diff_key($tables, ['migrations' => 1]);

        // The framework-level rerun: nothing is pending.
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));

        // The test database was migrated while empty, so the seeding migrations still have work to do on the seeded data.
        // First pass: let them do it. Second pass: the actual assertion, nothing may change anymore.
        $runAll = function (): void {
            foreach (array_keys($this->sources()) as $name) {
                $migration = require database_path("migrations/{$name}");
                $this->assertInstanceOf(Migration::class, $migration);
                $migration->up();
            }
        };
        $runAll();

        $before = $skip($snapshot->capture());
        $runAll();
        $after = $skip($snapshot->capture());

        $this->assertSame($before, $after, 'a second run of the 2026_11_20 migrations must not change any table (rows, hashes or columns)');
    }
}
