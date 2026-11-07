<?php

use App\Services\Academic\RulePackSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Feature 003 / data-model 4.1 step 08 / T087: one DRAFT rule-set version per academic year from database/data/academic/rulepack_*.php
 * plus the reference simulation case. Insert-only and idempotent: a year that already owns a version is skipped, nothing is
 * published, nothing existing is updated or deleted. Uncertain values become SEED_ASSUMPTION review items.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(RulePackSeeder::class)->run();
    }

    public function down(): void
    {
        // Additive seed: rule sets, versions and rules are academic records and are never deleted by a rollback.
    }
};
