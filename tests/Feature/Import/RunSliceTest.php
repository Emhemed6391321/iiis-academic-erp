<?php

namespace Tests\Feature\Import;

use App\Services\Import\RunnerLock;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsImportFixtures;

/** T034: the HTTP slice driver (<= 15 s) for small batches; big ones are refused with the ready-to-copy command. */
class RunSliceTest extends AcademicTestCase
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

    private function rows(int $n): array
    {
        return array_map(fn ($i) => ['identity_national_id' => '2198' . str_pad((string) (20000000 + $i), 8, '0', STR_PAD_LEFT), 'legacy_study_number' => '308' . str_pad((string) (200000 + $i), 6, '0', STR_PAD_LEFT),
            'first_name' => 'سالم', 'father_name' => 'عمر', 'family_name' => 'المصراتي' . $i, 'gender_code' => '2', 'birth_date' => '2001-02-02'], range(1, $n));
    }

    public function test_a_small_batch_completes_by_repeated_slices_even_outside_the_night_window(): void
    {
        config(['import.direct_parse_rows' => 2, 'import.chunk_default' => 4]);
        $now = now('Africa/Tripoli');
        config(['import.allowed_hours' => ['from' => $now->copy()->addHours(2)->format('H:i'), 'to' => $now->copy()->addHours(3)->format('H:i'), 'timezone' => 'Africa/Tripoli']]);
        $r = $this->uploadRows('students', $this->rows(10))->assertStatus(201);
        $this->assertSame('uploaded', $r->json('data.status'));

        $final = $this->validateBatch($r->json('data.id'));
        $this->assertSame('validated', $final['status']);
        $this->assertSame(100, $final['progress_percent']);
        $this->assertSame(10, DB::table('import_rows')->where('import_batch_id', $final['id'])->count());

        // nothing left to do: a further call is a harmless no-op
        $again = $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$final['id']}/run-slice")->assertOk();
        $this->assertTrue($again->json('data.slice_done'));
    }

    public function test_a_large_batch_is_refused_with_the_command_to_run_on_the_server(): void
    {
        config(['import.direct_parse_rows' => 2, 'import.http_max_rows' => 5]);
        $id = $this->uploadRows('students', $this->rows(9))->json('data.id');

        $r = $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id}/run-slice")->assertStatus(409);
        $r->assertJsonPath('code', 'TOO_LARGE_FOR_HTTP');
        $this->assertStringContainsString("import:run {$id}", $r->json('message'));
        $this->assertStringContainsString('--collect --uid=iiis --working-directory=' . base_path() . ' ', $r->json('message'));
        $this->assertStringContainsString("import:run {$id}", $r->json('data.artisan_command'));
        $this->assertSame('uploaded', DB::table('import_batches')->where('id', $id)->value('status'));
    }

    public function test_a_held_lock_answers_409(): void
    {
        config(['import.direct_parse_rows' => 2]);
        $id = $this->uploadRows('students', $this->rows(4))->json('data.id');
        $token = app(RunnerLock::class)->acquire(null, 'artisan:123');

        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id}/run-slice")->assertStatus(409)->assertJsonPath('code', 'LOCK_TAKEN');
        app(RunnerLock::class)->release($token);
        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id}/run-slice")->assertOk();
    }

    public function test_the_slice_needs_the_execute_permission_and_refuses_branch_users(): void
    {
        $id = $this->uploadRows('students', $this->rows(3))->json('data.id');
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'))->postJson("/api/v1/import/batches/{$id}/run-slice")->assertStatus(403);
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA))->postJson("/api/v1/import/batches/{$id}/run-slice")->assertStatus(403);
    }

    public function test_an_unknown_batch_is_a_404(): void
    {
        $this->actingAs($this->itUser())->postJson('/api/v1/import/batches/987654/run-slice')->assertStatus(404);
    }

    public function test_the_batch_endpoint_reports_status_progress_and_issue_counts(): void
    {
        $rows = $this->rows(4);
        $rows[1]['identity_national_id'] = '12';
        $id = $this->uploadRows('students', $rows)->json('data.id');
        $this->validateBatch($id);

        $r = $this->actingAs($this->itUser())->getJson("/api/v1/import/batches/{$id}")->assertOk();
        $this->assertSame('تحتوي أخطاء', $r->json('data.status_label'));
        $this->assertSame(1, $r->json('data.error_count'));
        $this->assertSame('E_NATIONAL_ID_FORMAT', $r->json('data.issue_counts.0.code'));
        $this->assertStringContainsString("import:run {$id}", $r->json('data.artisan_command'));

        $list = $this->actingAs($this->itUser())->getJson('/api/v1/import/batches?status=validated')->assertOk();
        $this->assertSame($id, $list->json('data.items.0.id'));
    }

    public function test_rows_come_filtered_and_paginated_with_their_findings_in_arabic(): void
    {
        $rows = $this->rows(6);
        $rows[2]['identity_national_id'] = '12';
        $rows[4]['legacy_study_number'] = '55';
        $id = $this->uploadRows('students', $rows)->json('data.id');
        $this->validateBatch($id);
        $get = fn (string $q) => $this->actingAs($this->itUser())->getJson("/api/v1/import/batches/{$id}/rows?{$q}")->assertOk();

        $this->assertSame(6, $get('')->json('data.total'));
        $this->assertSame(1, $get('status=invalid')->json('data.total'));
        $this->assertSame(1, $get('severity=warning')->json('data.total'));
        $this->assertSame(4, $get('severity=blocker&code=E_NATIONAL_ID_FORMAT')->json('data.items.0.file_row_no'), 'filters combine');
        $bad = $get('code=E_NATIONAL_ID_FORMAT')->json('data.items.0');
        $this->assertSame(4, $bad['file_row_no']);
        $this->assertSame('به أخطاء', $bad['status_label']);
        $this->assertSame('خطأ حاجب', $bad['issues'][0]['severity_label']);
        $this->assertStringContainsString('الصف 4', $bad['issues'][0]['message']);
        $this->assertSame(2, count($get('per_page=2')->json('data.items')));
        $this->assertSame(0, $get('match_status=conflict')->json('data.total'));
    }
}
