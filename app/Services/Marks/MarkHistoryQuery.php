<?php

namespace App\Services\Marks;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * US8 (T085): read-only query over the protected audit ledger for the history of a mark cell or sheet. It never writes,
 * only returns the feature-004 events about marks and mark sheets, and never returns the raw payload column (so a
 * confidential number or any future secret cannot leak through the history).
 */
final class MarkHistoryQuery
{
    /** Arabic labels shown in the history drawer (the raw event codes are never displayed). */
    public const LABELS = [
        'MARK_ENTERED' => 'إدخال درجة',
        'MARK_CHANGED' => 'تعديل درجة',
        'SHEET_BRANCH_APPROVED' => 'اعتماد الكشف من الفرع',
        'SHEET_CENTRAL_APPROVED' => 'الاعتماد المركزي للكشف',
        'SHEET_RETURNED' => 'إعادة الكشف إلى الفرع',
        'SHEET_REAPPROVED' => 'إعادة اعتماد الكشف',
        'SHEET_ROSTER_SYNCED' => 'مزامنة قائمة الطلبة',
        'SHEET_LIMITS_REFRESHED' => 'تحديث حدود الكشف بعد تقسيم درجة الفترة',
        'UNLOCK_REQUESTED' => 'طلب فك اعتماد',
        'UNLOCK_APPROVED' => 'الموافقة على فك الاعتماد',
        'UNLOCK_REJECTED' => 'رفض طلب فك الاعتماد',
        'UNLOCK_CANCELLED' => 'سحب طلب فك الاعتماد',
        'CELL_RELOCKED' => 'إعادة قفل الخانة',
    ];

    public const DEFAULT_LIMIT = 200;

    /**
     * @param  array{enrollment?: ?int, subject?: ?int, sheet?: ?int, sheet_only?: bool}  $filter  at least a sheet or an enrollment
     * @return list<array<string, mixed>> newest first
     */
    public function history(array $filter, int $limit = self::DEFAULT_LIMIT): array
    {
        $enrollment = $filter['enrollment'] ?? null;
        $subject = $filter['subject'] ?? null;
        $sheet = $filter['sheet'] ?? null;
        $sheetOnly = ! empty($filter['sheet_only']) && $sheet !== null && $enrollment === null; // E13: the sheet drawer asks for sheet-level events only

        $query = DB::table('system_audit_trails')->whereIn('event_type', array_keys(self::LABELS));
        $query->where(function ($q) use ($enrollment, $subject, $sheet, $sheetOnly) {
            // cell events: entity_id = enrollment:{e}/subject:{s}/sheet:{h}; the ids are integers, so the LIKE pattern is safe
            $q->where(function ($c) use ($enrollment, $subject, $sheet, $sheetOnly) {
                if ($sheetOnly) {
                    $c->whereRaw('1 = 0');

                    return;
                }
                $c->where('entity_type', 'mark')
                    ->where('entity_id', 'like', 'enrollment:' . ($enrollment ?? '%') . '/subject:' . ($subject ?? '%') . '/sheet:' . ($sheet ?? '%'));
            });
            // sheet events (approvals, returns, roster sync) belong to a sheet history, not to one student's cell
            if ($sheet !== null && $enrollment === null) {
                $q->orWhere(fn ($s) => $s->where('entity_type', 'mark_sheet')->where('entity_id', 'sheet:' . $sheet));
            }
        });

        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit(max(1, min($limit, 500)))->get();
        $users = User::withoutGlobalScopes()
            ->whereIn('id', $rows->pluck('user_id')->merge($rows->pluck('approver_id'))->filter()->unique()->all())
            ->pluck('name', 'id');

        return $rows->map(function ($r) use ($users): array {
            $ids = [];
            preg_match('#^enrollment:(\d+)/subject:(\d+)/sheet:(\d+)$#', (string) $r->entity_id, $ids);

            return [
                'id' => (int) $r->id,
                'at' => (string) $r->created_at,
                'event_type' => $r->event_type,
                'event_label' => self::LABELS[$r->event_type],
                'enrollment_id' => isset($ids[1]) ? (int) $ids[1] : null,
                'subject_id' => isset($ids[2]) ? (int) $ids[2] : null,
                'sheet_id' => isset($ids[3]) ? (int) $ids[3] : (str_starts_with((string) $r->entity_id, 'sheet:') ? (int) substr((string) $r->entity_id, 6) : null),
                'actor' => ['id' => $r->user_id === null ? null : (int) $r->user_id, 'name' => $r->user_id === null ? null : ($users[$r->user_id] ?? null)],
                'approver' => $r->approver_id === null ? null : ['id' => (int) $r->approver_id, 'name' => $users[$r->approver_id] ?? null],
                'old' => $r->old_values === null ? null : json_decode($r->old_values, true),
                'new' => $r->new_values === null ? null : json_decode($r->new_values, true),
                'reason' => $r->reason,
                'request_no' => $r->request_no,
            ];
        })->values()->all();
    }
}
