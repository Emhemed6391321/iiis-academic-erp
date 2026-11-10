<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicReviewItem;
use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\Subject;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;

/** T048 / contracts/api.md "الكتالوج والشُّعب": catalog.manage matrix, reasons, audit, no delete. */
class SubjectCatalogEndpointsTest extends AcademicTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Historical years are closed; these tests edit rules and names, so they work on open years.
        \Illuminate\Support\Facades\DB::table('academic_years')->update(['is_locked' => false]);
    }

    private function newSubject(): array
    {
        return ['name' => 'مقرر إضافي للاختبار', 'study_year_id' => DB::table('study_years')->where('level_order', 2)->value('id'), 'kind' => 'LEGACY'];
    }

    public function test_catalog_is_forbidden_without_permission_and_read_only_for_branch(): void
    {
        $this->actingAs($this->userWithRole('hq_it_office'));
        $this->getJson('/api/v1/academic/subjects')->assertForbidden();

        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));
        $this->getJson('/api/v1/academic/subjects')->assertOk();
        $this->postJson('/api/v1/academic/subjects', $this->newSubject())->assertForbidden();
    }

    public function test_create_legacy_subject_is_audited_and_duplicate_official_code_is_refused(): void
    {
        $this->actingAs($this->superAdmin());

        $this->postJson('/api/v1/academic/subjects', $this->newSubject())
            ->assertCreated()->assertJsonPath('status', 'success');
        $this->assertNotNull(DB::table('system_audit_trails')->where('event_type', 'SUBJECT_CREATED')->first());

        $this->postJson('/api/v1/academic/subjects', ['name' => 'مكرر', 'study_year_id' => 1, 'kind' => 'CURRENT', 'official_code' => 1101])
            ->assertStatus(422);
    }

    public function test_deactivation_needs_a_reason_and_no_delete_route_exists(): void
    {
        $this->actingAs($this->superAdmin());
        $id = Subject::where('official_code', 1111)->value('id');

        $this->patchJson('/api/v1/academic/subjects/' . $id, ['is_active' => false])->assertStatus(422);
        $this->patchJson('/api/v1/academic/subjects/' . $id, ['is_active' => false, 'reason' => 'إيقاف المقرر من الخطة'])
            ->assertOk()->assertJsonPath('data.is_active', false);

        $this->deleteJson('/api/v1/academic/subjects/' . $id)->assertStatus(405);
        $this->assertSame(1, Subject::where('id', $id)->count());
    }

    public function test_set_year_name_and_equivalent_are_audited(): void
    {
        $this->actingAs($this->superAdmin());
        $id = Subject::where('internal_code', 'LEG-FIQH-MUQARAN')->value('id');
        $yearId = AcademicYear::where('code', '2018-2019')->value('id');

        $this->putJson('/api/v1/academic/subjects/' . $id . '/names/' . $yearId, ['name' => 'الفقه المقارن'])->assertOk();
        $this->assertNotNull(DB::table('system_audit_trails')->where('event_type', 'SUBJECT_NAME_SET')->first());

        $equivalent = Subject::where('official_code', 1104)->value('id');
        $this->putJson('/api/v1/academic/subjects/' . $id . '/equivalent', ['equivalent_subject_id' => $equivalent])->assertOk();
        $this->assertSame($equivalent, (int) Subject::find($id)->equivalent_subject_id);
        $this->assertNotNull(DB::table('system_audit_trails')->where('event_type', 'SUBJECT_EQUIVALENT_LINKED')->first());
    }

    public function test_sections_add_and_disable_without_code_change(): void
    {
        $this->actingAs($this->superAdmin());

        $this->postJson('/api/v1/academic/sections', ['name' => 'شعبة اختبار', 'section_code' => 2])->assertCreated();
        $dept = DB::table('departments')->where('section_code', 2)->first();
        $this->assertNotNull($dept);

        $this->patchJson('/api/v1/academic/sections/' . $dept->id, ['is_active' => false])->assertOk();
        $this->assertSame(0, (int) DB::table('departments')->where('id', $dept->id)->value('is_active'));
    }

    public function test_manual_course_link_is_audited(): void
    {
        $this->actingAs($this->superAdmin());
        $course = Course::where('code', 'QRN101')->firstOrFail();
        $subject = Subject::where('official_code', 1101)->firstOrFail();

        $this->postJson('/api/v1/academic/courses/' . $course->id . '/link-subject', ['subject_id' => $subject->id, 'reason' => 'ربط يدوي بعد المراجعة'])
            ->assertOk();

        $this->assertSame($subject->id, $course->fresh()->subject_id);
        $this->assertNotNull(DB::table('system_audit_trails')->where('event_type', 'COURSE_SUBJECT_LINKED')->first());
    }

    public function test_review_items_list_is_permission_gated(): void
    {
        AcademicReviewItem::create(['kind' => 'SEED_ASSUMPTION', 'entity_type' => 'subject', 'entity_id' => 1, 'detail' => [], 'created_at' => now()]);

        $this->actingAs($this->userWithRole('hq_it_office'));
        $this->getJson('/api/v1/academic/review-items')->assertForbidden();

        $this->actingAs($this->superAdmin());
        $this->getJson('/api/v1/academic/review-items?kind=SEED_ASSUMPTION')->assertOk()->assertJsonPath('status', 'success');
    }
}
