<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Feature 003: no year-close veto until a later feature binds its own guard (INTEGRATION 2).
        // Feature 005 US7 binds the real guard (inert while the results_rollover module is closed; NullYearCloseGuard stays as the documented fallback).
        $this->app->bind(\App\Contracts\Academic\YearCloseGuard::class, \App\Services\Rollover\YearCloseGuardImpl::class);
        // Feature 002: numbered administrative decisions are append-only (corrections are later decisions).
        \App\Services\Safety\AppendOnlyGuard::register('administrative_decisions', 'trg_decision', null, 'DECISION_APPEND_ONLY');
        // Feature 003 US8: the enrollment status-change chain is append-only.
        \App\Services\Safety\AppendOnlyGuard::register('enrollment_status_changes', 'trg_enrollchg', null, 'ENROLLMENT_CHANGE_APPEND_ONLY');
        // Feature 004: the approval events of a mark sheet are append-only; the audit goes through the 001 ledger only.
        \App\Services\Safety\AppendOnlyGuard::register('mark_approval_events', 'trg_markevent', null, 'MARK_EVENT_APPEND_ONLY');
        $this->app->bind(\App\Contracts\Marks\MarksAuditor::class, \App\Services\Marks\LedgerMarksAuditor::class);
        // Feature 005 (T044): the round-specific roster wraps 004's default (kept for the FIRST round).
        $this->app->bind(\App\Contracts\Marks\SheetRosterResolver::class, fn ($app) => new \App\Services\Results\RoundSheetRosterResolver(
            $app->make(\App\Services\Marks\DefaultSheetRosterResolver::class),
            $app->make(\App\Services\Academic\RuleSetResolver::class),
        ));
        // Feature 005: year closing events are append-only; results are read by 006/008 only through the read model.
        \App\Services\Safety\AppendOnlyGuard::register('year_closing_events', 'trg_yearclose', null, 'YEAR_CLOSING_APPEND_ONLY');
        $this->app->bind(\App\Contracts\Results\ResultsReadModel::class, \App\Services\Results\EloquentResultsReadModel::class);
        // Feature 006: the snapshots and events of issued official documents are append-only (the issued_documents row keeps a PHP allow-list).
        \App\Services\Safety\AppendOnlyGuard::register('issued_document_snapshots', 'trg_docsnap', null, 'ISSUED_DOCUMENT_SNAPSHOT_APPEND_ONLY');
        \App\Services\Safety\AppendOnlyGuard::register('issued_document_events', 'trg_docevent', null, 'ISSUED_DOCUMENT_EVENT_APPEND_ONLY');

        // Standalone XLSX Engine fallback autoloader
        spl_autoload_register(function ($class) {
            if ($class === 'Shuchkin\\SimpleXLSX' && !class_exists('Shuchkin\\SimpleXLSX', false)) {
                $file = app_path('Support/SimpleXLSX.php');
                if (file_exists($file)) {
                    require_once $file;
                }
            } elseif ($class === 'Shuchkin\\SimpleXLSXGen' && !class_exists('Shuchkin\\SimpleXLSXGen', false)) {
                $file = app_path('Support/SimpleXLSXGen.php');
                if (file_exists($file)) {
                    require_once $file;
                }
            }
        });
    }

    public function boot(): void
    {
        // Set here, not in bootstrap/app.php: there .env is not loaded yet. The host header is left out: Cloudflare passes on whatever the visitor sent.
        \Illuminate\Http\Middleware\TrustProxies::at(array_filter(array_map('trim', explode(',', (string) config('app.trusted_proxies')))));
        \Illuminate\Http\Middleware\TrustProxies::withHeaders(\Illuminate\Http\Request::HEADER_X_FORWARDED_FOR | \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO);

        // Account administration (delete, reset password) has its own bucket per user. The anonymous form throttle:10,1
        // shares one counter with every other throttled route of the same user, so ordinary dashboard traffic used it up.
        \Illuminate\Support\Facades\RateLimiter::for('account-admin', function (\Illuminate\Http\Request $request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(10)->by('account-admin|' . ($request->user()?->id ?? $request->ip()));
        });

        // Heavy result/rollover/report actions: one bucket each per user. vault-download: a file is read in 512 KB parts,
        // which must not use up the 60 a minute the dashboard has.
        foreach (['vault-download' => 600, 'results-compute' => 6, 'rollover-advance' => 60, 'reports-export' => 30, 'intisab-confirm' => 20] as $name => $perMinute) {
            \Illuminate\Support\Facades\RateLimiter::for($name, function (\Illuminate\Http\Request $request) use ($name, $perMinute) {
                return \Illuminate\Cache\RateLimiting\Limit::perMinute($perMinute)->by($name . '|' . ($request->user()?->id ?? $request->ip()))
                    ->response(fn () => response()->json(['message' => 'تجاوزت عدد الطلبات المسموح. أعد المحاولة بعد دقيقة.'], 429));
            });
        }

        // Public result lookup: per client and a global ceiling. The ceiling only guards the server: on announcement day thousands
        // of students look up within minutes, and 600 a minute turned real students away (2.23.2). A lookup is a few indexed reads.
        \Illuminate\Support\Facades\RateLimiter::for('results-lookup', function (\Illuminate\Http\Request $request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(10)->by('results-lookup|' . $request->ip());
        });
        \Illuminate\Support\Facades\RateLimiter::for('results-lookup-global', function () {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(6000)->by('results-lookup-global');
        });

        // Feature 006: global ceiling on the public verification endpoint (the per-client throttle stays on the route).
        \Illuminate\Support\Facades\RateLimiter::for('verify-global', function () {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute((int) config('documents.verify_global_per_minute', 6000))->by('verify-global');
        });

        // Feature 006 (T006): official documents cannot be signed or verified without DOCUMENT_SIGNATURE_KEY. Log it loudly once per
        // process (no cache or database access at boot); PdfRenderer::available() is unaffected. The key must never be rotated while
        // documents signed with it exist.
        static $keyWarned = false;
        if (! $keyWarned && empty(config('app.document_signature_key'))) {
            $keyWarned = true;
            \Illuminate\Support\Facades\Log::critical('DOCUMENT_SIGNATURE_KEY is not set: official documents cannot be signed or verified.');
        }

        // Production hard-gate: the shield bypass secret must never exist in production.
        if ($this->app->environment('production') && !empty(config('app.dev_bypass_secret'))) {
            throw new \RuntimeException('CRITICAL SECURITY VIOLATION: DEV_BYPASS is strictly prohibited in production environment.');
        }

        // RBAC Universal Gate Hook
        \Illuminate\Support\Facades\Gate::before(function ($user, $ability) {
            if ($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) {
                return true;
            }
            if ($user && method_exists($user, 'hasPermission')) {
                return $user->hasPermission($ability) ? true : null;
            }
            return null;
        });

        // Feature 007: historical import is central-only (the `can:import-central,...ImportBatch` route middleware).
        \Illuminate\Support\Facades\Gate::policy(\App\Models\Import\ImportBatch::class, \App\Policies\ImportPolicy::class);

        try {
            $activeYear = \App\Models\AcademicYear::where('is_current', true)->first()
                ?: \App\Models\AcademicYear::selectable()->orderByDesc('id')->first();
            $allAcademicYears = \App\Models\AcademicYear::selectable()->orderByDesc('is_current')->orderByDesc('id')->get();
            \Illuminate\Support\Facades\View::share('currentAcademicYear', $activeYear);
            \Illuminate\Support\Facades\View::share('allAcademicYears', $allAcademicYears);
            \Illuminate\Support\Facades\View::share('instituteProfile', \App\Services\AdminSettingsService::getInstituteProfile());
        } catch (\Throwable $e) {
            // During migration or boot before db ready
        }

        // Automated Event-Driven Cache Invalidation for Dashboard Metrics
        \App\Models\Student::saved(function ($student) {
            app(\App\Services\MetricsCacheService::class)->invalidateBranchMetrics($student->branch_id ?? 0);
        });
        \App\Models\Student::deleted(function ($student) {
            app(\App\Services\MetricsCacheService::class)->invalidateBranchMetrics($student->branch_id ?? 0);
        });
        \App\Models\GradeBatch::saved(function () {
            app(\App\Services\MetricsCacheService::class)->invalidateHQSummary();
        });
        \App\Models\BranchContract::saved(function () {
            app(\App\Services\MetricsCacheService::class)->invalidateHQSummary();
        });
    }
}
