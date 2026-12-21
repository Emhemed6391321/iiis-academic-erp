<?php

namespace App\Services\Marks;

use App\Models\Marks\ConfidentialNumber;
use App\Models\Marks\SeatNumber;
use App\Models\User;

/**
 * Adds the seat number to the cells of a sheet payload and, for the central committee only, swaps the student's identity
 * for the confidential number (blind mode, Q-004a). The confidential value is read here and nowhere on a branch path:
 * blind mode is refused unless the caller is HQ with marks.confidential_manage.
 */
class SheetIdentityOverlay
{
    public static function mayBlind(User $user): bool
    {
        return $user->hasGlobalAccessScope() && $user->hasPermission('marks.confidential_manage');
    }

    /**
     * @param  array<string, mixed>  $payload  SheetViewBuilder::build output
     * @return array<string, mixed>
     */
    public function apply(array $payload, User $viewer, bool $blind): array
    {
        $cells = $payload['cells'] ?? [];
        $ids = array_column($cells, 'enrollment_id');
        $yearId = (int) ($payload['sheet']['academic_year_id'] ?? 0);

        if ($blind) {
            abort_unless(self::mayBlind($viewer), 403, 'وضع الرصد المحجوب للجنة المركزية فقط.');
            $codes = ConfidentialNumber::where('academic_year_id', $yearId)->whereIn('enrollment_id', $ids)->pluck('code', 'enrollment_id');
            foreach ($cells as &$cell) {
                $cell['student_name'] = null;
                $cell['academic_number'] = null;
                $cell['gender'] = null;
                $cell['confidential_code'] = $codes[$cell['enrollment_id']] ?? null;
            }
            unset($cell);
            // the name order would give the identities away: blind mode lists by confidential number
            usort($cells, fn ($a, $b) => strnatcmp((string) $a['confidential_code'], (string) $b['confidential_code']));
            $payload['blind'] = true;
            $payload['cells'] = $cells;

            return $payload;
        }

        $hq = $viewer->hasGlobalAccessScope();
        $branchSeats = [];
        $centralSeats = [];
        foreach (SeatNumber::withoutGlobalScopes()->whereIn('enrollment_id', $ids)->get(['enrollment_id', 'scope', 'seat_number', 'sent_to_branch_at']) as $seat) {
            if ($seat->scope === SeatNumber::SCOPE_CENTRAL) {
                if ($hq || $seat->sent_to_branch_at !== null) {
                    $centralSeats[$seat->enrollment_id] = $seat->seat_number;
                }
            } elseif ($seat->scope === SeatNumber::SCOPE_BRANCH) {
                $branchSeats[$seat->enrollment_id] = $seat->seat_number;
            }
        }
        foreach ($cells as &$cell) {
            $cell['seat_number'] = $centralSeats[$cell['enrollment_id']] ?? $branchSeats[$cell['enrollment_id']] ?? null;
        }
        unset($cell);
        $payload['cells'] = $cells;

        return $payload;
    }
}
