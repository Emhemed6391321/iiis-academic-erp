<?php

namespace App\Services\Academic;

use App\Models\AcademicReviewItem;
use InvalidArgumentException;

/**
 * Records review items idempotently: the same (kind, entity type, entity id) never creates a second row,
 * and an item that was resolved is not reopened by a later run (backfill, seeds and imports can rerun safely).
 */
final class ReviewItemRecorder
{
    /** @param  array<string, mixed>  $detail */
    public function record(string $kind, string $entityType, int|string|null $entityId, array $detail = []): AcademicReviewItem
    {
        if (! in_array($kind, AcademicReviewItem::KINDS, true)) {
            throw new InvalidArgumentException("نوع عنصر المراجعة غير معروف: {$kind}");
        }

        $existing = AcademicReviewItem::query()
            ->where('kind', $kind)
            ->where('entity_type', $entityType)
            ->when($entityId === null, fn ($q) => $q->whereNull('entity_id'), fn ($q) => $q->where('entity_id', $entityId))
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        return AcademicReviewItem::create([
            'kind' => $kind,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'detail' => $detail,
            'created_at' => now(),
        ]);
    }
}
