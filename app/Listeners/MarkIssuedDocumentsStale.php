<?php

namespace App\Listeners;

use App\Events\ResultsChanged;
use App\Models\IssuedDocument;
use App\Models\IssuedDocumentEvent;
use Illuminate\Support\Facades\DB;

/**
 * Feature 006 (T050): when results change after a document was issued, VALID documents of those enrollments are only FLAGGED
 * (`source_changed_at`) so the office can decide to reissue. The archived snapshot and file are never altered. Idempotent.
 */
class MarkIssuedDocumentsStale
{
    public function handle(ResultsChanged $event): void
    {
        if ($event->enrollmentIds === []) {
            return;
        }
        $documents = IssuedDocument::withoutGlobalScopes()
            ->whereIn('enrollment_id', $event->enrollmentIds)
            ->where('status', IssuedDocument::STATUS_VALID)
            ->whereNull('source_changed_at')
            ->get();

        foreach ($documents as $document) {
            DB::transaction(function () use ($document, $event): void {
                $document->forceFill(['source_changed_at' => now()])->save();
                IssuedDocumentEvent::create([
                    'issued_document_id' => $document->id, 'event' => 'SOURCE_CHANGED',
                    'meta' => ['cause' => $event->cause, 'round' => $event->round, 'academic_year_id' => $event->academicYearId],
                ]);
            });
        }
    }
}
