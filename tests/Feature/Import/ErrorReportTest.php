<?php

namespace Tests\Feature\Import;

use App\Models\Import\ImportBatch;
use Illuminate\Support\Facades\DB;
use Shuchkin\SimpleXLSX;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsImportFixtures;
use ZipArchive;

/** T035 (US4): the downloadable error/warning report cites the original file rows, and a corrected file becomes a linked child batch. */
class ErrorReportTest extends AcademicTestCase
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

    private function row(int $i, bool $bad): array
    {
        return ['identity_national_id' => $bad ? '9' . $i : '2198' . str_pad((string) (30000000 + $i), 8, '0', STR_PAD_LEFT), 'legacy_study_number' => '309' . str_pad((string) (300000 + $i), 6, '0', STR_PAD_LEFT),
            'first_name' => 'يوسف', 'father_name' => 'أحمد', 'family_name' => 'القذافي' . $i, 'gender_code' => '1', 'birth_date' => '2002-03-03'];
    }

    /** 130 rows: 120 with a malformed national id (blockers), the rest clean. */
    private function validatedBatch(): array
    {
        $rows = [];
        foreach (range(1, 130) as $i) {
            $rows[] = $this->row($i, $i <= 120);
        }
        $id = $this->uploadRows('students', $rows)->assertStatus(201)->json('data.id');
        $this->validateBatch($id);

        return [$id, $rows];
    }

    public function test_the_xlsx_report_has_one_line_per_finding_with_the_original_row_numbers(): void
    {
        [$id] = $this->validatedBatch();
        $batch = ImportBatch::findOrFail($id);
        $this->assertSame(120, $batch->error_count);

        $r = $this->actingAs($this->itUser())->get("/api/v1/import/batches/{$id}/issues/report")->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $r->headers->get('Content-Type'));
        $path = $this->importTmp . '/report.xlsx';
        file_put_contents($path, $r->getContent());
        $xlsx = SimpleXLSX::parse($path);
        $this->assertNotFalse($xlsx);
        $rows = $xlsx->rows();

        $this->assertCount(121, $rows, 'a header and 120 findings');
        $this->assertSame(['رقم الصف في الملف الأصلي', 'العمود', 'رمز الملاحظة', 'الشدة', 'القيمة', 'الوصف'], array_map('strval', $rows[0]));
        $data = array_slice($rows, 1);
        $this->assertSame(range(2, 121), array_map(fn ($x) => (int) $x[0], $data), 'rows of the ORIGINAL file (header is row 1), in file order');
        $this->assertSame($batch->error_count + $batch->warning_count, count($data), 'equals the batch counters');
        foreach ($data as $line) {
            $this->assertSame('identity_national_id', $line[1]);
            $this->assertSame('E_NATIONAL_ID_FORMAT', $line[2]);
            $this->assertSame('خطأ حاجب', $line[3]);
            $this->assertStringContainsString('الصف ' . $line[0], $line[5]);
        }

        $zip = new ZipArchive();
        $zip->open($path);
        $this->assertMatchesRegularExpression('/<autoFilter ref="A1:F121"/', $zip->getFromName('xl/worksheets/sheet1.xml'), 'sortable and filterable');
        $zip->close();
    }

    public function test_warnings_and_batch_level_findings_are_in_the_report_too(): void
    {
        $row = $this->row(1, false);
        $row['legacy_study_number'] = '12';
        $file = $this->templateFile('students', [$row]);
        $copy = $this->importTmp . '/dup.xlsx';
        copy($file->getRealPath(), $copy);
        $user = $this->itUser();
        $first = $this->actingAs($user)->post('/api/v1/import/batches', ['template_type' => 'students', 'file' => $file], ['Accept' => 'application/json'])->json('data.id');
        $this->validateBatch($first, $user);
        $second = $this->actingAs($user)->post('/api/v1/import/batches', ['template_type' => 'students', 'file' => new \Illuminate\Http\UploadedFile($copy, 'dup.xlsx', null, null, true)], ['Accept' => 'application/json'])->json('data.id');
        $this->validateBatch($second, $user);

        $path = $this->importTmp . '/r2.xlsx';
        file_put_contents($path, $this->actingAs($user)->get("/api/v1/import/batches/{$second}/issues/report")->getContent());
        $rows = SimpleXLSX::parse($path)->rows();
        $this->assertCount(3, $rows);
        $byCode = collect(array_slice($rows, 1))->keyBy(fn ($r) => $r[2]);
        $this->assertSame('تحذير', $byCode['W_LEGACY_FORMAT'][3]);
        $this->assertSame('الملف كله', $byCode['W_DUP_FILE'][0]);
    }

    public function test_a_huge_report_is_streamed_as_csv_instead(): void
    {
        [$id] = $this->validatedBatch();
        config(['import.report_xlsx_max' => 10]);
        $r = $this->actingAs($this->itUser())->get("/api/v1/import/batches/{$id}/issues/report")->assertOk();
        $this->assertStringContainsString('text/csv', (string) $r->headers->get('Content-Type'));
        $body = $r->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $this->assertCount(121, array_filter(explode("\n", trim($body))), 'header + 120 findings');
    }

    public function test_the_original_file_downloads_unchanged_and_the_download_is_audited(): void
    {
        [$id] = $this->validatedBatch();
        $batch = ImportBatch::findOrFail($id);

        $r = $this->actingAs($this->itUser())->get("/api/v1/import/batches/{$id}/original")->assertOk();
        $this->assertSame($batch->file_sha256, hash('sha256', $r->streamedContent()), 'FR-038: the bytes that were uploaded');
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('system_audit_trails')->where('event_type', 'IMPORT_ORIGINAL_DOWNLOADED')->count());
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA))->get("/api/v1/import/batches/{$id}/original")->assertStatus(403);
    }

    public function test_the_report_needs_the_view_permission(): void
    {
        [$id] = $this->validatedBatch();
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA))->get("/api/v1/import/batches/{$id}/issues/report")->assertStatus(403);
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'))->get("/api/v1/import/batches/{$id}/issues/report")->assertOk();
    }

    public function test_resubmit_creates_a_linked_child_batch_and_leaves_the_parent_untouched(): void
    {
        [$parentId, $rows] = $this->validatedBatch();
        $parentBefore = DB::table('import_batches')->where('id', $parentId)->first();

        // corrected file: the 120 bad national ids are fixed
        $fixed = array_map(fn ($i) => $this->row($i, false), range(1, 130));
        $file = $this->templateFile('students', $fixed);
        $r = $this->actingAs($this->itUser())->post("/api/v1/import/batches/{$parentId}/resubmit", ['file' => $file, 'template_type' => 'marks'], ['Accept' => 'application/json'])->assertStatus(201);

        $childId = $r->json('data.id');
        $this->assertNotSame($parentId, $childId);
        $this->assertSame($parentId, $r->json('data.parent_batch_id'));
        $this->assertSame('students', $r->json('data.template_type'), 'the type comes from the parent, not the request');
        $this->assertSame('parsed', $r->json('data.status'));

        $this->assertEquals($parentBefore, DB::table('import_batches')->where('id', $parentId)->first(), 'parent batch row identical');
        $this->assertSame(130, DB::table('import_rows')->where('import_batch_id', $parentId)->count());
        $this->assertSame(120, DB::table('import_issues')->where('import_batch_id', $parentId)->count());
        $this->assertSame(0, DB::table('import_issues')->where('import_batch_id', $childId)->count(), 'nothing validated yet for the child');

        $final = $this->validateBatch($childId);
        $this->assertSame('validated', $final['status']);
        $this->assertSame(0, $final['error_count']);
        $this->assertSame($parentId, $this->actingAs($this->itUser())->getJson("/api/v1/import/batches/{$childId}")->json('data.parent_batch_id'));
        $this->assertSame(120, DB::table('import_issues')->where('import_batch_id', $parentId)->count(), 'the parent report did not change');
    }

    public function test_a_bad_corrected_file_is_rejected_and_the_parent_stays_as_it_was(): void
    {
        [$parentId] = $this->validatedBatch();
        $headers = array_values(array_diff(\App\Services\Import\TemplateSpec::headers('students'), ['birth_date']));
        $file = $this->templateFile('students', [$this->row(1, false)], $headers);

        $r = $this->actingAs($this->itUser())->post("/api/v1/import/batches/{$parentId}/resubmit", ['file' => $file], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertStringContainsString('birth_date', $r->json('message'));
        $this->assertSame('validated', ImportBatch::findOrFail($parentId)->status);
        $this->assertSame(120, ImportBatch::findOrFail($parentId)->error_count);
    }

    public function test_a_batch_that_is_executing_cannot_be_resubmitted(): void
    {
        [$parentId] = $this->validatedBatch();
        DB::table('import_batches')->where('id', $parentId)->update(['status' => 'executing']);
        $this->actingAs($this->itUser())->post("/api/v1/import/batches/{$parentId}/resubmit", ['file' => $this->templateFile('students', [$this->row(1, false)])], ['Accept' => 'application/json'])
            ->assertStatus(409)->assertJsonPath('code', 'BATCH_BUSY');
    }
}
