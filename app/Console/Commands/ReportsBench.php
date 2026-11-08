<?php

namespace App\Console\Commands;

use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\User;
use App\Services\Pdf\PdfRenderer;
use App\Services\Reports\AggregateRebuilder;
use App\Services\Reports\Exporters\PdfExporter;
use App\Services\Reports\Exporters\XlsxExporter;
use App\Services\Reports\ReportRegistry;
use Database\Seeders\dev\ReportsLoadSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * reports:bench (feature 008 T044/T045). DEVELOPMENT / REHEARSAL ONLY: refuses to run when APP_ENV=production, because with --seed it
 * writes synthetic results. Point it at a throwaway database (database/perf.sqlite) or at a restored COPY on the staging box:
 *
 *   DB_DATABASE=database/perf.sqlite php artisan migrate --force && DB_DATABASE=database/perf.sqlite php artisan reports:bench --seed
 *
 * Prints: slice rebuild time, the heaviest comparison, a branch report, a 500-name list, the xlsx / pdf export and peak memory, each
 * against its target (config reports.bench_target_ms: [internal target, acceptance ceiling]).
 */
class ReportsBench extends Command
{
    protected $signature = 'reports:bench {--seed : generate the synthetic load first} {--branches=23} {--years=10} {--per-level=150} {--subjects=12} {--rebuild : rebuild every slice before measuring}';

    protected $description = 'Development only: time the heavy reports on a synthetic (or restored) database';

    public function handle(ReportRegistry $registry, AggregateRebuilder $rebuilder, XlsxExporter $xlsx, PdfExporter $pdf): int
    {
        if (app()->environment('production')) {
            $this->error('هذا الأمر للتطوير والبروفة فقط ولا يعمل في بيئة الإنتاج (APP_ENV=production).');

            return self::FAILURE;
        }
        $admin = User::query()->whereHas('role', fn ($q) => $q->where('name', 'super_admin'))->first();
        if ($admin === null) {
            $this->error('لا يوجد مستخدم بدور المدير العام لتشغيل التقارير باسمه.');

            return self::FAILURE;
        }
        $rows = [];

        if ($this->option('seed')) {
            $stats = (new ReportsLoadSeeder())->seed((int) $this->option('branches'), (int) $this->option('years'), (int) $this->option('per-level'), (int) $this->option('subjects'));
            $this->line(sprintf('seeded: %d branches, %d years, %d students, %d enrollments, %d subject rows in %.1f s', $stats['branches'], $stats['years'], $stats['students'], $stats['enrollments'], $stats['subject_rows'], $stats['seconds']));
        }
        if ($this->option('seed') || $this->option('rebuild') || ! DB::table('aggregate_slices')->exists()) {
            $t = microtime(true);
            $r = $rebuilder->rebuildAll();
            $rows[] = ['rebuild all slices (' . ($r['ok'] + $r['failed']) . ')', $this->ms($t), '-', '-', $r['failed'] === 0 ? 'ok' : 'FAILED ' . $r['failed']];
        }

        $slice = DB::table('aggregate_slices')->orderBy('id')->first();
        if ($slice === null) {
            $this->error('لا توجد شرائح نتائج للقياس؛ استخدم --seed أو بيانات حقيقية.');

            return self::FAILURE;
        }
        $t = microtime(true);
        $rebuilder->rebuildOne((int) $slice->academic_year_id, (int) $slice->branch_id, (int) $slice->study_level_id, $slice->round, null, true);
        $rows[] = ['rebuild one slice', $this->ms($t), '-', '-', 'info'];

        $years = AcademicYear::query()->orderBy('start_date')->pluck('id')->all();
        $branch = Branch::query()->whereKey($slice->branch_id)->firstOrFail();
        $target = (array) config('reports.bench_target_ms');

        $cmpMs = $this->measure(fn () => $registry->run('comparison.branches', ['year_from' => $years[0], 'year_to' => end($years), 'round' => 'FIRST', 'include_preliminary' => false], $admin));
        $subMs = $this->measure(fn () => $registry->run('comparison.subjects', ['year_from' => $years[0], 'year_to' => end($years), 'round' => 'FIRST', 'include_preliminary' => false], $admin));
        $heaviest = max($cmpMs, $subMs);
        $rows[] = ['comparison (all years x all branches)', $heaviest, $target['comparison'][0], $target['comparison'][1], $this->verdict($heaviest, $target['comparison'])];

        $branchMs = $this->measure(fn () => $registry->run('gender', ['academic_year_id' => $slice->academic_year_id, 'branch_id' => $branch->id, 'round' => 'FIRST', 'gender' => 'ALL'], $admin));
        $rows[] = ['branch report (gender, one year)', $branchMs, $target['branch'][0], $target['branch'][1], $this->verdict($branchMs, $target['branch'])];

        $listFilters = ['academic_year_id' => $slice->academic_year_id, 'branch_id' => $branch->id, 'round' => 'FIRST', 'page' => 1, 'per_page' => 500];
        $result = null;
        $listMs = $this->measure(function () use ($registry, $listFilters, $admin, &$result) {
            $result = $registry->run('lists.passed', $listFilters, $admin);
        });
        $rows[] = ['500-name passed list (' . count($result->rows) . ' rows)', $listMs, '-', '-', 'info'];

        $t = microtime(true);
        $bytes = $xlsx->build($result, $admin);
        $xlsxMs = $this->ms($t);
        $rows[] = ['xlsx export of that list (' . round(strlen($bytes) / 1024) . ' KB)', $xlsxMs, $target['export'][0], $target['export'][1], $this->verdict($xlsxMs, $target['export'])];

        if (app(PdfRenderer::class)->available()) {
            $t = microtime(true);
            $pdf->pdf($result, $admin);
            $pdfMs = $this->ms($t);
            $rows[] = ['pdf export of that list', $pdfMs, $target['export'][0], $target['export'][1], $this->verdict($pdfMs, $target['export'])];
        } else {
            $rows[] = ['pdf export', '-', '-', '-', 'skipped (renderer unavailable)'];
        }

        $this->table(['measurement', 'ms', 'target ms', 'ceiling ms', 'verdict'], $rows);
        $this->line('peak memory: ' . round(memory_get_peak_usage(true) / 1048576, 1) . ' MB');

        return collect($rows)->contains(fn ($r) => str_starts_with((string) $r[4], 'OVER CEILING') || str_starts_with((string) $r[4], 'FAILED')) ? self::FAILURE : self::SUCCESS;
    }

    private function measure(callable $run): int
    {
        $t = microtime(true);
        $run();

        return $this->ms($t);
    }

    private function ms(float $since): int
    {
        return (int) round((microtime(true) - $since) * 1000);
    }

    /** @param  array{0: int, 1: int}  $limits */
    private function verdict(int $ms, array $limits): string
    {
        return $ms <= $limits[0] ? 'ok (within target)' : ($ms <= $limits[1] ? 'ok (within ceiling, above target)' : 'OVER CEILING');
    }
}
