<?php

namespace App\Jobs;

use App\Models\DocumentBatch;
use App\Models\User;
use App\Services\Documents\DocumentIssuanceService;
use App\Services\Documents\Exceptions\IssuanceBlocked;
use App\Services\Documents\IssueRequest;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Issues the documents of one batch, student by student (feature 006 T069). It is safe to run synchronously: the endpoint never
 * dispatches it to a queue; `documents:process-batch` (scheduled every minute) and tests call it directly, so no queue worker is
 * required. A student the gate refuses is listed in `failures` and never stops the others. Re-running a batch skips students already
 * recorded in `results` or `failures`, so a resumed run never issues twice.
 *
 * The server runs no scheduler, so the batch screen's «تحديث» also runs this job with $maxStudents (POST /documents/batch/{id}/run):
 * each call issues the next few students and puts the batch back to PENDING until all are handled. A run first claims the batch with
 * one conditional UPDATE (PENDING, or PROCESSING left by a process dead for 10 minutes); a second caller gets nothing to do, so two
 * clicks or the command and a click never issue the same student twice.
 */
class GenerateIssuedDocumentJob
{
    use Dispatchable;

    public function __construct(public readonly int $batchId, public readonly ?int $maxStudents = null) {}

    public function handle(DocumentIssuanceService $issuance): void
    {
        if (! self::claim($this->batchId)) {
            return;
        }
        $batch = DocumentBatch::query()->find($this->batchId);
        if ($batch === null) {
            return;
        }
        $actor = User::query()->find($batch->requested_by);
        $type = $batch->type;
        if ($actor === null || $type === null) {
            $this->finish($batch, (array) $batch->results, [['student_id' => 0, 'gate' => 'ERROR', 'message' => 'تعذّر تحديد المستخدم أو نوع الوثيقة للدفعة.']]);

            return;
        }

        $request = (array) $batch->request;
        $results = array_values((array) $batch->results);
        $failures = array_values((array) $batch->failures);
        $handled = array_merge(array_column($results, 'student_id'), array_column($failures, 'student_id'));

        $previous = Auth::user();
        Auth::setUser($actor);
        $handledNow = 0;
        $more = false;
        try {
            foreach ((array) ($request['student_ids'] ?? []) as $studentId) {
                $studentId = (int) $studentId;
                if (in_array($studentId, $handled, true)) {
                    continue;
                }
                if ($this->maxStudents !== null && $handledNow >= $this->maxStudents) {
                    $more = true;
                    break;
                }
                $handledNow++;
                try {
                    $document = $issuance->issue(new IssueRequest($type->code, $studentId, null, $request['round'] ?? null, (array) ($request['params'] ?? []), (string) ($request['term'] ?? 'YEAR')), $actor);
                    $results[] = ['student_id' => $studentId, 'document_id' => $document->id, 'serial_label' => $document->serial_label];
                } catch (IssuanceBlocked $e) {
                    $failures[] = ['student_id' => $studentId, 'gate' => $e->errorCode, 'message' => $e->getMessage()];
                } catch (Throwable $e) {
                    Log::warning('documents batch: issuing failed for a student', ['batch' => $batch->id, 'student_id' => $studentId, 'error' => $e->getMessage()]);
                    $failures[] = ['student_id' => $studentId, 'gate' => 'ERROR', 'message' => 'تعذّر إصدار الوثيقة لهذا الطالب؛ حاول مرة أخرى لاحقاً.'];
                }
                $batch->forceFill(['results' => $results, 'failures' => $failures, 'done' => count($results)])->save();
            }
        } finally {
            $previous ? Auth::setUser($previous) : Auth::forgetUser();
        }

        if ($more) {
            // released for the next call; results and failures are already saved student by student
            $batch->forceFill(['status' => DocumentBatch::STATUS_PENDING])->save();

            return;
        }
        $this->finish($batch, $results, $failures);
    }

    /** One conditional UPDATE, so only one process at a time works on a batch. */
    private static function claim(int $batchId): bool
    {
        return DocumentBatch::query()->whereKey($batchId)
            ->where(fn ($q) => $q->where('status', DocumentBatch::STATUS_PENDING)
                ->orWhere(fn ($stuck) => $stuck->where('status', DocumentBatch::STATUS_PROCESSING)->where('updated_at', '<', now()->subMinutes(10))))
            ->update(['status' => DocumentBatch::STATUS_PROCESSING, 'updated_at' => now()]) === 1;
    }

    /** @param  array<int, array<string, mixed>>  $results */
    private function finish(DocumentBatch $batch, array $results, array $failures): void
    {
        $batch->forceFill([
            'results' => $results, 'failures' => $failures, 'done' => count($results),
            'status' => DocumentBatch::STATUS_DONE, 'finished_at' => now(),
        ])->save();
    }
}
