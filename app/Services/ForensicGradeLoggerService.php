<?php

namespace App\Services;

use App\Exceptions\AuditWriteFailedException;
use App\Models\GradeLog;
use App\Models\StudentGrade;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ForensicGradeLoggerService
{
    /**
     * Audit and log a change on a student grade entry (fail-closed, Constitution IV).
     *
     * - there is NO fallback user: an unauthenticated change throws AuditWriteFailedException;
     * - once the grade/batch is locked or approved a real reason (config audit.min_reason_length) is mandatory;
     * - the forensic row is mirrored to the protected ledger in the same transaction. Call this inside the
     *   business transaction so that any failure rolls the grade change back.
     *
     * @throws AuditWriteFailedException
     * @throws ValidationException
     */
    public function logChange(
        StudentGrade $grade,
        string $modifiedField,
        $oldValue,
        $newValue,
        string $ipAddress,
        ?string $userAgent = null,
        ?string $reason = null
    ): ?GradeLog {
        // Normalize strings for comparison
        $oldNorm = is_null($oldValue) ? null : (string) (float) $oldValue;
        $newNorm = is_null($newValue) ? null : (string) (float) $newValue;

        if ($oldNorm === $newNorm) {
            return null;
        }

        $user = Auth::user();
        if (! $user) {
            throw new AuditWriteFailedException('لا يمكن تعديل الدرجات بلا مستخدم موثّق، لذلك أُلغيت العملية.');
        }

        $grade->loadMissing('gradeBatch');
        $batch = $grade->gradeBatch;
        $locked = (bool) $grade->is_locked || ($batch && ($batch->isLocked() || $batch->status === 'HQ_APPROVED'));

        $reason = $reason === null ? null : trim($reason);
        if ($reason === '') {
            $reason = null;
        }
        if ($locked) {
            $min = (int) config('audit.min_reason_length', 5);
            if (mb_strlen((string) $reason) < $min) {
                throw ValidationException::withMessages([
                    'reason' => ["يجب إدخال سبب حقيقي لا يقل عن {$min} أحرف عند تعديل درجة معتمدة أو مقفلة."],
                ]);
            }
        }

        $branchId = $batch->branch_id ?? $user->branch_id;
        if ($branchId === null) {
            throw new AuditWriteFailedException('تعذّر تحديد فرع الدرجة لتسجيل الأثر الجنائي، لذلك أُلغيت العملية.');
        }

        return DB::transaction(function () use ($grade, $modifiedField, $oldValue, $newValue, $ipAddress, $userAgent, $reason, $user, $branchId, $locked) {
            $entryId = app(AuditLedger::class)->record(new AuditRecord(
                eventType: $locked ? 'GRADE_EDIT_AFTER_APPROVAL' : 'GRADE_UPDATED',
                entityType: 'student_grade',
                entityId: $grade->id,
                old: [$modifiedField => $oldValue !== null ? (string) $oldValue : null],
                new: [$modifiedField => $newValue !== null ? (string) $newValue : null],
                reason: $reason,
                actorId: (int) $user->id,
                branchId: (int) $branchId,
                description: "تعديل حقل ({$modifiedField}) في درجة الطالب #{$grade->student_id}.",
                payload: ['student_id' => $grade->student_id, 'course_id' => $grade->course_id, 'grade_batch_id' => $grade->grade_batch_id],
            ));

            return GradeLog::create([
                'student_grade_id' => $grade->id,
                'student_id'       => $grade->student_id,
                'course_id'        => $grade->course_id,
                'branch_id'        => $branchId,
                'modified_field'   => $modifiedField,
                'old_value'        => $oldValue !== null ? (string) $oldValue : null,
                'new_value'        => $newValue !== null ? (string) $newValue : null,
                'user_id'          => $user->id,
                'ip_address'       => $ipAddress,
                'user_agent'       => $userAgent,
                'reason'           => $reason,
                'audit_entry_id'   => $entryId,
            ]);
        });
    }
}
