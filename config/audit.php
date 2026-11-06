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
    ],

    // Events that must name the approving user.
    'approver_required_events' => [
        'GRADE_UNLOCKED',
        'CORE_DATA_CHANGED',
        'ADMIN_DECISION_ISSUED',
    ],

    // Events that must reference an administrative / unlock request number.
    'request_no_required_events' => [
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
    ],
];
