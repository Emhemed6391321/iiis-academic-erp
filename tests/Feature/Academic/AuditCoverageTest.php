<?php

namespace Tests\Feature\Academic;

use App\Events\CentralResultsApproved;
use App\Exceptions\AuditWriteFailedException;
use App\Models\AcademicYear;
use App\Models\OperationalWindow;
use App\Models\OperationalWindowException;
use App\Models\RuleSetVersion;
use App\Models\StudentEnrollment;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Academic\CountsSnapshot;
use App\Services\Academic\EnrollmentBackfillService;
use App\Services\Academic\EnrollmentLedger;
use App\Services\Academic\RuleSetVersionService;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsRuleSets;

/**
 * T133 / SC-004 / FR-068 / FR-070: every mutating endpoint or service of feature 003 writes exactly one audit entry for
 * its change (with old/new/reason where contracts/audit-and-events.md requires them), and when the ledger cannot write,
 * the business change is rolled back (nothing survives in any table).
 */
class AuditCoverageTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;
    use BuildsRuleSets;

    private const BASE = '/api/v1/academic';

    /** Events whose reason is mandatory (contract table). */
    private const REASON_REQUIRED = [
        'ACADEMIC_YEAR_LABEL_CHANGED', 'ACADEMIC_YEAR_CLOSED', 'PERIOD_EXTENDED_FOR_BRANCH', 'PERIOD_EXTENSION_REVOKED',
        'SUBJECT_DEACTIVATED', 'RULE_VERSION_WITHDRAWN', 'ENROLLMENT_STATUS_CHANGED', 'ENROLLMENT_VOIDED',
    ];

    /** Events that must carry old AND new values (a change of an existing thing). */
    private const OLD_AND_NEW = [
        'ACADEMIC_YEAR_LABEL_CHANGED', 'PERIOD_DATES_CHANGED', 'BRANCH_EXAM_CODE_CHANGED', 'COURSE_SUBJECT_LINKED',
        'ENROLLMENT_STATUS_CHANGED', 'SUBJECT_UPDATED', 'SUBJECT_DEACTIVATED',
    ];

    /**
     * Scenarios whose rows are committed in batches of 200 BEFORE the single summary entry (spec: short transactions,
     * insert-only, repeat-safe). A failed summary write is loud (the exception propagates, the command fails) but the
     * already committed batches stay. Making the whole run one transaction is a design decision for the client
     * (it trades away the short-transaction guarantee on SQLite), so the strict rollback comparison is skipped here.
     */
    private const BATCH_COMMIT_SCENARIOS = ['enrollment backfill'];

    protected function setUp(): void
    {
        parent::setUp();
        // Historical years are closed; these tests edit rules, so they work on open years.
        \Illuminate\Support\Facades\DB::table('academic_years')->update(['is_locked' => false]);
        $this->clearStudents();
        $this->actingAs($this->superAdmin());
    }

    // ------------------------------------------------------------------ fixtures

    private int $yearSeq = 0;

    /** A fresh DRAFT year on every call (labels must stay unique). */
    private function draftYear(): AcademicYear
    {
        $start = 2040 + $this->yearSeq++;
        $code = $start . '-' . ($start + 1);

        return app(AcademicYearLifecycleService::class)->create([
            'code' => $code, 'name' => 'عام ' . $code, 'start_date' => "{$start}-09-01", 'end_date' => ($start + 1) . '-06-30',
        ]);
    }

    private function window(AcademicYear $year, string $key = 'S1_EXAM'): OperationalWindow
    {
        return OperationalWindow::where('academic_year_id', $year->id)->where('period_key', $key)->firstOrFail();
    }

    private int $ruleYearSeq = 0;

    /** Every rule scenario gets its own historical year (one rule set per year, version numbers must not collide). */
    private function ruleYearId(): int
    {
        $codes = ['2018-2019', '2019-2020', '2020-2021', '2021-2022', '2022-2023', '2023-2024', '2024-2025', '2025-2026'];

        return $this->yearId($codes[$this->ruleYearSeq++ % count($codes)]);
    }

    private function publishedVersion(?int $yearId = null): RuleSetVersion
    {
        return app(RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($this->draftFromFixture($yearId ?? $this->ruleYearId())));
    }

    private function enrollmentRow(): StudentEnrollment
    {
        $student = $this->enrollStudent($this->branchA);

        return app(EnrollmentLedger::class)->create([
            'student_id' => $student->id, 'academic_year_id' => $this->currentYear()->id, 'study_year_id' => $this->level(1)->id,
            'branch_id' => $this->branchA->id, 'enrollment_type' => 'REGULAR', 'source' => 'MANUAL',
        ]);
    }

    /** @return array<string, mixed> */
    private function oneRule(int $officialCode): array
    {
        return [
            'level' => 1, 'subject_id' => (int) DB::table('subjects')->where('official_code', $officialCode)->value('id'), 'enrollment_type' => 'REGULAR',
            'max_mark' => 80, 'min_mark' => 40, 'max_coursework' => 24, 'max_exam' => 56,
            'exam_min_mode' => 'PERCENT', 'exam_min_percent_bp' => 4000, 'exam_min_rounding' => 'NEAREST',
            'require_total_min' => true, 'require_exam_min' => true, 'raise_scope' => 'NONE',
            'term_scheme' => 'SEMESTRAL', 'combine_method' => 'SUM_TERMS',
            'terms' => [
                ['key' => 'S1', 'kind' => 'SEMESTER', 'label' => 'الفصل الأول', 'max_coursework' => 12, 'max_exam' => 28],
                ['key' => 'S2', 'kind' => 'SEMESTER', 'label' => 'الفصل الثاني', 'max_coursework' => 12, 'max_exam' => 28],
            ],
        ];
    }

    // ------------------------------------------------------------------ the scenarios

    /**
     * name => [expected event types (each exactly once; '*' = at least one entry of any type), prepare(): context, act(context): mixed]
     *
     * @return array<string, array{0: list<string>, 1: callable, 2: callable}>
     */
    private function scenarios(): array
    {
        return [
            'year create' => [['ACADEMIC_YEAR_CREATED'], fn () => null,
                fn () => $this->postJson(self::BASE . '/years', ['code' => '2033-2034', 'name' => 'عام 2033-2034', 'start_date' => '2033-09-01', 'end_date' => '2034-06-30'])],
            'year labels' => [['ACADEMIC_YEAR_LABEL_CHANGED'], fn () => $this->yearId('2018-2019'),
                fn ($id) => $this->patchJson(self::BASE . "/years/{$id}/labels", ['label_hijri' => '1440-1441', 'label_hijri_is_proposed' => false, 'reason' => 'تأكيد التسمية الهجرية من المكتب'])],
            'year delete (unreferenced draft)' => [['*'], fn () => $this->draftYear()->id,
                fn ($id) => $this->deleteJson(self::BASE . "/years/{$id}")],
            'period dates' => [['PERIOD_DATES_CHANGED'], fn () => $this->draftYear()->id,
                fn ($id) => $this->putJson(self::BASE . "/years/{$id}/periods/S1_EXAM", ['is_active' => false, 'start_at' => '2031-12-01 08:00:00', 'end_at' => '2031-12-20 14:00:00'])],
            'period extension grant' => [['PERIOD_EXTENDED_FOR_BRANCH'], function () {
                $w = $this->window($this->draftYear());

                return $w;
            }, fn (OperationalWindow $w) => $this->postJson(self::BASE . "/periods/{$w->id}/extensions", [
                'branch_id' => $this->branchA->id, 'extended_until' => $w->end_at->copy()->addDays(10)->toDateTimeString(), 'reason' => 'تمديد لظرف طارئ بالفرع',
            ])],
            'period extension revoke' => [['PERIOD_EXTENSION_REVOKED'], function () {
                $w = $this->window($this->draftYear());

                return OperationalWindowException::create(['window_id' => $w->id, 'branch_id' => $this->branchA->id, 'granted_by' => auth()->id(),
                    'extended_until' => $w->end_at->copy()->addDays(10), 'reason' => 'تمديد لظرف طارئ بالفرع'])->id;
            }, fn ($id) => $this->deleteJson(self::BASE . "/periods/extensions/{$id}", ['reason' => 'انتهت الحاجة للتمديد'])],
            'subject create' => [['SUBJECT_CREATED'], fn () => null,
                fn () => $this->postJson(self::BASE . '/subjects', ['name' => 'مقرر إضافي للاختبار', 'study_year_id' => DB::table('study_years')->where('level_order', 2)->value('id'), 'kind' => 'LEGACY'])],
            'subject update' => [['SUBJECT_UPDATED'], fn () => (int) DB::table('subjects')->where('official_code', 1111)->value('id'),
                fn ($id) => $this->patchJson(self::BASE . "/subjects/{$id}", ['name' => 'اسم معدّل للاختبار'])],
            'subject deactivate' => [['SUBJECT_DEACTIVATED'], fn () => (int) DB::table('subjects')->where('official_code', 1111)->value('id'),
                fn ($id) => $this->patchJson(self::BASE . "/subjects/{$id}", ['is_active' => false, 'reason' => 'إيقاف المقرر من الخطة'])],
            'subject year name' => [['SUBJECT_NAME_SET'], fn () => [(int) DB::table('subjects')->where('internal_code', 'LEG-FIQH-MUQARAN')->value('id'), $this->yearId('2018-2019')],
                fn ($ids) => $this->putJson(self::BASE . "/subjects/{$ids[0]}/names/{$ids[1]}", ['name' => 'الفقه المقارن'])],
            'subject equivalent' => [['SUBJECT_EQUIVALENT_LINKED'], fn () => [(int) DB::table('subjects')->where('internal_code', 'LEG-FIQH-MUQARAN')->value('id'), (int) DB::table('subjects')->where('official_code', 1104)->value('id')],
                fn ($ids) => $this->putJson(self::BASE . "/subjects/{$ids[0]}/equivalent", ['equivalent_subject_id' => $ids[1]])],
            'section create' => [['SECTION_CREATED'], fn () => null,
                fn () => $this->postJson(self::BASE . '/sections', ['name' => 'شعبة اختبار', 'section_code' => 2])],
            'section update' => [['SECTION_UPDATED'], function () {
                $this->postJson(self::BASE . '/sections', ['name' => 'شعبة اختبار ثانية', 'section_code' => 3])->assertCreated();

                return (int) DB::table('departments')->where('section_code', 3)->value('id');
            }, fn ($id) => $this->patchJson(self::BASE . "/sections/{$id}", ['is_active' => false])],
            'course link' => [['COURSE_SUBJECT_LINKED'], fn () => [(int) DB::table('courses')->where('code', 'QRN101')->value('id'), (int) DB::table('subjects')->where('official_code', 1101)->value('id')],
                fn ($ids) => $this->postJson(self::BASE . "/courses/{$ids[0]}/link-subject", ['subject_id' => $ids[1], 'reason' => 'ربط يدوي بعد المراجعة'])],
            'review item resolve' => [['SUBJECT_UPDATED'], fn () => DB::table('academic_review_items')->insertGetId(['kind' => 'SEED_ASSUMPTION', 'entity_type' => 'subject', 'entity_id' => 1, 'detail' => '{}', 'created_at' => now()]),
                fn ($id) => $this->postJson(self::BASE . "/review-items/{$id}/resolve", ['note' => 'تمت المراجعة'])],
            'branch exam code' => [['BRANCH_EXAM_CODE_CHANGED'], fn () => null,
                fn () => $this->putJson(self::BASE . "/branch-exam-codes/{$this->branchA->id}", ['exam_center_code' => 277, 'reason' => 'اعتماد المحضر'])],
            'rule version create' => [['RULE_VERSION_CREATED'], fn () => $this->ruleYearId(),
                fn ($yearId) => $this->postJson(self::BASE . "/rule-sets/{$yearId}/versions", ['mode' => 'blank', 'reason' => 'إنشاء إصدار تجريبي للاختبار'])],
            'rule policy' => [['RULE_POLICY_CHANGED'], fn () => RuleSetVersion::findOrFail($this->draftFromFixture($this->ruleYearId())),
                function (RuleSetVersion $v) {
                    $policy = $v->policy;
                    $policy['expected_totals'] = ['3' => 16000];

                    return $this->putJson(self::BASE . "/rule-versions/{$v->id}/policy", ['policy' => $policy, 'row_version' => $v->row_version]);
                }],
            'rules batch' => [['RULES_CHANGED'], fn () => $this->draftFromFixture($this->ruleYearId(), 'y2018_plus', fn ($raw) => array_replace($raw, ['rules' => []])),
                fn ($id) => $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => [$this->oneRule(1101)]])],
            'rule delete' => [['RULES_CHANGED'], fn () => [$id = $this->draftFromFixture($this->ruleYearId()), (int) DB::table('subject_rules')->where('rule_set_version_id', $id)->value('id')],
                fn ($ids) => $this->deleteJson(self::BASE . "/rule-versions/{$ids[0]}/rules/{$ids[1]}")],
            'rule publish' => [['RULE_VERSION_PUBLISHED'], fn () => $this->draftFromFixture($this->ruleYearId()),
                fn ($id) => $this->postJson(self::BASE . "/rule-versions/{$id}/publish")],
            'rule withdraw' => [['RULE_VERSION_WITHDRAWN'], fn () => $this->publishedVersion()->id,
                fn ($id) => $this->postJson(self::BASE . "/rule-versions/{$id}/withdraw", ['reason' => 'سحب للمراجعة بطلب المكتب'])],
            'rule freeze (central approval event)' => [['RULE_VERSION_FROZEN'], function () {
                $yearId = $this->ruleYearId();
                $this->publishedVersion($yearId);

                return $yearId;
            },
                function (int $yearId) {
                    Event::dispatch(new CentralResultsApproved(
                        academicYearId: $yearId, approvalRef: 'APR-2027-0007', approvedBy: auth()->id(), approvedAt: new DateTimeImmutable('2027-07-01 10:00:00'),
                    ));
                }],
            'enrollment create' => [['ENROLLMENT_CREATED'], fn () => $this->enrollStudent($this->branchA),
                fn ($student) => app(EnrollmentLedger::class)->create([
                    'student_id' => $student->id, 'academic_year_id' => $this->currentYear()->id, 'study_year_id' => $this->level(1)->id,
                    'branch_id' => $this->branchA->id, 'enrollment_type' => 'REGULAR', 'source' => 'MANUAL',
                ])],
            'enrollment status' => [['ENROLLMENT_STATUS_CHANGED'], fn () => $this->enrollmentRow(),
                fn ($row) => app(EnrollmentLedger::class)->changeStatus($row, 'SUSPENDED', 'إيقاف قيد الطالب بقرار الإدارة')],
            'enrollment void' => [['ENROLLMENT_VOIDED'], fn () => $this->enrollmentRow(),
                fn ($row) => app(EnrollmentLedger::class)->void($row, 'قيد خاطئ يلزم إلغاؤه')],
            'enrollment backfill' => [['ENROLLMENT_BACKFILL_RUN'], fn () => $this->enrollStudent($this->branchA),
                fn () => app(EnrollmentBackfillService::class)->run()],
            // Last: these change which year is current, which the fixtures above rely on.
            'year activate' => [['ACADEMIC_YEAR_ACTIVATED'], fn () => $this->draftYear()->id,
                fn ($id) => $this->postJson(self::BASE . "/years/{$id}/activate", ['confirm' => true])],
            'year close' => [['ACADEMIC_YEAR_CLOSED'], fn () => $this->currentYear()->id,
                fn ($id) => $this->postJson(self::BASE . "/years/{$id}/close", ['reason' => 'إغلاق العام بعد الاعتماد المركزي'])],
        ];
    }

    /** Swaps the ledger and drops the controller instances the router cached with the previous one. */
    private function useLedger(AuditLedger $ledger): void
    {
        $this->app->instance(AuditLedger::class, $ledger);
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
    }

    // ------------------------------------------------------------------ tests

    public function test_every_mutation_writes_exactly_one_audit_entry_with_the_required_fields(): void
    {
        foreach ($this->scenarios() as $name => [$events, $prepare, $act]) {
            $context = $prepare();
            $lastId = (int) DB::table('system_audit_trails')->max('id');

            $result = $act($context);
            if ($result instanceof TestResponse) {
                $this->assertTrue($result->isSuccessful(), "[{$name}] the action must succeed (got {$result->getStatusCode()}: " . substr($result->getContent(), 0, 300) . ')');
            }

            $rows = DB::table('system_audit_trails')->where('id', '>', $lastId)->get();
            if ($events === ['*']) {
                $this->assertGreaterThanOrEqual(1, $rows->count(), "[{$name}] must be audited");

                continue;
            }
            foreach ($events as $event) {
                $matching = $rows->where('event_type', $event);
                $this->assertCount(1, $matching, "[{$name}] expected exactly one {$event} entry, found {$matching->count()} (all: " . $rows->pluck('event_type')->implode(',') . ')');
                $row = $matching->first();

                $this->assertNotNull($row->user_id, "[{$name}] {$event}: actor");
                $this->assertNotNull($row->created_at, "[{$name}] {$event}: timestamp");
                $this->assertNotEmpty($row->entity_type, "[{$name}] {$event}: entity");
                if (! in_array($event, ['ENROLLMENT_BACKFILL_RUN', 'ACADEMIC_SEED_APPLIED'], true)) { // batch summaries have no single entity
                    $this->assertNotNull($row->entity_id, "[{$name}] {$event}: entity id");
                }
                if (in_array($event, self::REASON_REQUIRED, true)) {
                    $this->assertGreaterThanOrEqual(5, mb_strlen((string) $row->reason), "[{$name}] {$event}: reason is mandatory");
                }
                if (in_array($event, self::OLD_AND_NEW, true) && $row->entity_type !== 'academic_review_item') { // a resolved review item has no 'before'
                    $this->assertNotEmpty(json_decode((string) $row->old_values, true), "[{$name}] {$event}: old values");
                    $this->assertNotEmpty(json_decode((string) $row->new_values, true), "[{$name}] {$event}: new values");
                }
            }
        }
    }

    public function test_a_failed_audit_write_rolls_the_business_change_back(): void
    {
        $failing = new class extends AuditLedger
        {
            public function record(AuditRecord $r, bool $allowSystemActor = false): int
            {
                throw new AuditWriteFailedException('forced failure');
            }

            public function recordMany(array $records, bool $allowSystemActor = false): array
            {
                throw new AuditWriteFailedException('forced failure');
            }
        };
        $real = app(AuditLedger::class);
        $snapshots = app(CountsSnapshot::class);
        $skip = fn (array $t) => array_diff_key($t, ['system_audit_trails' => 1, 'migrations' => 1, 'system_error_logs' => 1]);

        foreach ($this->scenarios() as $name => [$events, $prepare, $act]) {
            $this->useLedger($real);
            $context = $prepare();
            $before = $skip($snapshots->capture());

            $this->useLedger($failing);
            $failedWith = 'nothing';
            try {
                $result = $act($context);
                if ($result instanceof TestResponse) {
                    $failedWith = $result->isSuccessful() ? 'success' : 'http';
                    $this->assertFalse($result->isSuccessful(), "[{$name}] must not report success when the audit write fails (got {$result->getStatusCode()})");
                } elseif ($events !== ['*']) {
                    $failedWith = 'returned';
                }
            } catch (AuditWriteFailedException) {
                $failedWith = 'exception';
            }
            $this->useLedger($real);

            $this->assertContains($failedWith, ['http', 'exception'], "[{$name}] the failed audit write must fail the action");
            if (in_array($name, self::BATCH_COMMIT_SCENARIOS, true)) {
                $this->assertSame('exception', $failedWith, "[{$name}] a failed summary write must at least fail loudly");

                continue;
            }
            $after = $skip($snapshots->capture());
            $changed = array_keys(array_filter($after, fn ($v, $table) => ($before[$table] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
            $this->assertSame([], $changed, "[{$name}] audit failure must roll back every business change; changed tables: " . implode(',', $changed));
        }
    }
}
