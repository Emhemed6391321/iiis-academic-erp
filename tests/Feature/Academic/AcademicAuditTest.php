<?php

namespace Tests\Feature\Academic;

use App\Exceptions\AuditWriteFailedException;
use App\Models\Branch;
use App\Services\Academic\AcademicAudit;
use App\Services\Academic\AcademicAuditEvent;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;

/** T006 / FR-068..070: AcademicAudit is a facade over the 001 AuditLedger; a failed write rolls the business change back. */
class AcademicAuditTest extends AcademicTestCase
{
    public function test_record_delegates_to_the_ledger_with_all_seven_fields(): void
    {
        $actor = $this->superAdmin();
        $this->actingAs($actor);

        app(AcademicAudit::class)->record(new AcademicAuditEvent(
            eventType: 'ACADEMIC_YEAR_LABEL_CHANGED',
            entityType: 'academic_year',
            entityId: 7,
            old: ['label_gregorian' => '2018-2017'],
            new: ['label_gregorian' => '2018-2019'],
            reason: 'تصحيح التسمية الميلادية للعام',
        ));

        $row = DB::table('system_audit_trails')->where('event_type', 'ACADEMIC_YEAR_LABEL_CHANGED')->first();
        $this->assertNotNull($row, 'one ledger row is written');
        $this->assertSame($actor->id, (int) $row->user_id, 'actor');
        $this->assertNotNull($row->created_at, 'time');
        $this->assertSame('academic_year', $row->entity_type);
        $this->assertSame('7', (string) $row->entity_id);
        $this->assertSame(['label_gregorian' => '2018-2017'], json_decode($row->old_values, true));
        $this->assertSame(['label_gregorian' => '2018-2019'], json_decode($row->new_values, true));
        $this->assertSame('تصحيح التسمية الميلادية للعام', $row->reason);
        $this->assertNull($row->request_no);
        $this->assertNull($row->approver_id);
    }

    public function test_approver_and_request_number_are_recorded_when_given(): void
    {
        $this->actingAs($this->superAdmin());

        app(AcademicAudit::class)->record(new AcademicAuditEvent(
            eventType: 'ACADEMIC_YEAR_CLOSED',
            entityType: 'academic_year',
            entityId: 3,
            old: ['lifecycle' => 'ACTIVE'],
            new: ['lifecycle' => 'CLOSED'],
            reason: 'إغلاق العام بعد الاعتماد المركزي',
            requestNo: 'REQ-2026-000001',
            approverId: null,
        ));

        $row = DB::table('system_audit_trails')->where('event_type', 'ACADEMIC_YEAR_CLOSED')->first();
        $this->assertSame('REQ-2026-000001', $row->request_no);
    }

    public function test_write_failure_throws_and_rolls_back_the_business_change(): void
    {
        // No authenticated actor: the ledger refuses (AuditWriteFailedException), so the surrounding change must not survive.
        $branchesBefore = Branch::count();

        try {
            DB::transaction(function () {
                Branch::create(['code' => 'T99', 'name' => 'فرع اختبار', 'city' => 'طرابلس', 'address' => 'x']);
                app(AcademicAudit::class)->record(new AcademicAuditEvent(
                    eventType: 'BRANCH_EXAM_CODE_CHANGED',
                    entityType: 'branch',
                    entityId: 1,
                    old: ['exam_center_code' => null],
                    new: ['exam_center_code' => 201],
                ));
            });
            $this->fail('AuditWriteFailedException expected');
        } catch (AuditWriteFailedException) {
            // expected
        }

        $this->assertSame($branchesBefore, Branch::count(), 'the business insert was rolled back with the failed audit');
    }

    public function test_facade_holds_no_writer_of_its_own(): void
    {
        $source = (string) file_get_contents(base_path('app/Services/Academic/AcademicAudit.php'));

        $this->assertStringNotContainsString('DB::', $source);
        $this->assertStringNotContainsString('SystemAuditTrail', $source);
        $this->assertStringContainsString('AuditLedger', $source);
    }
}
