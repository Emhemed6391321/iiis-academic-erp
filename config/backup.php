<?php

return [
    /*
     | Pre-deploy snapshot (feature 001). The snapshot directory lives OUTSIDE the project tree
     | so a release (git pull / cache clear) can never remove it.
     */
    'predeploy' => [
        'dir' => env('BACKUP_PREDEPLOY_DIR', '/var/backups/iiis_erp/predeploy'),
        // Retention: how many snapshots are kept. A floor of 5 is enforced here and by the service.
        'keep' => max(5, (int) env('BACKUP_PREDEPLOY_KEEP', 10)),
        'require_files' => true,
        // Free space must be at least (db + files size) * this ratio.
        'min_free_ratio' => 2.0,
    ],

    /*
     | Migration rehearsal on an isolated copy of the production database.
     | expected_data_migrations: tables whose row count may legitimately change in a release.
     */
    'rehearsal' => [
        'dir' => storage_path('app/rehearsal'),
        'expected_data_migrations' => [],
        // Migrations whose row deletions were reviewed and accepted: migration => [tables, reason].
        // Exempts ONLY losses attributed to that migration on those tables.
        'reviewed_row_deletions' => [
            '2026_10_27_000002_remove_official_stamp' => [
                'tables' => ['administrative_settings'],
                'reason' => 'إزالة إعداد الختم الرسمي (stamp_url) بقرار إلغاء الختم من النظام — شُحنت في 2.5.x',
            ],
        ],
    ],

    /*
     | Directories under storage/app/backups that retention may NEVER delete.
     */
    'protected_dirs' => ['vault_mirror'],
];
