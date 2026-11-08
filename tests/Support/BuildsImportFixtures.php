<?php

namespace Tests\Support;

use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Import\ImportCodeMap;
use App\Models\RuleSetVersion;
use App\Models\Subject;
use App\Services\Academic\RuleSetVersionService;
use App\Services\Import\TemplateSpec;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * Feature 007 staging fixtures: private fake storage + temp spool/inbox folders, code tables, rule packs, and a one-call
 * "build a template-shaped xlsx from associative rows and upload it".
 */
trait BuildsImportFixtures
{
    use BuildsRuleSets;
    use BuildsXlsx;

    protected string $importTmp = '';

    protected function prepareImport(): void
    {
        Storage::fake('local');
        $this->importTmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'imp' . uniqid();
        mkdir($this->importTmp . DIRECTORY_SEPARATOR . 'inbox', 0775, true);
        config(['import.spool_dir' => $this->importTmp . DIRECTORY_SEPARATOR . 'spool', 'import.inbox_path' => $this->importTmp . DIRECTORY_SEPARATOR . 'inbox', 'import.sleep_ms_between_chunks' => 0]);
        FeatureSwitch::set('historical_import', true);
    }

    protected function cleanImport(): void
    {
        if ($this->importTmp !== '' && is_dir($this->importTmp)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->importTmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->importTmp);
        }
    }

    protected function itUser()
    {
        return $this->userWithRole('hq_it_office');
    }

    /** Creates the academic year (when needed) and its active year-code line. */
    protected function importYear(string $code): AcademicYear
    {
        $start = (int) substr($code, 0, 4);
        $year = AcademicYear::query()->where('code', $code)->first() ?? AcademicYear::create([
            'name' => str_replace('-', '/', $code), 'code' => $code, 'start_date' => "{$start}-09-01", 'end_date' => ($start + 1) . '-06-30', 'is_current' => false,
        ]);
        if (! ImportCodeMap::query()->where('map_type', 'year')->where('external_code', (string) $start)->exists()) {
            ImportCodeMap::create(['map_type' => 'year', 'external_code' => (string) $start, 'academic_year_id' => $year->id, 'target_type' => 'academic_year', 'target_id' => $year->id, 'gregorian_year' => $start, 'is_active' => true]);
        }

        return $year;
    }

    protected function importBranchCode(string $code, Branch $branch, bool $active = true): void
    {
        ImportCodeMap::updateOrCreate(['map_type' => 'branch', 'external_code' => $code, 'academic_year_id' => null], ['target_type' => 'branch', 'target_id' => $branch->id, 'is_active' => $active]);
    }

    /** Active code lines for every catalogued official subject. */
    protected function importSubjectCodes(): void
    {
        foreach (Subject::query()->whereNotNull('official_code')->get(['id', 'official_code']) as $s) {
            ImportCodeMap::updateOrCreate(['map_type' => 'subject', 'external_code' => (string) $s->official_code, 'academic_year_id' => null], ['target_type' => 'subject', 'target_id' => $s->id, 'is_active' => true]);
        }
    }

    protected function publishRulesFor(int $yearId): RuleSetVersion
    {
        return app(RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($this->draftFromFixture($yearId)));
    }

    /** @param  array<int, array<string, mixed>>  $rows  associative rows keyed by template header; missing keys stay empty */
    protected function templateFile(string $type, array $rows, ?array $headers = null, string $ext = 'xlsx'): UploadedFile
    {
        $headers ??= TemplateSpec::headers($type);
        $lines = [$headers];
        foreach ($rows as $row) {
            $lines[] = array_map(fn (string $h) => $row[$h] ?? null, $headers);
        }
        $path = $this->importTmp . DIRECTORY_SEPARATOR . 'f' . uniqid() . '.' . $ext;
        if ($ext === 'csv') {
            $h = fopen($path, 'wb');
            foreach ($lines as $l) {
                fputcsv($h, array_map(fn ($v) => is_array($v) ? ($v['n'] ?? $v['i'] ?? '') : (string) $v, $l), ',', '"', '');
            }
            fclose($h);
        } else {
            $this->makeXlsx($path, $lines);
        }

        return new UploadedFile($path, "data.{$ext}", null, null, true);
    }

    protected function uploadRows(string $type, array $rows, ?array $headers = null, $user = null, string $ext = 'xlsx'): TestResponse
    {
        return $this->actingAs($user ?? $this->itUser())->post('/api/v1/import/batches', [
            'template_type' => $type, 'file' => $this->templateFile($type, $rows, $headers, $ext),
        ], ['Accept' => 'application/json']);
    }

    /** Calls run-slice until the staging statuses are left (or fails after 40 calls). */
    protected function validateBatch(int $id, $user = null): array
    {
        $user ??= $this->itUser();
        for ($i = 0; $i < 40; $i++) {
            $r = $this->actingAs($user)->postJson("/api/v1/import/batches/{$id}/run-slice")->assertOk();
            if ($r->json('data.slice_done')) {
                return $r->json('data');
            }
        }
        $this->fail('the batch never finished validating');
    }

    /** @return array<string, int> issue code => count of the batch */
    protected function issueCodes(int $batchId): array
    {
        return \Illuminate\Support\Facades\DB::table('import_issues')->where('import_batch_id', $batchId)->selectRaw('code, count(*) n')->groupBy('code')->pluck('n', 'code')->map(fn ($n) => (int) $n)->all();
    }
}
