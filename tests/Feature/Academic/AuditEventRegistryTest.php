<?php

namespace Tests\Feature\Academic;

use Tests\TestCase;

/** T005 / contracts/audit-and-events.md section 1: every event type used by 003 is registered in config/audit.php. */
class AuditEventRegistryTest extends TestCase
{
    private const EVENTS = [
        'ACADEMIC_YEAR_CREATED', 'ACADEMIC_YEAR_LABEL_CHANGED', 'ACADEMIC_YEAR_ACTIVATED', 'ACADEMIC_YEAR_CLOSED',
        'PERIOD_DATES_CHANGED', 'PERIOD_EXTENDED_FOR_BRANCH', 'PERIOD_EXTENSION_REVOKED',
        'SUBJECT_CREATED', 'SUBJECT_UPDATED', 'SUBJECT_DEACTIVATED', 'SUBJECT_NAME_SET', 'SUBJECT_EQUIVALENT_LINKED',
        'COURSE_SUBJECT_LINKED', 'BRANCH_EXAM_CODE_CHANGED',
        'RULE_VERSION_CREATED', 'RULE_POLICY_CHANGED', 'RULES_CHANGED', 'RULE_VERSION_PUBLISHED',
        'RULE_VERSION_WITHDRAWN', 'RULE_VERSION_FROZEN',
        'ENROLLMENT_CREATED', 'ENROLLMENT_STATUS_CHANGED', 'ENROLLMENT_VOIDED', 'ENROLLMENT_BACKFILL_RUN',
        'ACADEMIC_SEED_APPLIED',
    ];

    /** Events whose contract row says the reason is mandatory. */
    private const REASON_REQUIRED = [
        'ACADEMIC_YEAR_LABEL_CHANGED', 'ACADEMIC_YEAR_CLOSED', 'PERIOD_EXTENDED_FOR_BRANCH', 'PERIOD_EXTENSION_REVOKED',
        'SUBJECT_DEACTIVATED', 'RULE_VERSION_WITHDRAWN', 'ENROLLMENT_STATUS_CHANGED', 'ENROLLMENT_VOIDED',
    ];

    public function test_every_003_event_type_is_registered(): void
    {
        $registered = (array) config('audit.events', []);

        $this->assertSame([], array_values(array_diff(self::EVENTS, $registered)));
    }

    public function test_mandatory_reason_events_are_listed_for_the_ledger(): void
    {
        $reasonRequired = (array) config('audit.reason_required_events', []);

        $this->assertSame([], array_values(array_diff(self::REASON_REQUIRED, $reasonRequired)));
    }
}
