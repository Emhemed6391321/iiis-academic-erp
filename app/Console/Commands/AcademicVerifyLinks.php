<?php

namespace App\Console\Commands;

use App\Models\AcademicYear;
use App\Models\OperationalWindow;
use App\Models\RuleSetVersion;
use App\Services\Academic\RuleSetSnapshotBuilder;
use App\Services\Academic\YearLifecycleMapper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * academic:verify-links (feature 003, data-model consistency section, plan R-2): read-only consistency checks.
 *  1. no course points at a subject that does not exist (courses.subject_id has no foreign key by design);
 *  2. the legacy mirror columns (is_current / is_locked / status) agree with academic_years.lifecycle;
 *  3. at most one ACTIVE year (the partial unique index is not portable, so this is the guard);
 *  4. every PUBLISHED / FROZEN rule version has a snapshot and a matching hash;
 *  5. no open non-REGISTRATION period belongs to a year without an effective rule version.
 * Writes nothing. Exit code 1 when any check finds a problem.
 */
class AcademicVerifyLinks extends Command
{
    protected $signature = 'academic:verify-links';

    protected $description = 'فحص سلامة روابط الهيكل الأكاديمي (مقررات يتيمة، مرآة العام، عام نشط واحد، لقطات القواعد، فترات بلا قواعد) للقراءة فقط';

    public function handle(RuleSetSnapshotBuilder $builder): int
    {
        $problems = [];

        $orphans = DB::table('courses')
            ->whereNotNull('subject_id')
            ->whereNotIn('subject_id', DB::table('subjects')->select('id'))
            ->pluck('id');
        foreach ($orphans as $id) {
            $problems[] = "مقرر #{$id}: subject_id يشير إلى مادة غير موجودة.";
        }

        foreach (AcademicYear::query()->orderBy('id')->get() as $year) {
            if (! in_array($year->lifecycle, YearLifecycleMapper::LIFECYCLES, true)) {
                $problems[] = "عام #{$year->id} ({$year->code}): قيمة lifecycle غير معروفة.";

                continue;
            }
            $mirror = YearLifecycleMapper::mirror($year->lifecycle);
            if ((int) $year->is_current !== $mirror['is_current'] || (int) $year->is_locked !== $mirror['is_locked'] || $year->status !== $mirror['status']) {
                $problems[] = "عام #{$year->id} ({$year->code}): أعمدة المرآة لا تطابق lifecycle={$year->lifecycle}.";
            }
        }

        $active = AcademicYear::where('lifecycle', YearLifecycleMapper::ACTIVE)->count();
        if ($active > 1) {
            $problems[] = "يوجد {$active} أعوام نشطة؛ المسموح عام واحد.";
        }

        $versions = RuleSetVersion::query()->whereIn('status', [RuleSetVersion::PUBLISHED, RuleSetVersion::FROZEN])->orderBy('id')->get();
        foreach ($versions as $version) {
            $snapshot = $version->snapshot;
            if (! is_array($snapshot) || $version->content_hash === null) {
                $problems[] = "إصدار قواعد #{$version->id}: اللقطة أو البصمة مفقودة.";
            } elseif ($builder->hash($snapshot) !== $version->content_hash) {
                $problems[] = "إصدار قواعد #{$version->id}: اللقطة لا تطابق بصمتها.";
            }
        }

        $yearsWithRules = RuleSetVersion::query()
            ->whereIn('rule_set_versions.status', [RuleSetVersion::PUBLISHED, RuleSetVersion::FROZEN])
            ->join('rule_sets', 'rule_sets.id', '=', 'rule_set_versions.rule_set_id')
            ->pluck('rule_sets.academic_year_id')->unique()->all();
        $openWithoutRules = OperationalWindow::query()
            ->where('is_active', true)
            ->whereNotNull('period_key')
            ->where('period_key', '!=', 'REGISTRATION')
            ->whereNotIn('academic_year_id', $yearsWithRules ?: [0])
            ->orderBy('id')->get(['id', 'academic_year_id', 'period_key']);
        foreach ($openWithoutRules as $window) {
            $problems[] = "فترة #{$window->id} ({$window->period_key}) مفتوحة في العام #{$window->academic_year_id} بلا إصدار قواعد فعّال.";
        }

        foreach ($problems as $problem) {
            $this->error($problem);
        }
        if ($problems !== []) {
            $this->error('فشل الفحص: ' . count($problems) . ' مشكلة.');

            return self::FAILURE;
        }
        $this->info('سليمة: لا مقررات يتيمة، المرآة متسقة، عام نشط واحد على الأكثر، اللقطات مطابقة، ولا فترة مفتوحة بلا قواعد.');

        return self::SUCCESS;
    }
}
