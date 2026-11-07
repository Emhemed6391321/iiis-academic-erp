<?php

/*
 | Feature 003 (academic structure and rules): NON-ACADEMIC operational knobs only.
 | Marks, limits, percentages and any other academic value live in the versioned rule sets (Constitution II).
 */
return [
    // Enrollment backfill commits in short transactions of this many students (single-writer SQLite).
    'backfill' => [
        'chunk_size' => (int) env('ACADEMIC_BACKFILL_CHUNK_SIZE', 200),
        // Nightly `enrollments:backfill --since` safety net runs inside this local-time window.
        'nightly_window' => ['from' => '02:00', 'to' => '04:00'],
    ],

    // Feature flag: legacy progression also writes the enrollment ledger (SC-007). Default on.
    'enrollment_ledger_on_promotion' => (bool) env('ACADEMIC_ENROLLMENT_LEDGER_ON_PROMOTION', true),
];
