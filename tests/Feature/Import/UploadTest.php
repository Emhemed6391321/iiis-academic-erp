<?php

namespace Tests\Feature\Import;

use App\Models\Import\ImportBatch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsImportFixtures;
use ZipArchive;

/** T029 (+ the template-version rules of T021): the upload creates a staging batch, keeps the original private, and refuses bad files before any processing. */
class UploadTest extends AcademicTestCase
{
    use BuildsImportFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareImport();
    }

    protected function tearDown(): void
    {
        $this->cleanImport();
        parent::tearDown();
    }

    private function studentRow(int $i, array $over = []): array
    {
        return $over + ['identity_national_id' => '2' . str_pad((string) (19800000000 + $i), 11, '0', STR_PAD_LEFT), 'legacy_study_number' => '30747' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
            'first_name' => 'أحمد', 'father_name' => 'علي', 'family_name' => 'الزروق' . $i, 'gender_code' => '1', 'birth_date' => '1998-04-12'];
    }

    private function stamp(UploadedFile $file, string $type, int $version): UploadedFile
    {
        $zip = new ZipArchive();
        $zip->open($file->getRealPath());
        $zip->addFromString('docProps/core.xml', '<?xml version="1.0"?><cp:coreProperties xmlns:cp="x"><cp:keywords>iiis-import-template;type=' . $type . ';version=' . $version . '</cp:keywords></cp:coreProperties>');
        $zip->close();

        return $file;
    }

    public function test_a_multipart_upload_creates_a_batch_with_the_original_kept_privately_and_the_rows_staged(): void
    {
        $rows = array_map(fn ($i) => $this->studentRow($i), range(1, 6));
        $r = $this->uploadRows('students', $rows)->assertStatus(201);

        $data = $r->json('data');
        $this->assertSame('parsed', $data['status']);
        $this->assertMatchesRegularExpression('/^IMP-\d{4}-\d{4}$/', $data['public_no']);
        $this->assertNull($data['parent_batch_id']);
        $this->assertSame(6, DB::table('import_rows')->where('import_batch_id', $data['id'])->count());
        $this->assertSame('students', $data['template_type']);

        $batch = ImportBatch::findOrFail($data['id']);
        $this->assertStringStartsWith("imports/{$batch->id}/original.", $batch->original_file_path);
        $this->assertTrue(Storage::disk('local')->exists($batch->original_file_path));
        $this->assertSame(hash_file('sha256', Storage::disk('local')->path($batch->original_file_path)), $batch->file_sha256);
        $this->assertFalse(Storage::disk('public')->exists($batch->original_file_path), 'never under the public disk');
        $this->assertStringNotContainsString(public_path(), Storage::disk('local')->path($batch->original_file_path));

        $audit = DB::table('system_audit_trails')->where('event_type', 'IMPORT_UPLOADED')->first();
        $this->assertNotNull($audit);
        $this->assertSame((string) $batch->id, (string) $audit->entity_id);
        $this->assertSame($batch->file_sha256, json_decode($audit->payload, true)['sha256']);
    }

    public function test_the_original_row_numbers_are_kept_on_each_staged_row(): void
    {
        $id = $this->uploadRows('students', [$this->studentRow(1), $this->studentRow(2)])->json('data.id');
        $this->assertSame([2, 3], DB::table('import_rows')->where('import_batch_id', $id)->orderBy('id')->pluck('file_row_no')->map(fn ($n) => (int) $n)->all());
    }

    public function test_a_file_from_the_inbox_folder_is_registered_without_a_multipart_body(): void
    {
        $file = $this->templateFile('students', [$this->studentRow(1)]);
        copy($file->getRealPath(), config('import.inbox_path') . '/big-file.xlsx');

        $r = $this->actingAs($this->itUser())->postJson('/api/v1/import/batches', ['template_type' => 'students', 'inbox_file' => 'big-file.xlsx'])->assertStatus(201);
        $this->assertSame('big-file.xlsx', $r->json('data.original_file_name'));
        $this->assertTrue(is_file(config('import.inbox_path') . '/big-file.xlsx'), 'the inbox file itself is left alone');

        foreach (['../x.xlsx', 'nope.xlsx', '..\\..\\.env'] as $bad) {
            $this->actingAs($this->itUser())->postJson('/api/v1/import/batches', ['template_type' => 'students', 'inbox_file' => $bad])->assertStatus(422)->assertJsonPath('code', 'INBOX_FILE_NOT_FOUND');
        }
    }

    public function test_a_file_above_the_inline_threshold_waits_for_the_runner_and_shows_the_command(): void
    {
        config(['import.direct_parse_rows' => 3]);
        $r = $this->uploadRows('students', array_map(fn ($i) => $this->studentRow($i), range(1, 8)))->assertStatus(201);
        $this->assertSame('uploaded', $r->json('data.status'));
        $this->assertTrue($r->json('data.awaiting_run'));
        $this->assertStringContainsString('import:run ' . $r->json('data.id'), $r->json('data.artisan_command'));
        $this->assertSame(0, DB::table('import_rows')->where('import_batch_id', $r->json('data.id'))->count());
    }

    public function test_size_and_row_limits_are_refused(): void
    {
        config(['import.max_file_mb' => 0]);
        $this->uploadRows('students', [$this->studentRow(1)])->assertStatus(413)->assertJsonPath('code', 'FILE_TOO_LARGE');
        config(['import.max_file_mb' => 50, 'import.max_file_rows' => 3]);
        $this->uploadRows('students', array_map(fn ($i) => $this->studentRow($i), range(1, 9)))->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_ROWS');
        $this->assertSame(0, ImportBatch::count(), 'a refused file creates no batch');
    }

    public function test_an_unsupported_extension_or_a_missing_file_is_a_validation_error(): void
    {
        $txt = UploadedFile::fake()->createWithContent('x.txt', 'a,b');
        $this->actingAs($this->itUser())->post('/api/v1/import/batches', ['template_type' => 'students', 'file' => $txt], ['Accept' => 'application/json'])->assertStatus(422);
        $this->actingAs($this->itUser())->postJson('/api/v1/import/batches', ['template_type' => 'students'])->assertStatus(422);
        $this->actingAs($this->itUser())->postJson('/api/v1/import/batches', ['template_type' => 'nonsense', 'inbox_file' => 'a.xlsx'])->assertStatus(422);
    }

    public function test_upload_needs_the_upload_permission_and_a_branch_user_is_refused(): void
    {
        $file = fn () => $this->templateFile('students', [$this->studentRow(1)]);
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'))->post('/api/v1/import/batches', ['template_type' => 'students', 'file' => $file()], ['Accept' => 'application/json'])->assertStatus(403);
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA))->post('/api/v1/import/batches', ['template_type' => 'students', 'file' => $file()], ['Accept' => 'application/json'])->assertStatus(403);
        $this->assertSame(0, ImportBatch::count());
    }

    public function test_a_file_missing_a_required_column_is_rejected_before_any_row_is_staged_naming_the_column(): void
    {
        $headers = array_values(array_diff(\App\Services\Import\TemplateSpec::headers('students'), ['gender_code']));
        $r = $this->uploadRows('students', [$this->studentRow(1)], $headers)->assertStatus(422);
        $r->assertJsonPath('code', 'E_MISSING_COLUMN');
        $this->assertStringContainsString('gender_code', $r->json('message'));

        $batch = ImportBatch::firstOrFail();
        $this->assertSame('rejected', $batch->status);
        $this->assertSame(0, DB::table('import_rows')->count());
        $this->assertSame(['E_MISSING_COLUMN' => 1], $this->issueCodes($batch->id));
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'IMPORT_REJECTED')->count());
    }

    public function test_an_older_compatible_template_version_is_accepted_and_a_newer_one_is_refused(): void
    {
        $old = $this->stamp($this->templateFile('students', [$this->studentRow(1)]), 'students', 0);
        $r = $this->actingAs($this->itUser())->post('/api/v1/import/batches', ['template_type' => 'students', 'file' => $old], ['Accept' => 'application/json'])->assertStatus(201);
        $this->assertSame('parsed', $r->json('data.status'));
        $this->assertSame(0, $r->json('data.template_version'));

        $new = $this->stamp($this->templateFile('students', [$this->studentRow(2)]), 'students', 9);
        $this->actingAs($this->itUser())->post('/api/v1/import/batches', ['template_type' => 'students', 'file' => $new], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('code', 'E_TEMPLATE_VERSION');

        $wrongType = $this->stamp($this->templateFile('students', [$this->studentRow(3)]), 'marks', 1);
        $this->actingAs($this->itUser())->post('/api/v1/import/batches', ['template_type' => 'students', 'file' => $wrongType], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('code', 'E_TEMPLATE_VERSION');
    }

    public function test_a_csv_with_the_same_headers_is_accepted(): void
    {
        $r = $this->uploadRows('students', [$this->studentRow(1), $this->studentRow(2)], null, null, 'csv')->assertStatus(201);
        $this->assertSame('parsed', $r->json('data.status'));
        $this->assertSame(2, DB::table('import_rows')->where('import_batch_id', $r->json('data.id'))->count());
    }

    public function test_the_hidden_description_row_of_the_official_template_is_not_staged_as_data(): void
    {
        $header = \App\Services\Import\TemplateSpec::headers('students');
        $desc = array_map(fn ($c) => $c['ar'], array_values(\App\Services\Import\TemplateSpec::columns('students')));
        $path = $this->importTmp . '/withdesc.xlsx';
        $this->makeXlsx($path, [$header, $desc, array_map(fn ($h) => $this->studentRow(1)[$h] ?? null, $header)]);
        $file = new UploadedFile($path, 'withdesc.xlsx', null, null, true);

        $r = $this->actingAs($this->itUser())->post('/api/v1/import/batches', ['template_type' => 'students', 'file' => $file], ['Accept' => 'application/json'])->assertStatus(201);
        $this->assertSame(1, DB::table('import_rows')->where('import_batch_id', $r->json('data.id'))->count());
    }
}
