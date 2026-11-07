<?php

use App\Services\Academic\EnrollmentBackfillService;
use App\Services\Academic\EnrollmentLedger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 003 / data-model 4.1 step 11: one-time backfill of the enrollment ledger (calls the same service as the
 * enrollments:backfill command; chunked, ONE summary audit entry) and seeding of the promotion-hook flag.
 *
 * Insert-only: it never updates or deletes a student or any other existing row, and running it again creates nothing.
 * The flag academic.enrollment_ledger_on_promotion is seeded ON ('1', client decision M-12; this migration was not deployed
 * before that decision): the yearly progression writes the ledger. A missing row also counts as ON; a value somebody
 * already chose is never overwritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('student_enrollments') || ! Schema::hasTable('students')) {
            return;
        }

        if (Schema::hasTable('system_central_settings')
            && ! DB::table('system_central_settings')->where('setting_key', EnrollmentLedger::FLAG)->exists()) {
            DB::table('system_central_settings')->insert([
                'setting_key' => EnrollmentLedger::FLAG,
                'setting_value' => '1',
                'updated_at' => now(),
            ]);
        }

        app(EnrollmentBackfillService::class)->run();
    }

    public function down(): void
    {
        // Additive academic records: kept on rollback.
    }
};
