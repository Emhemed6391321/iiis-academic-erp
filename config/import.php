<?php

/*
 | Historical import (feature 007). The module key `historical_import` is CLOSED until a super_admin opens it
 | (config/feature_modules.php). Nothing here runs by itself: an import only executes after a central user approves it.
 */
return [
    // Files up to this many rows may be parsed/validated/run inside one HTTP request slice; larger ones wait for `import:run`.
    'http_max_rows' => 5000,
    'direct_parse_rows' => 20000,
    'max_file_rows' => 100000,
    'max_file_mb' => 50,

    // run-slice (HTTP) is allowed only inside this window, Libya time, unless forced; small batches are always allowed.
    'allowed_hours' => ['from' => '20:00', 'to' => '06:00', 'timezone' => 'Africa/Tripoli'],

    // Rows per transaction. The runner doubles the size when a chunk takes < 100 ms and halves it above 400 ms.
    'chunk_default' => 500,
    'chunk_marks' => 1000,
    'chunk_min' => 100,
    'chunk_max' => 2000,
    'chunk_fast_ms' => 100,
    'chunk_slow_ms' => 400,
    'sleep_ms_between_chunks' => 50,

    // A runner whose heartbeat is older than this is considered dead and its lock may be reclaimed.
    'heartbeat_dead_seconds' => 120,

    'wal_checkpoint_every_chunks' => 50,

    // Drop-folder for files too big for the web upload limits (R3); files here are picked up by name.
    'inbox_path' => storage_path('app/private/imports/inbox'),
    // Normalised CSV spools (one per batch) live here; never inside public/.
    'spool_dir' => storage_path('app/private/imports/spool'),

    // The academic year whose numbering sequence new academic numbers continue from (Q-007b).
    'numbering_year_label' => '2026-2027',

    'template_types' => ['students', 'enrollments', 'marks'],
    'template_version' => 1,

    // Accepted upload formats and the first year / last year a historical file may talk about (E_FUTURE_YEAR).
    'upload_extensions' => ['xlsx', 'csv'],
    'year_min' => 2015,
    'year_max' => 2027,

    // Marks file vocabulary. Term and round codes of the template -> this system's keys; the term decides which
    // mark-sheet period keys count as "the same sheet" when looking for a live duplicate (empty prefix = any period).
    'rounds' => ['1' => 'FIRST', '2' => 'SECOND', '3' => 'SPECIAL', '4' => 'SUPPLEMENTARY'],
    'terms' => ['S1', 'S2', 'ANNUAL'],
    'term_period_prefixes' => ['S1' => ['S1_'], 'S2' => ['S2_'], 'ANNUAL' => ['']],
    'absence_flags' => ['0', 'A', 'B', 'C'],

    // Identity rules.
    'national_id_digits' => 12,
    'libyan_nationalities' => ['ليبي', 'ليبية', 'ليبيا', 'libyan', 'LY'],
    'legacy_number_lengths' => [9, 8],
    'name_similarity_min' => 0.90,
    'name_parts_min' => 3,

    // Findings up to this many go into an xlsx report; more are streamed as CSV.
    'report_xlsx_max' => 50000,

    // Approval and execution safety (FR-016, R7): a verified backup no older than this, free disk >= factor x database size, and the
    // approver MAY be the person who uploaded the file (K-6; require_separate_approver=true brings four-eyes back). The *_override values exist for tests only.
    'backup_max_age_minutes' => 60,
    'min_free_disk_factor' => 3,
    'require_separate_approver' => false, // K-6: the uploader may approve; set true to bring four-eyes back
    'db_size_override_bytes' => null,
    'free_disk_override_bytes' => null,

    // K-5: a student created by a historical import has its own status IMPORTED (مستورد); never GRADUATED, never active.
    'new_student_status' => 'IMPORTED',
    // SQL variables allowed in one bulk insert (SQLite >= 3.32 allows 32766).
    'max_sql_variables' => 30000,

    // Rows validated per transaction and the size of every live lookup (whereIn) batch.
    'parse_chunk' => 1000,
    'validate_chunk' => 500,
    'lookup_batch' => 1000,
];
