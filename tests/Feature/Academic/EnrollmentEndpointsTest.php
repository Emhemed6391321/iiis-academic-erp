<?php

namespace Tests\Feature\Academic;

use App\Models\StudentEnrollment;
use App\Services\Academic\EnrollmentBackfillService;
use App\Services\Academic\EnrollmentLedger;
use Illuminate\Support\Facades\Route;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;

/** T105 / contracts/api.md "سجل القيد": read-only, enrollments.view, branch isolation (404 not 403 for a foreign student). */
class EnrollmentEndpointsTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearStudents();
    }

    private const BASE = '/api/v1/academic';

    private function seedRows(): array
    {
        $a = $this->enrollStudent($this->branchA);
        $b = $this->enrollStudent($this->branchB);
        app(EnrollmentBackfillService::class)->run();

        return [$a, $b];
    }

    public function test_requires_the_enrollments_view_permission(): void
    {
        [$a] = $this->seedRows();
        $this->actingAs($this->userWithRole('hq_it_office'));

        $this->getJson(self::BASE . '/enrollments')->assertForbidden();
        $this->getJson(self::BASE . "/students/{$a->id}/enrollments")->assertForbidden();
        $this->getJson(self::BASE . '/enrollments/review')->assertForbidden();
    }

    public function test_branch_user_sees_only_their_branch(): void
    {
        $this->seedRows();
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));

        $res = $this->getJson(self::BASE . '/enrollments')->assertOk()->assertJsonPath('status', 'success');
        $this->assertCount(1, $res->json('data'));
        $this->assertSame($this->branchA->id, (int) $res->json('data.0.branch_id'));
        $this->assertNotEmpty($res->json('data.0.student_name'));

        // asking for the other branch explicitly still returns nothing of it
        $other = $this->getJson(self::BASE . '/enrollments?branch_id=' . $this->branchB->id)->assertOk();
        $this->assertCount(0, $other->json('data'));
    }

    public function test_central_user_sees_everything_and_filters_work(): void
    {
        $this->seedRows();
        $this->actingAs($this->userWithRole('hq_student_affairs'));

        $this->assertCount(2, $this->getJson(self::BASE . '/enrollments')->assertOk()->json('data'));
        $this->assertCount(1, $this->getJson(self::BASE . '/enrollments?branch_id=' . $this->branchB->id)->json('data'));
        $this->assertCount(2, $this->getJson(self::BASE . '/enrollments?year_id=' . $this->currentYear()->id . '&level=1&status=ENROLLED')->json('data'));
        $this->assertCount(0, $this->getJson(self::BASE . '/enrollments?status=SUSPENDED')->json('data'));
        $this->assertCount(0, $this->getJson(self::BASE . '/enrollments?level=2')->json('data'));
    }

    public function test_search_by_student_name_or_number(): void
    {
        [$a] = $this->seedRows();
        $this->actingAs($this->userWithRole('hq_student_affairs'));

        $this->assertCount(1, $this->getJson(self::BASE . '/enrollments?q=' . urlencode((string) $a->academic_number))->assertOk()->json('data'));
        $this->assertCount(2, $this->getJson(self::BASE . '/enrollments?q=' . urlencode('طالب'))->json('data'));
        $this->assertCount(0, $this->getJson(self::BASE . '/enrollments?q=zzzz-no-such')->assertOk()->json('data'));
        // two words found in two different name parts still match; a branch user never sees the other branch
        $two = $a->first_name . ' ' . $a->family_name;
        $this->assertCount(1, $this->getJson(self::BASE . '/enrollments?q=' . urlencode($two))->assertOk()->json('data'));
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));
        $this->assertCount(1, $this->getJson(self::BASE . '/enrollments?q=' . urlencode('طالب'))->assertOk()->json('data'));
    }

    public function test_student_history_is_branch_scoped_with_404_for_a_foreign_student(): void
    {
        [$a, $b] = $this->seedRows();
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));

        $this->getJson(self::BASE . "/students/{$a->id}/enrollments")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::BASE . "/students/{$b->id}/enrollments")->assertNotFound();
        $this->getJson(self::BASE . '/students/999999/enrollments')->assertNotFound();
    }

    public function test_history_includes_voided_rows(): void
    {
        [$a] = $this->seedRows();
        $this->actingAs($this->superAdmin());
        $row = StudentEnrollment::withoutGlobalScopes()->where('student_id', $a->id)->sole();
        app(EnrollmentLedger::class)->void($row, 'قيد خاطئ أُدخل بالخطأ');

        $res = $this->getJson(self::BASE . "/students/{$a->id}/enrollments")->assertOk();
        $this->assertTrue((bool) $res->json('data.0.voided'));
        $this->assertCount(1, $this->getJson(self::BASE . '/enrollments')->json('data'), 'the roster hides voided rows by default');
    }

    public function test_review_list_is_central_only(): void
    {
        $this->orphan($this->enrollStudent($this->branchA)->id, 'current_study_year_id');
        app(EnrollmentBackfillService::class)->run();

        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));
        $this->getJson(self::BASE . '/enrollments/review')->assertForbidden();

        $this->actingAs($this->userWithRole('hq_student_affairs'));
        $res = $this->getJson(self::BASE . '/enrollments/review')->assertOk();
        $this->assertCount(1, $res->json('data'));
        $this->assertSame('BACKFILL_EXCEPTION', $res->json('data.0.kind'));
    }

    public function test_there_are_no_write_endpoints(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (! str_contains($route->uri(), 'academic/enrollments') && ! preg_match('#academic/students/[^/]+/enrollments#', $route->uri())) {
                continue;
            }
            $this->assertSame(['GET', 'HEAD'], $route->methods(), $route->uri());
        }
        $this->actingAs($this->superAdmin());
        $this->postJson(self::BASE . '/enrollments', [])->assertStatus(405);
        $this->assertContains($this->deleteJson(self::BASE . '/enrollments/1')->getStatusCode(), [404, 405]);
        $this->assertContains($this->putJson(self::BASE . '/enrollments/1', [])->getStatusCode(), [404, 405]);
    }
}
