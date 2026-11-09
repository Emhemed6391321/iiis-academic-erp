<?php

/*
 | Temporary password gate for the new studies-and-exams screens while qualified staff test them after each release.
 | On by default in production: with no password hash set, nobody can unlock and the new screens stay closed.
 | Hash:  php artisan error-portal:hash   then put it in .env, in single quotes, as STUDIES_TEST_PASSWORD_HASH.
 | Lift the gate once acceptance is over:  STUDIES_TEST_GATE=false
 */
return [
    'enabled' => (bool) env('STUDIES_TEST_GATE', env('APP_ENV') === 'production'),
    'password_hash' => (string) env('STUDIES_TEST_PASSWORD_HASH', ''),
    'ttl_hours' => (int) env('STUDIES_TEST_GATE_TTL_HOURS', 8),
    'max_attempts' => 5,
    'decay_seconds' => 900,
];
