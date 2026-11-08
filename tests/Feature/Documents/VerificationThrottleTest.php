<?php

namespace Tests\Feature\Documents;

use Illuminate\Support\Facades\RateLimiter;

/** T040: the public verification is rate limited per client and globally. */
class VerificationThrottleTest extends DocumentsTestCase
{
    public function test_the_fifteen_per_minute_client_limit_answers_429(): void
    {
        $uuid = '00000000-0000-4000-8000-000000000000';
        for ($i = 0; $i < 15; $i++) {
            $this->get('/verify/' . $uuid)->assertOk();
        }
        $this->get('/verify/' . $uuid)->assertStatus(429);
    }

    public function test_the_global_ceiling_answers_429_whoever_asks(): void
    {
        config(['documents.verify_global_per_minute' => 2]);
        RateLimiter::clear('verify-global');
        $uuid = '00000000-0000-4000-8000-000000000000';
        $this->getJson('/api/v1/verify/' . $uuid)->assertStatus(404);
        $this->getJson('/api/v1/verify/' . $uuid)->assertStatus(404);
        $this->getJson('/api/v1/verify/' . $uuid)->assertStatus(429);
    }
}
