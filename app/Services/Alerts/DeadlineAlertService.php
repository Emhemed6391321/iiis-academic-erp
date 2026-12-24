<?php

namespace App\Services\Alerts;

use App\Models\Branch;
use App\Models\BranchNotice;
use App\Models\OperationalWindow;
use App\Models\OperationalWindowException;
use App\Services\AdminSettingsService;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * US5 / FR-029..033 / SC-006: deadline alerts for the operational windows (research §10).
 *
 * For every active, dated window and every active branch: the end is the branch's own extension when that is later
 * (FR-033). Before the end, the most urgent configured threshold that still covers the days left is DUE (7, 3, 1 by
 * default); larger thresholds already crossed are recorded as SKIPPED so a late run sends one notice, not three. At or after
 * the end the closing notice is DUE (threshold 0). Each (window, branch, threshold, effective end) is recorded once in
 * deadline_alerts (unique index): a second run, or a run on a later hour, finds the row and sends nothing.
 *
 * Nothing here depends on a queue worker or on the scheduler: the command may be run by hand (or by cron later).
 * Banners are computed live from the same rules (no table).
 */
class DeadlineAlertService
{
    public const KEY_DAYS = 'registration.deadline_alert_days';
    public const KEY_ENABLED = 'registration.deadline_alerts_enabled';
    public const DEFAULT_DAYS = [7, 3, 1];
    public const CLOSE = 0;
    /** How long a closed window stays in the banner's «closed» list. */
    public const CLOSED_BANNER_HOURS = 48;
    /**
     * A window that closed longer ago than this gets no closing notice at all. Without it, the first run after the release
     * would send a closing notice for every old window still flagged active (the institute's history).
     */
    public const CLOSE_NOTICE_GRACE_DAYS = 7;

    public function enabled(): bool
    {
        return (string) AdminSettingsService::getSetting(self::KEY_ENABLED, '1') === '1';
    }

    /** @return int[] configured thresholds, unique, largest first (1..10 days each). */
    public function thresholds(): array
    {
        $raw = AdminSettingsService::getSetting(self::KEY_DAYS);
        $days = is_string($raw) ? json_decode($raw, true) : $raw;
        if (! is_array($days)) {
            return self::DEFAULT_DAYS;
        }

        $clean = array_values(array_unique(array_filter(array_map('intval', $days), fn (int $d) => $d >= 1 && $d <= 10)));
        rsort($clean);

        return $clean;
    }

    /** The end of the window for a branch: its own extension when that is later (FR-033). */
    public function effectiveEnd(OperationalWindow $window, int $branchId): Carbon
    {
        $end = Carbon::instance($window->end_at);
        $extended = OperationalWindowException::query()
            ->where('window_id', $window->id)
            ->where('branch_id', $branchId)
            ->max('extended_until');

        return $extended && Carbon::parse($extended)->greaterThan($end) ? Carbon::parse($extended) : $end;
    }

    /** Disabled and undated windows never alert (US5.7). */
    public function eligible(OperationalWindow $window): bool
    {
        return (bool) $window->is_active && $window->start_at !== null && $window->end_at !== null
            && Carbon::instance($window->end_at)->greaterThan(Carbon::instance($window->start_at));
    }

    /**
     * The state of one (window, branch) pair at $now, or null when there is nothing to say (not started, not eligible).
     *
     * @return array{end: Carbon, days_left: int, closed: bool, due: ?int, skipped: int[]}|null
     */
    public function stateFor(OperationalWindow $window, int $branchId, Carbon $now): ?array
    {
        if (! $this->eligible($window) || $now->lt(Carbon::instance($window->start_at))) {
            return null;
        }

        $end = $this->effectiveEnd($window, $branchId);
        if ($now->greaterThanOrEqualTo($end)) {
            if ($now->greaterThanOrEqualTo($end->copy()->addDays(self::CLOSE_NOTICE_GRACE_DAYS))) {
                return null;   // long closed: history, not news
            }
            return ['end' => $end, 'days_left' => 0, 'closed' => true, 'due' => self::CLOSE, 'skipped' => []];
        }

        $daysLeft = (int) ceil(($end->getTimestamp() - $now->getTimestamp()) / 86400);
        $thresholds = $this->thresholds();
        $covering = array_values(array_filter($thresholds, fn (int $t) => $t >= $daysLeft));
        $due = $covering === [] ? null : min($covering);
        $skipped = $due === null ? [] : array_values(array_filter($covering, fn (int $t) => $t > $due));

        return ['end' => $end, 'days_left' => $daysLeft, 'closed' => false, 'due' => $due, 'skipped' => $skipped];
    }

    /**
     * Records and sends what is due at $now (or only lists it on a dry run). Returns one row per alert.
     *
     * @return array<int, array{window_id:int, branch_id:int, threshold_days:int, end:string, status:string, title:string}>
     */
    public function run(Carbon $now, bool $dryRun = false): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $out = [];
        $windows = OperationalWindow::query()->where('is_active', true)->orderBy('id')->get();
        $branches = Branch::query()->where('is_active', true)->orderBy('id')->get();

        foreach ($windows as $window) {
            foreach ($branches as $branch) {
                $state = $this->stateFor($window, (int) $branch->id, $now);
                if ($state === null) {
                    continue;
                }
                $out = array_merge($out, $this->apply($window, (int) $branch->id, $state, $now, $dryRun));
            }
        }

        return $out;
    }

    /** @return array<int, array<string,mixed>> */
    private function apply(OperationalWindow $window, int $branchId, array $state, Carbon $now, bool $dryRun): array
    {
        $end = $state['end']->format('Y-m-d H:i:s');
        $rows = [];

        if (! $dryRun) {
            foreach ($state['skipped'] as $threshold) {
                DB::table('deadline_alerts')->insertOrIgnore([
                    'window_id' => $window->id, 'branch_id' => $branchId, 'threshold_days' => $threshold,
                    'effective_end_at' => $end, 'status' => 'SKIPPED', 'notice_id' => null, 'sent_at' => $now->format('Y-m-d H:i:s'),
                ]);
            }
        }

        if ($state['due'] === null) {
            return $rows;
        }

        $threshold = (int) $state['due'];
        $already = DB::table('deadline_alerts')->where([
            'window_id' => $window->id, 'branch_id' => $branchId, 'threshold_days' => $threshold, 'effective_end_at' => $end,
        ])->exists();
        if ($already) {
            return $rows;
        }

        $row = [
            'window_id' => $window->id, 'branch_id' => $branchId, 'threshold_days' => $threshold,
            'effective_end_at' => $end, 'status' => 'SENT', 'title' => (string) $window->title, 'end' => $end,
        ];
        if ($dryRun) {
            return [$row + ['status' => 'WOULD_SEND']];
        }

        $sent = DB::transaction(function () use ($window, $branchId, $threshold, $state, $end, $now) {
            $inserted = DB::table('deadline_alerts')->insertOrIgnore([
                'window_id' => $window->id, 'branch_id' => $branchId, 'threshold_days' => $threshold,
                'effective_end_at' => $end, 'status' => 'SENT', 'notice_id' => null, 'sent_at' => $now->format('Y-m-d H:i:s'),
            ]);
            if ($inserted !== 1) {
                return false;   // another run got here first
            }

            [$title, $body] = $this->text($window, $state, $threshold);
            $notice = BranchNotice::notify($branchId, $title, $body);
            DB::table('deadline_alerts')->where([
                'window_id' => $window->id, 'branch_id' => $branchId, 'threshold_days' => $threshold, 'effective_end_at' => $end,
            ])->update(['notice_id' => $notice->id]);

            app(AuditLedger::class)->record(new AuditRecord(
                eventType: 'DEADLINE_ALERT_SENT',
                entityType: 'operational_window',
                entityId: $window->id,
                new: ['threshold_days' => $threshold, 'effective_end_at' => $end],
                branchId: $branchId,
                description: "تنبيه موعد ({$threshold}) لفترة " . $this->displayName($window),
                payload: ['notice_id' => $notice->id, 'window_id' => $window->id],
            ), true);

            return true;
        });

        return $sent ? [$row] : [];
    }

    /** @return array{0:string,1:string} title and body of the notice (Arabic, as the rest of the branch notices) */
    private function text(OperationalWindow $window, array $state, int $threshold): array
    {
        $date = $this->dateText($state['end']);
        $name = $this->displayName($window);
        if ($threshold === self::CLOSE) {
            return [
                'أُغلقت: ' . $name,
                "أُغلقت {$name} في {$date} ولم تعد المنظومة تقبل الإجراءات المرتبطة بها. مدير المعهد يتحمل المسؤولية عن أي إجراء يُتخذ بعد هذا الموعد.",
            ];
        }

        return [
            'تقترب نهاية ' . $name,
            "تنتهي {$name} في {$date}، بعد " . $this->daysText($threshold) . '. أكمل الإجراءات قبل ذلك.',
        ];
    }

    /**
     * The name shown in banners and notices. A window provisioned for a new year keeps a placeholder title with its raw key
     * («فترة P1_COURSEWORK - بانتظار ضبط ...») until someone renames it: show the Arabic name of the period instead.
     */
    public function displayName(OperationalWindow $window): string
    {
        $title = trim((string) $window->title);
        $key = (string) ($window->period_key ?: $window->window_type);
        $label = \App\Support\AcademicLabels::PERIODS[OperationalWindow::LEGACY_PERIOD_ALIASES[$key] ?? $key] ?? null;
        if ($label !== null && ($title === '' || str_contains($title, $key) || str_contains($title, 'بانتظار ضبط'))) {
            return $label;
        }

        return $title !== '' ? $title : $key;
    }

    /**
     * The end as day-month-year and time, isolated as left-to-right text: inside an Arabic line the browser would
     * otherwise show it reversed (2026-12-17).
     */
    public function dateText(Carbon $at): string
    {
        return "\u{2066}" . $at->format('d-m-Y H:i') . "\u{2069}";
    }

    /** The day count as it reads after «بعد»: «يوم واحد»، «يومين»، «3 أيام» ... «11 يوماً». */
    public function daysText(int $days): string
    {
        return match (true) {
            $days === 1 => 'يوم واحد',
            $days === 2 => 'يومين',
            $days >= 3 && $days <= 10 => $days . ' أيام',
            default => $days . ' يوماً',
        };
    }

    /**
     * Live banners for one branch, computed from the windows (no table): open windows inside the largest threshold and
     * windows that closed within CLOSED_BANNER_HOURS. Dismissing a banner is a client-side choice only.
     *
     * @return array{banners: array<int,array<string,mixed>>, closed: array<int,array<string,mixed>>}
     */
    public function banners(int $branchId, Carbon $now): array
    {
        $empty = ['banners' => [], 'closed' => []];
        if (! $this->enabled() || ! Branch::query()->whereKey($branchId)->exists()) {
            return $empty;
        }

        $largest = $this->thresholds() === [] ? 0 : max($this->thresholds());
        $banners = [];
        $closed = [];

        foreach (OperationalWindow::query()->where('is_active', true)->orderBy('end_at')->get() as $window) {
            $state = $this->stateFor($window, $branchId, $now);
            if ($state === null) {
                continue;
            }
            $name = $this->displayName($window);
            $base = [
                'window_id' => $window->id,
                'title' => $name,
                'window_type' => (string) $window->window_type,
                'branch_id' => $branchId,
                'ends_at' => $state['end']->toIso8601String(),
            ];

            if ($state['closed']) {
                if ($now->lt($state['end']->copy()->addHours(self::CLOSED_BANNER_HOURS))) {
                    $when = 'أُغلقت في ' . $this->dateText($state['end']);
                    $closed[] = $base + ['when' => $when, 'message' => $when . '. مدير المعهد يتحمل المسؤولية عن أي إجراء بعد هذا الموعد.'];
                }
                continue;
            }

            if ($state['days_left'] <= $largest) {
                $severity = $state['days_left'] <= 1 ? 'danger' : ($state['days_left'] <= 3 ? 'warning' : 'info');
                $banners[] = $base + [
                    'days_left' => $state['days_left'],
                    'severity' => $severity,
                    'message' => 'تنتهي في ' . $this->dateText($state['end']) . '، بعد ' . $this->daysText($state['days_left']) . '.',
                ];
            }
        }

        return ['banners' => $banners, 'closed' => $closed];
    }
}
