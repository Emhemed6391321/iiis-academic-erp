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
 */
class GenerateIssuedDocumentJob
{
    use Dispatchable;

    public function __construct(public readonly int $batchId) {}

    public function handle(DocumentIssuanceService $issuance): void
    {
        $batch = DocumentBatch::query()->find($this->batchId);
        if ($batch === null || $batch->status === DocumentBatch::STATUS_DONE) {
            return;
        }
        $actor = User::query()->find($batch->requested_by);
        $type = $batch->type;
        if ($actor === null || $type === null) {
            $this->finish($batch, (array) $batch->results, [['student_id' => 0, 'gate' => 'ERROR', 'message' => 'تعذّر تحديد المستخدم أو نوع الوثيقة للدفعة.']]);

            return;
        }

        $batch->forceFill(['status' => DocumentBatch::STATUS_PROCESSING])->save();
        $request = (array) $batch->request;
        $results = array_values((array) $batch->results);
        $failures = array_values((array) $batch->failures);
        $handled = array_merge(array_column($results, 'student_id'), array_column($failures, 'student_id'));

        $previous = Auth::user();
        Auth::setUser($actor);
        try {
            foreach ((array) ($request['student_ids'] ?? []) as $studentId) {
                $studentId = (int) $studentId;
                if (in_array($studentId, $handled, true)) {
                    continue;
                }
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

        $this->finish($batch, $results, $failures);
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
