<?php

namespace Tests\Support;

use App\Models\BackupLedger;
use App\Models\Branch;
use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Feature 007 matching / approval / execution fixtures: stage a batch through the real upload + validate pipeline, resolve,
 * approve (with a real verified backup row) and execute through the real command. Needs BuildsImportFixtures and
 * BuildsEnrollmentFixtures in the same test class.
 */
trait BuildsExecutionFixtures
{
    protected function execSetup(): void
    {
        $this->prepareImport();
        $this->clearStudents();
        $this->importBranchCode('201', $this->branchA);
        $this->importBranchCode('202', $this->branchB);
        $this->importSubjectCodes();
        $this->importYear('2018-2019');
        $this->importYear('2019-2020');
        $this->importYear('2026-2027');
        config(['import.chunk_min' => 5, 'import.chunk_max' => 5, 'import.chunk_default' => 5, 'import.chunk_marks' => 5]);
    }

    /** @param  array<string, mixed>  $o */
    protected function studentRow(int $i, array $o = []): array
    {
        return $o + [
            'identity_national_id' => '2198' . str_pad((string) (20000000 + $i), 8, '0', STR_PAD_LEFT),
            'legacy_study_number' => '3074' . str_pad((string) $i, 5, '0', STR_PAD_LEFT),
            'first_name' => 'عمر', 'father_name' => 'علي', 'grandfather_name' => 'سالم', 'family_name' => 'التاجوري' . $i,
            'gender_code' => '1', 'birth_date' => '2000-01-' . str_pad((string) (($i % 27) + 1), 2, '0', STR_PAD_LEFT),
        ];
    }

    /** Uploads + validates; returns the batch id. */
    protected function stage(string $type, array $rows, $user = null): int
    {
        $user ??= $this->itUser();
        $id = $this->uploadRows($type, $rows, null, $user)->assertStatus(201)->json('data.id');
        $this->validateBatch($id, $user);

        return $id;
    }

    protected function makeBackup(?Carbon $at = null): BackupLedger
    {
        $dir = $this->importTmp . DIRECTORY_SEPARATOR . 'backups';
        File::ensureDirectoryExists($dir);
        $path = $dir . DIRECTORY_SEPARATOR . 'b' . bin2hex(random_bytes(4)) . '.bak';
        file_put_contents($path, 'backup' . microtime(true));

        return BackupLedger::create([
            'disk' => 'local', 'file_name' => basename($path), 'file_path' => $path, 'file_size_bytes' => filesize($path),
            'sha256_checksum' => hash_file('sha256', $path), 'type' => 'manual', 'status' => 'completed',
            'completed_at' => $at ?? now(), 'created_at' => $at ?? now(),
        ]);
    }

    protected function approver()
    {
        return $this->userWithRole('super_admin');
    }

    /** Approves through the endpoint with a fresh backup; the approver is a different person from the uploader. */
    protected function approveBatch(int $id, array $extra = [], $user = null)
    {
        if (BackupLedger::latestVerified() === null) {
            $this->makeBackup();
        }

        return $this->actingAs($user ?? $this->approver())->postJson("/api/v1/import/batches/{$id}/approve", $extra + ['ack_warnings' => true, 'note' => 'مراجعة فنية للدفعة واعتمادها للتنفيذ']);
    }

    /** Stage + approve in one call. */
    protected function stageApproved(string $type, array $rows, array $approve = []): int
    {
        $id = $this->stage($type, $rows);
        $this->approveBatch($id, $approve)->assertOk();

        return $id;
    }

    protected function execute(int $id, array $options = []): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('import:run', ['batch' => $id, '--execute' => true, '--until-done' => true, '--force-hours' => true, '--sleep-ms' => 0, '--chunk' => 5] + $options);
    }

    /** @return array<int, string> id => json of the row, for the given table */
    protected function rowSnapshot(string $table, ?array $ids = null): array
    {
        $q = DB::table($table);
        if ($ids !== null) {
            $q->whereIn('id', $ids);
        }
        $out = [];
        foreach ($q->get() as $r) {
            $out[(int) $r->id] = json_encode((array) $r, JSON_UNESCAPED_UNICODE);
        }

        return $out;
    }

    protected function liveStudent(array $o = []): Student
    {
        return $this->enrollStudent($this->branchA, $o);
    }

    protected function branchActive(Branch $b, bool $active): void
    {
        DB::table('branches')->where('id', $b->id)->update(['is_active' => $active]);
    }
}
