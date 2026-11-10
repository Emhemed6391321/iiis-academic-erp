<?php

/*
 | Releases from this version on are recorded in the changelog but NOT shown in the updates screen or the sidebar version
 | (owner decision 2026-11-10). Empty: every release is shown. To show them later, clear the value and run the seeder again:
 |   php artisan db:seed --class=SystemChangelogSeeder --force
 */
return [
    'hold_from_version' => env('CHANGELOG_HOLD_FROM_VERSION'),
];
