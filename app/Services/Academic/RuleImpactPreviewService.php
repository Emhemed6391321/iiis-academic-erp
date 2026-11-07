<?php

namespace App\Services\Academic;

use App\Contracts\Academic\MarkSetProvider;
use App\Domain\Rules\Snapshot\RuleSetSnapshot;
use App\Exceptions\Academic\RuleSetException;
use App\Models\RuleSetVersion;

/**
 * Q-003b / FR-078: runs the pure engine over stored mark sets under two versions of the same year and lists who would
 * change. It is strictly read-only: publishing a version never recomputes anything, and this preview stores nothing.
 * The recalculation itself, with central approval, belongs to feature 005.
 */
final class RuleImpactPreviewService
{
    public function __construct(
        private readonly SimulationService $simulation,
        private readonly ?MarkSetProvider $provider = null,
    ) {}

    public function isAvailable(): bool
    {
        return $this->provider !== null;
    }

    /**
     * @param  RuleSetVersion  $proposed  the new version
     * @param  RuleSetVersion  $baseline  the version the stored results were computed with
     * @return array<string, mixed>
     *
     * @throws RuleSetException
     */
    public function preview(RuleSetVersion $proposed, RuleSetVersion $baseline, ?int $level = null): array
    {
        if ($this->provider === null) {
            throw new RuleSetException('NOT_AVAILABLE_YET', 'معاينة الأثر تحتاج إلى مصدر الدرجات المخزنة وسيتوفر مع ميزة الدرجات.');
        }
        if ($proposed->id === $baseline->id) {
            throw new RuleSetException('SAME_VERSION', 'اختر إصدارين مختلفين للمقارنة.');
        }
        $yearId = (int) $proposed->ruleSet()->value('academic_year_id');
        if ($yearId !== (int) $baseline->ruleSet()->value('academic_year_id')) {
            throw new RuleSetException('DIFFERENT_YEARS', 'الإصداران يجب أن يكونا من العام الدراسي نفسه.');
        }

        $snapshotA = $this->simulation->snapshotOf($baseline);
        $snapshotB = $this->simulation->snapshotOf($proposed);

        $evaluated = 0;
        $affected = [];
        foreach ($this->provider->markSetsForYear($yearId, $level) as $set) {
            $evaluated++;
            $input = ['level' => $set->level, 'enrollment_type' => $set->enrollmentType, 'round' => $set->round, 'marks' => $set->marks, 'flags' => ['medical_report' => $set->medicalReport]];
            $changes = $this->changes($snapshotA, $snapshotB, $input);
            if ($changes !== []) {
                $affected[] = [
                    'reference' => $set->reference,
                    'level' => $set->level,
                    'enrollment_type' => $set->enrollmentType,
                    'round' => $set->round,
                    'stored_outcome' => $set->storedOutcome,
                    'stored_rule_set_version_id' => $set->storedRuleSetVersionId,
                    'changes' => $changes,
                ];
            }
        }

        return [
            'baseline' => ['id' => $baseline->id, 'version_no' => $baseline->version_no, 'status' => $baseline->status, 'content_hash' => $snapshotA->contentHash],
            'proposed' => ['id' => $proposed->id, 'version_no' => $proposed->version_no, 'status' => $proposed->status, 'content_hash' => $snapshotB->contentHash],
            'evaluated' => $evaluated,
            'affected_count' => count($affected),
            'affected' => $affected,
        ];
    }

    /**
     * A mark set a version cannot evaluate (no rules for its level) is reported as a change instead of aborting the
     * whole preview.
     *
     * @param  array<string, mixed>  $input
     * @return array<int, array<string, mixed>>
     */
    private function changes(RuleSetSnapshot $snapshotA, RuleSetSnapshot $snapshotB, array $input): array
    {
        $results = [];
        $errors = [];
        foreach (['a' => $snapshotA, 'b' => $snapshotB] as $side => $snapshot) {
            try {
                $results[$side] = $this->simulation->evaluate($snapshot, $input)->toArray();
                $errors[$side] = null;
            } catch (RuleSetException $e) {
                $errors[$side] = $e->codeName;
            }
        }
        if ($errors['a'] !== null || $errors['b'] !== null) {
            return $errors['a'] === $errors['b']
                ? []
                : [['subject_key' => null, 'official_code' => null, 'name' => null, 'field' => 'evaluation', 'a' => $errors['a'] ?? 'OK', 'b' => $errors['b'] ?? 'OK']];
        }

        return $this->simulation->differences($results['a'], $results['b'], resultsOnly: true);
    }
}
