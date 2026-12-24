<?php

namespace Tests\Feature\Safety;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Structural guarantee (Constitution I): every table that the database would
 * silently CASCADE-delete together with a guarded entity must be either a
 * DeletionGuard blocker or an explicitly reviewed exception below. A new
 * migration that adds an ON DELETE CASCADE to a guarded entity fails this test
 * until someone decides.
 */
class DeletionGuardCascadeCoverageTest extends TestCase
{
    use RefreshDatabase;

    /** table => reason. Reviewed 2026-11-06. */
    private const CASCADE_EXCEPTIONS = [
        'students' => [
            'student_documents' => 'Draft attachments of a numberless student; explicitly cleaned by StudentController::destroy (files stay in vault + mirror).',
            'student_notes' => 'Draft attachments; explicitly cleaned by destroy.',
            'student_behaviors' => 'Draft attachments; explicitly cleaned by destroy.',
            'excuse_requests' => 'Draft attachments; explicitly cleaned by destroy.',
            'student_status_history' => 'Draft timeline (DATA_UPDATE rows); explicitly cleaned by destroy.',
            'attendance_warning_notices' => 'Only exists with attendance, and student_attendance is a blocker.',
        ],
        'academic_years' => [
            'operational_windows' => 'Configuration of the year itself (entry/registration windows), not academic records.',
            'courses' => 'Study-plan configuration of the year; grades/grade_logs of those courses block via `via`, so only an empty plan can go.',
        ],
        'branches' => [
            'branch_classes' => 'Covered by the legacy safeDeleteBranch check (classes) before the guard.',
            'branch_facilities' => 'Building metadata of the branch itself.',
            'offline_sync_logs' => 'Technical sync logs.',
            'operational_window_exceptions' => 'Configuration of the branch itself.',
        ],
        'users' => [
            'user_permissions' => 'Per-user permission overrides; meaningless without the user.',
            'video_likes' => 'A like is a mark of the account itself; the videos it uploaded and its comments are blockers. Reviewed 2026-12-24.',
            'video_views' => 'How much the account watched; meaningless without the user (the comments and videos are blockers). Reviewed 2026-12-24.',
            'user_sections' => 'Section assignments of the account (mark-entry scope); meaningless without the user. Reviewed 2026-11-12.',
            'employee_placements' => 'Intended product behaviour: deleting an account removes its placements (UserDeletionTest::test_super_admin_deletes_an_account_and_everything_that_hangs_on_it).',
        ],
    ];

    public function test_every_cascade_on_a_guarded_entity_is_blocked_or_reviewed(): void
    {
        $entities = config('deletion_guard.entities');
        $tables = collect(DB::select("select name from sqlite_master where type='table'"))->pluck('name');
        $missing = [];

        foreach ($entities as $key => $entity) {
            $target = $entity['table'];
            $blockerTables = collect($entity['blockers'] ?? [])->pluck('table')->all();
            $exceptions = array_keys(self::CASCADE_EXCEPTIONS[$target] ?? []);

            foreach ($tables as $table) {
                foreach (DB::select("pragma foreign_key_list(\"{$table}\")") as $fk) {
                    if ($fk->table !== $target || strtoupper($fk->on_delete) !== 'CASCADE') {
                        continue;
                    }
                    if (!in_array($table, $blockerTables, true) && !in_array($table, $exceptions, true)) {
                        $missing[] = "{$target} <- {$table}.{$fk->from} (CASCADE)";
                    }
                }
            }
        }

        $this->assertSame([], $missing, "Unguarded cascades would silently delete data:\n" . implode("\n", $missing));
    }
}
