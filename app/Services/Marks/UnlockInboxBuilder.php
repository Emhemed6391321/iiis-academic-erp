<?php

namespace App\Services\Marks;

use App\Models\Branch;
use App\Models\Marks\MarkSheet;
use App\Models\Marks\UnlockRequest;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\User;
use App\Support\InstituteClock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read model of the unlock inbox (GET /unlock-requests): one row per request with the cell data the form needs, the
 * decision number once decided, and the actions this user may take. Scope is decided by the caller's query
 * (BranchScope for branch users, everything for the HQ director).
 */
class UnlockInboxBuilder
{
    /**
     * @param  Collection<int, UnlockRequest>  $requests
     * @return array<int, array<string, mixed>>
     */
    public function rows(Collection $requests, User $user): array
    {
        $sheets = MarkSheet::withoutGlobalScopes()->whereIn('id', $requests->pluck('mark_sheet_id'))->get()->keyBy('id');
        $branches = Branch::withoutGlobalScopes()->whereIn('id', $requests->pluck('branch_id'))->pluck('name', 'id');
        $enrollments = StudentEnrollment::withoutGlobalScopes()->whereIn('id', $requests->pluck('enrollment_id'))->pluck('student_id', 'id');
        $students = Student::withoutGlobalScopes()->whereIn('id', $enrollments->values())->get()->keyBy('id');
        $subjects = Subject::whereIn('id', $requests->pluck('subject_id'))->get()->keyBy('id');
        $users = User::withoutGlobalScopes()->whereIn('id', $requests->pluck('requested_by')->merge($requests->pluck('decided_by'))->filter()->unique())->pluck('name', 'id');
        $decisions = DB::table('administrative_decisions')->whereIn('request_id', $requests->pluck('administrative_request_id')->filter())->pluck('decision_number', 'request_id');
        $canDecide = $user->hasPermission('marks.unlock_decide') && $user->hasGlobalAccessScope();
        $canRequest = $user->hasPermission('marks.unlock_request');

        return $requests->map(function (UnlockRequest $r) use ($sheets, $branches, $enrollments, $students, $subjects, $users, $decisions, $canDecide, $canRequest, $user): array {
            $sheet = $sheets[$r->mark_sheet_id] ?? null;
            $student = $students[$enrollments[$r->enrollment_id] ?? 0] ?? null;
            $pending = $r->status === UnlockRequest::PENDING;

            return [
                'id' => $r->id,
                'request_number' => $r->request_number,
                'status' => $r->status,
                'origin_type' => $r->origin_type,
                'branch_id' => $r->branch_id,
                'branch_name' => $branches[$r->branch_id] ?? null,
                'sheet_id' => $r->mark_sheet_id,
                'mark_id' => $r->mark_id,
                'period_key' => $sheet?->period_key,
                'round' => $sheet?->round,
                'student_name' => $student?->full_name,
                'academic_number' => $student?->academic_number,
                'subject_name' => $subjects[$r->subject_id]?->nameIn($sheet?->academic_year_id),
                'current_value' => $r->current_value !== null ? (float) $r->current_value : null,
                'current_status' => $r->current_status,
                'requested_value' => $r->requested_value !== null ? (float) $r->requested_value : null,
                'requested_status' => $r->requested_status,
                'reason' => $r->reason,
                'requested_by_name' => $users[$r->requested_by] ?? null,
                'requested_at' => InstituteClock::show($r->created_at),
                'decided_by_name' => $users[$r->decided_by] ?? null,
                'decided_at' => InstituteClock::show($r->decided_at),
                'decision_notes' => $r->decision_notes,
                'decision_number' => $decisions[$r->administrative_request_id] ?? null,
                'can_decide' => $pending && $canDecide,
                'can_cancel' => $pending && $canRequest && (int) $r->requested_by === (int) $user->id,
            ];
        })->values()->all();
    }
}
