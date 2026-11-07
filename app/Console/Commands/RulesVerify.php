<?php

namespace App\Console\Commands;

use App\Models\RuleSetVersion;
use App\Services\Academic\RuleSetSnapshotBuilder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Verifies every PUBLISHED / FROZEN rule-set version (research R5, R-5): the stored snapshot must match its SHA-256 and
 * rebuilding the snapshot from the rule rows must give the same hash. Direct SQL edits of rules or snapshots are caught
 * here. Level list and subject names of the stored snapshot are reused for the rebuild, so a later catalogue rename is
 * not reported as tampering. Exit code 1 when anything differs.
 */
class RulesVerify extends Command
{
    protected $signature = 'rules:verify {--year= : Verify only this academic year id}';

    protected $description = 'التحقق من سلامة إصدارات القواعد المنشورة والمجمّدة (إعادة بناء اللقطة ومقارنة البصمة)';

    public function handle(RuleSetSnapshotBuilder $builder): int
    {
        $versions = RuleSetVersion::query()
            ->whereIn('status', [RuleSetVersion::PUBLISHED, RuleSetVersion::FROZEN])
            ->when($this->option('year'), fn ($q, $year) => $q->whereHas('ruleSet', fn ($r) => $r->where('academic_year_id', (int) $year)))
            ->orderBy('id')
            ->get();

        $problems = 0;
        foreach ($versions as $version) {
            $problem = $this->problem($builder, $version);
            if ($problem !== null) {
                $problems++;
                $message = "إصدار قواعد #{$version->id} (إصدار {$version->version_no}): {$problem}";
                $this->error($message);
                Log::error('rules:verify mismatch', ['version_id' => $version->id, 'problem' => $problem]);
            }
        }

        if ($problems > 0) {
            $this->error("فشل التحقق: {$problems} من أصل {$versions->count()} إصدار.");

            return self::FAILURE;
        }
        $this->info("سليمة: {$versions->count()} إصدار.");

        return self::SUCCESS;
    }

    private function problem(RuleSetSnapshotBuilder $builder, RuleSetVersion $version): ?string
    {
        $snapshot = $version->snapshot;
        if (! is_array($snapshot) || $version->content_hash === null) {
            return 'اللقطة أو البصمة مفقودة.';
        }
        if ($builder->hash($snapshot) !== $version->content_hash) {
            return 'اللقطة المخزنة لا تطابق بصمتها.';
        }
        if ($builder->hash($builder->content($version, $snapshot)) !== $version->content_hash) {
            return 'القواعد المخزنة تخالف اللقطة المنشورة (تعديل مباشر في قاعدة البيانات).';
        }

        return null;
    }
}
