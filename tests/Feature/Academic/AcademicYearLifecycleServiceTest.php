<?php

namespace Tests\Feature\Academic;

use App\Contracts\Academic\YearCloseGuard;
use App\Exceptions\AuditWriteFailedException;
use App\Exceptions\Academic\AcademicYearException;
use App\Models\AcademicYear;
use App\Services\Academic\AcademicAudit;
use App\Services\Academic\AcademicYearLifecycleService;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;

/** T035 / FR-004, FR-005, FR-069, research R6: one lifecycle writer, mirrors kept in step, audited, rollback on audit failure. */
class AcademicYearLifecycleServiceTest extends AcademicTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->superAdmin());
    }

    private function service(): AcademicYearLifecycleService
    {
        return app(AcademicYearLifecycleService::class);
    }

    private function operationalYear(): AcademicYear
    {
        return AcademicYear::where('code', '2026-2027')->firstOrFail();
    }

    private function assertSingleActiveAndMirrorConsistent(): void
    {
        $rows = AcademicYear::all();
        $this->assertSame(1, $rows->where('lifecycle', 'ACTIVE')->count(), 'exactly one ACTIVE year');
        foreach ($rows as $y) {
            $expected = match ($y->lifecycle) {
                'ACTIVE' => [1, 0, 'ACTIVE'],
                'CLOSED' => [0, 1, 'LOCKED'],
                default => [0, 0, 'DRAFT'],
            };
            $this->assertSame($expected, [(int) $y->is_current, (int) $y->is_locked, $y->status], 'mirror of ' . $y->code);
        }
    }

    public function test_activating_a_draft_closes_the_previous_active_year_in_one_step(): void
    {
        $previous = $this->operationalYear();
        $draft = $this->service()->create(['code' => '2029-2030', 'name' => 'عام تجريبي', 'start_date' => '2029-09-01', 'end_date' => '2030-06-30']);
        $this->assertSame('DRAFT', $draft->lifecycle);

        $result = $this->service()->activate($draft);

        $this->assertSame('ACTIVE', $result['active']->lifecycle);
        $this->assertSame('CLOSED', $previous->fresh()->lifecycle);
        $this->assertSame('2026-2027', $result['closed']->code);
        $this->assertSingleActiveAndMirrorConsistent();
    }

    public function test_a_closed_year_cannot_be_reactivated(): void
    {
        $closed = AcademicYear::where('code', '2018-2019')->firstOrFail();
        $this->expectException(AcademicYearException::class);
        $this->expectExceptionMessage('مقفل');

        $this->service()->activate($closed);
    }

    public function test_activating_the_already_active_year_is_reported_not_repeated(): void
    {
        $result = $this->service()->activate($this->operationalYear());

        $this->assertTrue($result['already_active']);
        $this->assertNull($result['closed']);
    }

    public function test_audit_failure_rolls_the_activation_back(): void
    {
        $previous = $this->operationalYear();
        $draft = $this->service()->create(['code' => '2029-2030', 'name' => 'عام تجريبي', 'start_date' => '2029-09-01', 'end_date' => '2030-06-30']);
        $this->mock(AcademicAudit::class, function ($mock): void {
            $mock->shouldReceive('record')->andThrow(new AuditWriteFailedException('forced'));
        });

        try {
            $this->service()->activate($draft->fresh());
            $this->fail('audit failure must surface');
        } catch (AuditWriteFailedException) {
            // expected
        }

        $this->assertSame('ACTIVE', $previous->fresh()->lifecycle, 'previous year still active');
        $this->assertSame('DRAFT', $draft->fresh()->lifecycle, 'target still draft');
        $this->assertSame(1, (int) $previous->fresh()->is_current);
    }

    public function test_relabel_requires_a_reason_and_records_the_audit_entry(): void
    {
        $year = $this->operationalYear();
        try {
            $this->service()->relabel($year, ['label_gregorian' => '2026-2027', 'label_hijri' => '1448-1449'], '');
            $this->fail('reason is mandatory');
        } catch (AcademicYearException $e) {
            $this->assertStringContainsString('سبب', $e->getMessage());
        }

        $this->service()->relabel($year, ['label_gregorian' => '2026-2027', 'label_hijri' => '1448-1449', 'label_hijri_is_proposed' => false], 'تأكيد التسمية الهجرية من المكتب');

        $row = DB::table('system_audit_trails')->where('event_type', 'ACADEMIC_YEAR_LABEL_CHANGED')->latest('id')->first();
        $this->assertNotNull($row);
        $this->assertSame('تأكيد التسمية الهجرية من المكتب', $row->reason);
        $this->assertSame(0, (int) $year->fresh()->label_hijri_is_proposed);
    }

    public function test_relabel_rejects_a_gregorian_label_used_by_another_year(): void
    {
        $other = AcademicYear::where('code', '2018-2019')->firstOrFail();

        $this->expectException(AcademicYearException::class);
        $this->service()->relabel($this->operationalYear(), ['label_gregorian' => $other->label_gregorian], 'تصحيح التسمية');
    }

    public function test_non_consecutive_label_is_rejected(): void
    {
        $this->expectException(AcademicYearException::class);
        $this->expectExceptionMessage('متتاليتين');
        $this->service()->relabel($this->operationalYear(), ['label_gregorian' => '2026-2028'], 'تصحيح التسمية');
    }

    public function test_close_requires_reason_and_mirrors_locked_state(): void
    {
        $closed = $this->service()->close($this->operationalYear(), 'إغلاق العام بعد الاعتماد المركزي');

        $this->assertSame('CLOSED', $closed->lifecycle);
        $this->assertSame(1, (int) $closed->is_locked);
        $this->assertSame(0, (int) $closed->is_current);
        $this->assertSame('LOCKED', $closed->status);
    }

    public function test_a_bound_close_guard_can_veto_closing(): void
    {
        $this->app->instance(YearCloseGuard::class, new class implements YearCloseGuard {
            public function assertCanClose(AcademicYear $year): void
            {
                throw new AcademicYearException('YEAR_CLOSE_VETOED', 'لا يمكن إغلاق العام: نتائج غير معتمدة مركزياً.');
            }
        });

        $this->expectException(AcademicYearException::class);
        $this->expectExceptionMessage('نتائج غير معتمدة');
        $this->service()->close($this->operationalYear(), 'محاولة إغلاق للاختبار');
    }

    public function test_default_close_guard_allows_closing(): void
    {
        $closed = $this->service()->close($this->operationalYear(), 'إغلاق عام للاختبار الافتراضي');
        $this->assertSame('CLOSED', $closed->lifecycle);
    }

    public function test_legacy_create_route_goes_through_the_service_and_keeps_its_response(): void
    {
        $this->actingAs($this->superAdmin());

        $response = $this->postJson('/api/v1/settings/create-year', [
            'code' => '2030-2031', 'name' => 'عام اختباري', 'start_date' => '2030-09-01', 'end_date' => '2031-06-30',
            'copy_courses' => false,
        ]);

        $response->assertCreated()->assertJsonPath('status', 'success');
        $this->assertSame('DRAFT', AcademicYear::where('code', '2030-2031')->value('lifecycle'));
    }

    public function test_legacy_activate_and_lock_routes_keep_working_and_sync_the_mirror(): void
    {
        $this->actingAs($this->superAdmin());
        $draft = $this->service()->create(['code' => '2031-2032', 'name' => 'عام اختباري آخر', 'start_date' => '2031-09-01', 'end_date' => '2032-06-30']);

        $this->postJson('/api/v1/settings/activate-year', ['year_id' => $draft->id])
            ->assertOk()->assertJsonPath('status', 'success');
        $this->assertSingleActiveAndMirrorConsistent();

        $this->postJson('/api/v1/settings/lock-year', ['year_id' => $draft->id, 'lock_reason' => 'قفل للاختبار من الواجهة القديمة'])
            ->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame('CLOSED', $draft->fresh()->lifecycle);
        $this->assertSame(1, (int) $draft->fresh()->is_locked);
    }
}
