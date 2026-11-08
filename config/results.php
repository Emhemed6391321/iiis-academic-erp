<?php

/*
 | Feature 005 (results, rounds, promotion): NON-ACADEMIC operational knobs only.
 | Pass marks, absence limits, repeat limits and every other academic value live in the versioned rule sets (Constitution II).
 */
return [
    'rollover' => [
        // A rollover starts only after a verified backup no older than this (research R7, FR-038).
        'backup_max_age_hours' => (int) env('ROLLOVER_BACKUP_MAX_AGE_HOURS', 24),
        // One HTTP "advance" call works for at most this long; the page polls until nothing is pending (no queue worker needed).
        'advance_max_millis' => (int) env('ROLLOVER_ADVANCE_MAX_MILLIS', 4000),
    ],
];
