<?php

namespace App\Console\Commands;

use App\Services\Academic\EnrollmentBackfillService;
use Illuminate\Console\Command;

/**
 * enrollments:backfill - build the yearly enrollment ledger rows from the current student data (feature 003 US8).
 * Safe to repeat. --dry-run prints counts only; --since limits the scope to students created from that date
 * (the nightly safety net for registrations made while the registration hook was off, K-9).
 */
class EnrollmentsBackfill extends Command
{
    protected $signature = 'enrollments:backfill {--dry-run : عدّ فقط دون كتابة} {--since= : طلاب أُنشئوا منذ هذا التاريخ (مثلاً 2026-11-01 أو "3 days ago")}';

    protected $description = 'تعبئة سجل القيد السنوي من بيانات الطلاب الحالية (آمنة التكرار)';

    public function handle(EnrollmentBackfillService $service): int
    {
        try {
            $r = $service->run((bool) $this->option('dry-run'), $this->option('since') ?: null);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line($r['dry_run'] ? 'تشغيل تجريبي (لا كتابة):' : 'تمت التعبئة:');
        $this->line("  طلاب تم فحصهم: {$r['scanned']}");
        $this->line('  ' . ($r['dry_run'] ? 'سيُنشأ' : 'أُنشئ') . ': ' . ($r['dry_run'] ? $r['would_create'] : $r['created']));
        $this->line("  موجود مسبقاً: {$r['already']}");
        $this->line("  استثناءات للمراجعة (BACKFILL_EXCEPTION): {$r['exceptions']}");
        $this->line("  متخطى: {$r['skipped_total']}");
        foreach ($r['skipped'] as $status => $count) {
            $this->line("    - {$status}: {$count}");
        }
        $this->line("  دفعات: {$r['batches']} ({$r['seconds']} ث)");

        return self::SUCCESS;
    }
}
