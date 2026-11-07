<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicYear;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;

/** T036 / contracts/api.md "الأعوام": permissions, envelope, reasons, 409 on references, branch users read-only. */
class AcademicYearEndpointsTest extends AcademicTestCase
{
    private function newDraft(string $code = '2029-2030'): array
    {
        $start = (int) substr($code, 0, 4);

        return ['code' => $code, 'name' => 'عام ' . $code, 'start_date' => "{$start}-09-01", 'end_date' => ($start + 1) . '-06-30'];
    }

    public function test_routes_are_forbidden_without_academic_years_manage(): void
    {
        $this->actingAs($this->userWithRole('hq_it_office'));

        $this->getJson('/api/v1/academic/years')->assertForbidden();
        $this->postJson('/api/v1/academic/years', $this->newDraft())->assertForbidden();
    }

    public function test_read_only_academic_roles_can_list_years_but_not_write(): void
    {
        // branch manager: rules.view + enrollments.view (no windows.view): the year pickers of the academic screens need the list
        foreach (['branch_manager', 'hq_exams_director', 'branch_exams_officer'] as $role) {
            $this->actingAs($this->userWithRole($role, $this->branchA));
            $years = $this->getJson('/api/v1/academic/years?include_historical=1')->assertOk()->json('data');
            $this->assertNotEmpty($years, $role);
            $this->assertArrayHasKey('is_historical', $years[0]);
            $this->postJson('/api/v1/academic/years', $this->newDraft('2031-2032'))->assertForbidden();
            $this->postJson('/api/v1/academic/years/1/activate', ['confirm' => true])->assertForbidden();
            $this->deleteJson('/api/v1/academic/years/1')->assertForbidden();
        }
    }

    public function test_branch_user_can_read_but_never_write(): void
    {
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));

        $this->postJson('/api/v1/academic/years', $this->newDraft())->assertForbidden();
    }

    public function test_list_hides_historical_years_unless_asked(): void
    {
        $this->actingAs($this->superAdmin());

        $default = $this->getJson('/api/v1/academic/years')->assertOk()->json('data');
        $this->assertNotContains('2018-2019', collect($default)->pluck('code')->all());

        $all = $this->getJson('/api/v1/academic/years?include_historical=1')->assertOk()->json('data');
        $this->assertContains('2018-2019', collect($all)->pluck('code')->all());
        $row = collect($all)->firstWhere('code', '2018-2019');
        $this->assertSame('CLOSED', $row['lifecycle']);
        $this->assertSame('1440-1441', $row['label_hijri']);
        $this->assertTrue($row['label_hijri_is_proposed']);
    }

    public function test_create_returns_draft_and_rejects_a_duplicate_label(): void
    {
        $this->actingAs($this->superAdmin());

        $this->postJson('/api/v1/academic/years', $this->newDraft())
            ->assertCreated()->assertJsonPath('status', 'success')->assertJsonPath('data.lifecycle', 'DRAFT');

        $dup = $this->newDraft('2029/2030');
        $dup['label_gregorian'] = '2029-2030';
        $this->postJson('/api/v1/academic/years', $dup)
            ->assertStatus(422)->assertJsonPath('status', 'error');
    }

    public function test_relabel_needs_a_reason_then_succeeds(): void
    {
        $this->actingAs($this->superAdmin());
        $id = AcademicYear::where('code', '2018-2019')->value('id');

        $this->patchJson("/api/v1/academic/years/{$id}/labels", ['label_hijri' => '1440-1441'])
            ->assertStatus(422)->assertJsonPath('status', 'error');

        $this->patchJson("/api/v1/academic/years/{$id}/labels", [
            'label_hijri' => '1440-1441', 'label_hijri_is_proposed' => false, 'reason' => 'تأكيد التسمية الهجرية من المكتب',
        ])->assertOk()->assertJsonPath('data.label_hijri_is_proposed', false);
    }

    public function test_activate_requires_confirm_and_close_requires_reason(): void
    {
        $this->actingAs($this->superAdmin());
        $draftId = $this->postJson('/api/v1/academic/years', $this->newDraft())->json('data.id');

        $this->postJson("/api/v1/academic/years/{$draftId}/activate", [])->assertStatus(422);
        $this->postJson("/api/v1/academic/years/{$draftId}/activate", ['confirm' => true])
            ->assertOk()->assertJsonPath('data.active.lifecycle', 'ACTIVE');

        $currentId = AcademicYear::where('code', '2026-2027')->value('id');
        $this->postJson("/api/v1/academic/years/{$currentId}/close", ['reason' => 'قصير'])->assertStatus(422);
        $this->postJson("/api/v1/academic/years/{$currentId}/close", ['reason' => 'إغلاق العام بعد الاعتماد المركزي'])
            ->assertOk()->assertJsonPath('data.lifecycle', 'CLOSED');
    }

    public function test_delete_of_a_year_with_references_is_refused_with_counts(): void
    {
        $this->actingAs($this->superAdmin());
        $yearId = AcademicYear::where('code', '2026-2027')->value('id');
        DB::table('grade_batches')->insert($this->gradeBatchRow($yearId));

        $response = $this->deleteJson("/api/v1/academic/years/{$yearId}");

        $response->assertStatus(409)->assertJsonPath('status', 'error');
        $this->assertNotEmpty($response->json('blockers'));
        $this->assertSame(1, AcademicYear::where('id', $yearId)->count(), 'nothing deleted');
    }

    /** @return array<string, mixed> */
    private function gradeBatchRow(int $yearId): array
    {
        $cols = array_flip(DB::getSchemaBuilder()->getColumnListing('grade_batches'));
        $row = ['academic_year_id' => $yearId, 'created_at' => now(), 'updated_at' => now()];
        foreach (['branch_id' => $this->branchA->id, 'study_year_id' => 1, 'department_id' => DB::table('departments')->value('id'), 'semester' => 1,
            'status' => 'DRAFT', 'name' => 'دفعة اختبار', 'batch_number' => 'B-TEST-1', 'batch_code' => 'B-TEST-1', 'user_id' => null] as $k => $v) {
            if (isset($cols[$k])) {
                $row[$k] = $v;
            }
        }

        return $row;
    }
}
