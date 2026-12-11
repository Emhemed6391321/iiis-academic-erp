<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Services\AdminSettingsService;
use App\Services\Alerts\DeadlineAlertService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * US5 / T074: the live deadline banners and the alert settings (days and switch).
 */
class DeadlineBannerController extends Controller
{
    public function __construct(private readonly DeadlineAlertService $alerts)
    {
    }

    /** GET /deadline-banners: a branch user sees its own branch; central users may pass ?branch_id= (or see all branches). */
    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();
        $now = \App\Support\InstituteClock::now();

        if ($user && ! $user->hasGlobalAccessScope()) {
            $branchIds = $user->branch_id ? [(int) $user->branch_id] : [];
        } elseif ($request->filled('branch_id')) {
            $branchIds = [(int) $request->query('branch_id')];
        } else {
            $branchIds = Branch::query()->where('is_active', true)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $banners = [];
        $closed = [];
        foreach ($branchIds as $branchId) {
            $result = $this->alerts->banners($branchId, $now);
            $banners = array_merge($banners, $result['banners']);
            $closed = array_merge($closed, $result['closed']);
        }

        if (count($branchIds) > 1) {
            // All branches at once: one line per window, not one per branch. A branch extension only moves the end later,
            // so the earliest end (the window's own) is the one to show.
            $banners = $this->onePerWindow($banners, fn (array $a, array $b) => $a['days_left'] <=> $b['days_left']);
            $closed = $this->onePerWindow($closed, fn (array $a, array $b) => strcmp($a['ends_at'], $b['ends_at']));
        }

        return response()->json(['success' => true, 'banners' => $banners, 'closed' => $closed]);
    }

    /** Keeps, for each window, the entry that sorts first; the result is ordered by end. */
    private function onePerWindow(array $rows, callable $first): array
    {
        $kept = [];
        foreach ($rows as $row) {
            $id = (int) $row['window_id'];
            if (! isset($kept[$id]) || $first($row, $kept[$id]) < 0) {
                $kept[$id] = $row;
            }
        }
        $kept = array_values($kept);
        usort($kept, fn (array $a, array $b) => strcmp($a['ends_at'], $b['ends_at']));

        return $kept;
    }

    /** GET /settings/deadline-alerts */
    public function settingsShow(): JsonResponse
    {
        return response()->json($this->settingsPayload());
    }

    /** PUT /settings/deadline-alerts: days 1..10, at most 6 distinct values; applies to the alerts that follow. */
    public function settingsUpdate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => 'required|boolean',
            'days' => 'required|array|max:6',
            'days.*' => 'integer|min:1|max:10|distinct',
        ]);

        $days = array_values(array_map('intval', $data['days']));
        rsort($days);
        $userId = Auth::id();

        AdminSettingsService::setSetting(DeadlineAlertService::KEY_DAYS, $days, 'registration', 'أيام تنبيه اقتراب نهاية النافذة', 'json', $userId);
        AdminSettingsService::setSetting(DeadlineAlertService::KEY_ENABLED, $data['enabled'] ? '1' : '0', 'registration', 'تفعيل تنبيهات اقتراب نهاية النافذة', 'string', $userId);

        return response()->json(['success' => true, 'message' => 'تم حفظ إعدادات التنبيهات.'] + $this->settingsPayload());
    }

    private function settingsPayload(): array
    {
        return ['success' => true, 'enabled' => $this->alerts->enabled(), 'days' => $this->alerts->thresholds()];
    }
}
