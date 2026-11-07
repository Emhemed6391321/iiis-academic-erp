<?php

use App\Services\Academic\ReviewItemRecorder;
use App\Services\Academic\YearLifecycleMapper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 003 / data-model 4.1 step 03 / FR-003: insert the historical years that are missing (insert-if-missing by
 * code or label_gregorian; existing rows are never modified). Idempotent: a second run inserts nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('academic_years') || ! Schema::hasColumn('academic_years', 'lifecycle')) {
            return;
        }

        $inserted = 0;
        foreach (require database_path('data/academic/years.php') as $year) {
            $exists = DB::table('academic_years')
                ->where('code', $year['label'])->orWhere('label_gregorian', $year['label'])->exists();
            if ($exists) {
                continue;
            }

            [$start, $end] = explode('-', $year['label']);
            $mirror = YearLifecycleMapper::mirror($year['lifecycle']);
            DB::table('academic_years')->insert([
                'code' => $year['label'],
                'name' => $year['label'] . 'م',
                'start_date' => $start . '-09-01',
                'end_date' => $end . '-06-30',
                'is_current' => $mirror['is_current'],
                'is_locked' => $mirror['is_locked'],
                'status' => $mirror['status'],
                'lifecycle' => $year['lifecycle'],
                'label_gregorian' => $year['label'],
                'label_hijri' => $year['hijri'],
                'label_hijri_is_proposed' => true,
                'is_historical' => true,
                'notes' => 'عام تاريخي مبذور (هجري مقترح يحتاج تأكيد المكتب)',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $inserted++;
        }

        if ($inserted > 0) {
            app(ReviewItemRecorder::class)->record('SEED_ASSUMPTION', 'academic_years_seed', null, [
                'inserted' => $inserted,
                'assumption' => 'تواريخ البداية والنهاية تقريبية (1 سبتمبر - 30 يونيو) والتسمية الهجرية مقترحة',
            ]);
        }
    }

    public function down(): void
    {
        // Additive seed: never deleted by a rollback (historical records).
    }
};
