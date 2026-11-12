<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Models\GradeBatch;
use Carbon\Carbon;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ExamApprovalController extends Controller
{
    public function getPendingBatches(): JsonResponse
    {
        $batches = GradeBatch::withoutGlobalScopes()
            ->with(['branch', 'academicYear', 'studyYear', 'department', 'submitter', 'studentGrades.course', 'studentGrades.student'])
            ->whereIn('status', ['SUBMITTED_TO_HQ', 'HQ_APPROVED'])
            ->orderBy('id', 'desc')
            ->get();

        // A section user sees only the grades of the students of their sections.
        $user = auth()->user();
        if ($user && $user->isSectionRestricted()) {
            foreach ($batches as $b) {
                $mine = \App\Services\Documents\StudentSectionGate::visibleStudentIds($user, $b->studentGrades->pluck('student_id')->all(), (int) $b->academic_year_id);
                $b->setRelation('studentGrades', $b->studentGrades->filter(fn ($g) => in_array((int) $g->student_id, $mine, true))->values());
            }
        }

        return response()->json([
            'success' => true,
            'batches' => $batches,
            'data' => $batches,
        ]);
    }

    public function rejectBatch(Request $request, GradeBatch $batch): JsonResponse
    {
        $request->validate([
            'notes' => 'required|string|min:5',
        ]);

        // No user-1 fallback; the ledger row is written in the same transaction (fail-closed).
        DB::transaction(function () use ($request, $batch) {
            $oldStatus = $batch->status;
            $batch->update([
                'status' => 'HQ_REJECTED',
                'rejection_notes' => $request->notes,
                'reviewed_by' => Auth::id(),
                'reviewed_at' => Carbon::now(),
            ]);

            app(AuditLedger::class)->record(new AuditRecord(
                eventType: 'GRADE_BATCH_REJECTED',
                entityType: 'grade_batch',
                entityId: $batch->id,
                old: ['status' => $oldStatus],
                new: ['status' => 'HQ_REJECTED'],
                reason: $request->notes,
                branchId: $batch->branch_id,
                description: "إعادة دفعة الدرجات #{$batch->id} للفرع للمراجعة.",
            ));
        });

        return response()->json([
            'success' => true,
            'message' => 'تمت إعادة دفعة الدرجات للفرع للمراجعة والتصحيح مع تدوين الملاحظات.',
            'batch' => $batch,
        ]);
    }
}
