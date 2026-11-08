<?php

/*
 | Reports & statistics (feature 008). Operational limits only: no academic number lives here (Principle II).
 | The top-N and the tie style come from the report year's policy (policy.reports.top_students_count / tie_mode);
 | `tie_mode` below is only the fallback when a year has none. Editable runtime values (outlier threshold, export cap,
 | periodic due days) live in `report_settings`; these are their defaults.
 */
return [
    'cache_ttl' => 600,
    'export_row_cap' => 20000,
    'outlier_threshold' => 30,
    'top_students_fallback' => 10, // used ONLY for a year with no published rule set; the real N is policy.reports.top_students_count
    'tie_mode' => 'DENSE', // DENSE (1,2,2,3) | COMPETITION (1,2,2,4) | EXACT_N
    'periodic_due_days' => 30,
    'rebuild_batch' => 500,
    'inline_rebuild' => true, // events try ONE in-process rebuild; false = only mark STALE and let the scheduled command do it
    'list_page_max' => 200,

    // benchmark thresholds in milliseconds: [internal target, acceptance ceiling]
    'bench_target_ms' => [
        'comparison' => [1500, 10000],
        'branch' => [500, 3000],
        'export' => [20000, 20000],
    ],
];
