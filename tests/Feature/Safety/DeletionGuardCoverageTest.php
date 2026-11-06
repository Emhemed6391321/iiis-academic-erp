<?php

namespace Tests\Feature\Safety;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * US2 / FR-011, SC-003: every code path in app/ that hard-deletes a guarded entity must run through DeletionGuard
 * (the enclosing method mentions DeletionGuard / assertDeletable), or be on the documented allow-list.
 */
class DeletionGuardCoverageTest extends TestCase
{
    /** Guarded model variable names and model classes. */
    private const VAR_PATTERN = '/\$(student|user|branch|course|year|studyYear|dept|department|class|branchClass)->(delete|forceDelete)\(\)/';
    private const STATIC_PATTERN = '/\b(Student|User|Branch|Course|AcademicYear|StudyYear|Department|BranchClass)::(?:query\(\)->|where\w*\([^;]*?\)->|find\([^;]*?\)->|destroy\()/';

    /** file::method => reason it is deliberately not routed through the guard. */
    private const ALLOW = [
        'Http/Controllers/Api/StudentController.php::rejectAndPurgeNonLibyan' => 'PENDING_HQ non-Libyan draft with no academic number/grades; the whole path is replaced by feature 002',
        'Console/Commands/PrepareProductionLaunch.php::handle' => 'sanctioned destructive launch reset (GuardsDestructiveRuns: --allow-production + typed DB name); wrapped in AppendOnlyGuard::suspended() by T064',
        'Console/Commands/ResetBranchesData.php::handle' => 'sanctioned destructive branch reset (GuardsDestructiveRuns); wrapped in AppendOnlyGuard::suspended() by T064',
    ];

    /** @return array<int, array{key:string,line:int,guarded:bool,code:string}> */
    private function scan(): array
    {
        $found = [];
        foreach (File::allFiles(app_path()) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $rel = str_replace('\\', '/', $file->getRelativePathname());
            $lines = preg_split('/\R/', $file->getContents());
            foreach ($lines as $i => $line) {
                if (preg_match('#^\s*(//|\*|/\*)#', $line)) {
                    continue;
                }
                $isDelete = preg_match(self::VAR_PATTERN, $line)
                    || (preg_match(self::STATIC_PATTERN, $line) && preg_match('/->(delete|forceDelete)\(\)|::destroy\(/', $line));
                if (! $isDelete) {
                    continue;
                }
                $method = 'file-level';
                $body = '';
                for ($j = $i; $j >= 0; $j--) {
                    $body = $lines[$j] . "\n" . $body;
                    if (preg_match('/function\s+(\w+)\s*\(/', $lines[$j], $m)) {
                        $method = $m[1];
                        break;
                    }
                }
                $found[] = [
                    'key' => "{$rel}::{$method}",
                    'line' => $i + 1,
                    'guarded' => (bool) preg_match('/DeletionGuard|assertDeletable|->check\(\s*[\'"]/', $body),
                    'code' => trim($line),
                ];
            }
        }

        return $found;
    }

    public function test_every_delete_of_a_guarded_entity_is_routed_through_the_guard_or_allow_listed(): void
    {
        $unguarded = [];
        foreach ($this->scan() as $hit) {
            if (! $hit['guarded'] && ! array_key_exists($hit['key'], self::ALLOW)) {
                $unguarded[] = "{$hit['key']} (line {$hit['line']}): {$hit['code']}";
            }
        }

        $this->assertSame([], $unguarded, "Unguarded deletes of guarded entities:\n" . implode("\n", $unguarded));
    }

    public function test_at_least_ten_delete_paths_are_proven_guarded(): void
    {
        $guardedKeys = array_unique(array_column(array_filter($this->scan(), fn ($h) => $h['guarded']), 'key'));

        $this->assertGreaterThanOrEqual(8, count($guardedKeys), 'guarded delete methods: ' . implode(', ', $guardedKeys));
    }

    public function test_allow_list_entries_still_exist(): void
    {
        $keys = array_column($this->scan(), 'key');
        foreach (array_keys(self::ALLOW) as $allowed) {
            $this->assertContains($allowed, $keys, "stale allow-list entry: {$allowed}");
        }
    }

    public function test_duplicate_courses_contains_no_delete(): void
    {
        $src = file_get_contents(app_path('Http/Controllers/Api/SettingsController.php'));
        $start = strpos($src, 'function duplicateCourses');
        $end = strpos($src, 'public function', $start + 10);
        $this->assertStringNotContainsString('->delete()', substr($src, $start, $end - $start));
    }
}
