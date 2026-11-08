<?php

/*
 | Protected audit ledger configuration (feature 001).
 | AuditRecord rejects event types that are not listed in `events`.
 | Event types reserved for features 002-008 are listed here so they can be recorded from day one.
 */
return [
    'min_reason_length' => 5,

    // Events that must carry a real reason (>= min_reason_length characters).
    'reason_required_events' => [
        'GRADE_EDIT_AFTER_APPROVAL',
        'GRADE_UNLOCKED',
        'CORE_DATA_CHANGED',
        'RULESET_CHANGED',
        'DOCUMENT_REVOKED',
        'REGISTRATION_REQUIREMENTS_CHANGED',
        'FEATURE_SWITCH_CHANGED',
        'STUDENT_DELETED_PERMANENTLY',
        // feature 003 (academic structure and rules): mandatory reasons per contracts/audit-and-events.md
        'ACADEMIC_YEAR_LABEL_CHANGED',
        'ACADEMIC_YEAR_CLOSED',
        'PERIOD_EXTENDED_FOR_BRANCH',
        'PERIOD_EXTENSION_REVOKED',
        'SUBJECT_DEACTIVATED',
        'RULE_VERSION_WITHDRAWN',
        'ENROLLMENT_STATUS_CHANGED',
        'ENROLLMENT_VOIDED',
        // feature 004 (grade entry and staged approval)
        'SHEET_RETURNED',
        'UNLOCK_REQUESTED',
        'UNLOCK_REJECTED',
        'PERIOD_OVERRIDE_USED',
        'ACADEMIC_YEAR_GRADE_SYSTEM_SET', // decision M-5: the audited switch of a year's grade system
        // feature 005 US7: undoing, closing, reopening and exceptional decisions never go without a written reason
        'ROLLOVER_REVERTED',
        'ROLLOVER_CANCELLED',
        'ROLLOVER_EXCEPTIONAL_DECIDED',
        'ROLLOVER_MOVEMENT_OVERRIDE',
        'YEAR_CLOSED',
        'YEAR_REOPENED',
        'ACADEMIC_YEAR_REOPENED',
        // feature 007 (historical import): rejection, rollback and code-map changes always carry a reason
        'IMPORT_REJECTED',
        'IMPORT_ROLLED_BACK',
        'IMPORT_CODE_CHANGED',
    ],

    // Events that must name the approving user.
    'approver_required_events' => [
        'UNLOCK_APPROVED',
        'UNLOCK_REJECTED',
        'GRADE_UNLOCKED',
        'CORE_DATA_CHANGED',
        'ADMIN_DECISION_ISSUED',
        'IMPORT_APPROVED',
    ],

    // Events that must reference an administrative / unlock request number.
    'request_no_required_events' => [
        'UNLOCK_APPROVED',
        'UNLOCK_REJECTED',
        'GRADE_UNLOCKED',
        'CORE_DATA_CHANGED',
        'ADMIN_DECISION_ISSUED',
    ],

    'events' => [
        // 001 safety foundation
        'DELETION_BLOCKED',
        'STUDENT_DELETED_PERMANENTLY',
        'PREDEPLOY_BACKUP_CREATED',
        'PREDEPLOY_BACKUP_FAILED',
        'AUDIT_CHAIN_BROKEN',
        'APPEND_ONLY_SUSPENDED',
        'SECURE_FILE_ACCESSED',
        'UNAUTHORIZED_FILE_ACCESS_ATTEMPT',
        'LEGACY_FILES_MIGRATED',
        'LEGACY_FILES_MIGRATION_ROLLED_BACK',
        'GRADE_UPDATED',
        'GRADE_APPROVED',
        'GRADE_EDIT_AFTER_APPROVAL',
        'GRADE_UNLOCKED',
        'GRADE_BATCH_REJECTED',
        // reserved for 002-008
        'CORE_DATA_CHANGED',
        'RULESET_CHANGED',
        'DOCUMENT_REVOKED',
        'REGISTRATION_REQUIREMENTS_CHANGED',
        'FEATURE_SWITCH_CHANGED',
        // 002 registration fixes
        'STUDENT_REGISTERED',
        'REGISTRATION_ROUTED_EXCEPTIONAL',
        'STUDENT_CREATION_BLOCKED',
        'ADMIN_REQUEST_SUBMITTED',
        'ADMIN_DECISION_ISSUED',
        'DEADLINE_ALERT_SENT',
        // feature 003 (academic structure and rules), contracts/audit-and-events.md section 1
        'ACADEMIC_YEAR_CREATED',
        'ACADEMIC_YEAR_LABEL_CHANGED',
        'ACADEMIC_YEAR_ACTIVATED',
        'ACADEMIC_YEAR_CLOSED',
        'PERIOD_DATES_CHANGED',
        'PERIOD_EXTENDED_FOR_BRANCH',
        'PERIOD_EXTENSION_REVOKED',
        'SUBJECT_CREATED',
        'SUBJECT_UPDATED',
        'SUBJECT_DEACTIVATED',
        'SUBJECT_NAME_SET',
        'SUBJECT_EQUIVALENT_LINKED',
        'COURSE_SUBJECT_LINKED',
        'BRANCH_EXAM_CODE_CHANGED',
        'RULE_VERSION_CREATED',
        'RULE_POLICY_CHANGED',
        'RULES_CHANGED',
        'RULE_VERSION_PUBLISHED',
        'RULE_VERSION_WITHDRAWN',
        'RULE_VERSION_FROZEN',
        'RULE_VERSION_FIRST_USED',
        'ENROLLMENT_CREATED',
        'ENROLLMENT_STATUS_CHANGED',
        'ENROLLMENT_VOIDED',
        'ENROLLMENT_BACKFILL_RUN',
        'ACADEMIC_SEED_APPLIED',
        // feature 003 US1/US3 additions
        'ACADEMIC_YEAR_UPDATED',
        'SECTION_CREATED',
        'SECTION_UPDATED',
        // feature 003 US7: saved simulation cases (simulation and impact preview themselves write nothing)
        'SIMULATION_CASE_SAVED',
        'SIMULATION_CASE_DELETED',
        // feature 003 T133: the safe deletion of an unreferenced year is audited through the throwing ledger
        'ACADEMIC_YEAR_SAFE_DELETED',
        // feature 004 (grade entry and staged approval), tasks T004
        'MARK_ENTERED',
        'MARK_CHANGED',
        'SHEET_BRANCH_APPROVED',
        'SHEET_CENTRAL_APPROVED',
        'SHEET_RETURNED',
        'SHEET_REAPPROVED',
        'UNLOCK_REQUESTED',
        'UNLOCK_APPROVED',
        'UNLOCK_REJECTED',
        'CELL_RELOCKED',
        'SEAT_ISSUED',
        'CONFIDENTIAL_SET',
        'PERIOD_OVERRIDE_USED',
        // feature 004 US2: roster sync of an open sheet (late enrollments, exits)
        'SHEET_ROSTER_SYNCED',
        // feature 004 US5: the requester withdraws a pending single-cell unlock request
        'UNLOCK_CANCELLED',
        // feature 005 (results, rounds, promotion), tasks T004
        'RESULT_COMPUTED',
        'RESULT_STALE',
        'RESULT_RECOMPUTED',
        'RECOMPUTE_APPROVED',
        'RELEASE_BRANCH_READY',
        'RELEASE_CENTRAL_APPROVED',
        'RELEASE_ANNOUNCED',
        'ROUND_ASSIGNED',
        'ROUND_ASSIGNMENT_CANCELLED',
        'APPEAL_FILED',
        'APPEAL_REVIEWED',
        'APPEAL_DECIDED',
        'ENROLLMENT_CHANGE_REQUESTED',
        'ENROLLMENT_CHANGE_APPROVED',
        'ENROLLMENT_CHANGE_REJECTED',
        'ENROLLMENT_CHANGE_APPLIED',
        'ROLLOVER_PLANNED',
        'ROLLOVER_STARTED',
        'ROLLOVER_ITEM_DONE',
        'ROLLOVER_ITEM_ERROR',
        'ROLLOVER_COMPLETED',
        'ROLLOVER_REVERTED',
        'YEAR_CLOSED',
        'YEAR_REOPENED',
        // feature 005 US7 additions
        'ROLLOVER_PAUSED',
        'ROLLOVER_CANCELLED',
        'ROLLOVER_EXCEPTIONAL_DECIDED',
        'ROLLOVER_MOVEMENT_OVERRIDE',
        'ROLLOVER_OVERDUE_WARNED',
        'ACADEMIC_YEAR_REOPENED',
        // decision M-5: marks:set-grade-system (MARKS / LEGACY owner of an academic year)
        'ACADEMIC_YEAR_GRADE_SYSTEM_SET',
        // feature 007 (historical import), tasks T004. Granularity: one entry per import CHUNK (client decision C-1).
        'IMPORT_UPLOADED',
        'IMPORT_VALIDATED',
        'IMPORT_CODE_CHANGED',
        'IMPORT_APPROVED',
        'IMPORT_REJECTED',
        'IMPORT_STARTED',
        'IMPORT_CHUNK_COMMITTED',
        'IMPORT_CHUNK_FAILED',
        'IMPORT_COMPLETED',
        'IMPORT_ROLLED_BACK',
    ],
];
