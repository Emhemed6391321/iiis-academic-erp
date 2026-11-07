<?php

namespace App\Domain\Rules\Snapshot;

/**
 * Frozen rule set of one academic year and version. The engine reads only this object (no database).
 * rules: level => subject id => enrollment type => SubjectRuleSnapshot.
 */
final readonly class RuleSetSnapshot
{
    /**
     * @param  int[]  $levels  configured level orders (for LEVEL_HAS_NO_RULES)
     * @param  array<string, mixed>  $policyRaw  the policy exactly as stored (validated by PolicyShapeValidator)
     * @param  array<int, array<int, array<string, SubjectRuleSnapshot>>>  $rules
     */
    public function __construct(
        public int $versionId,
        public int $ruleSetId,
        public int $academicYearId,
        public int $versionNo,
        public string $contentHash,
        public int $schemaVersion,
        public array $levels,
        public YearPolicy $policy,
        public array $policyRaw,
        public array $rules,
    ) {}

    /** @param array<string, mixed> $raw */
    public static function fromArray(array $raw): self
    {
        $flat = [];
        foreach ($raw['rules'] ?? [] as $ruleRaw) {
            $flat[] = SubjectRuleSnapshot::fromArray($ruleRaw);
        }
        usort($flat, fn (SubjectRuleSnapshot $a, SubjectRuleSnapshot $b) => [$a->level, $a->sortOrder, $a->subjectId] <=> [$b->level, $b->sortOrder, $b->subjectId]);

        $rules = [];
        foreach ($flat as $rule) {
            $rules[$rule->level][$rule->subjectId][$rule->enrollmentType] = $rule;
        }

        $levels = array_values(array_map('intval', $raw['levels'] ?? array_keys($rules)));

        return new self(
            versionId: (int) $raw['version_id'],
            ruleSetId: (int) ($raw['rule_set_id'] ?? 0),
            academicYearId: (int) ($raw['academic_year_id'] ?? 0),
            versionNo: (int) ($raw['version_no'] ?? 1),
            contentHash: (string) ($raw['content_hash'] ?? ''),
            schemaVersion: (int) ($raw['schema_version'] ?? 1),
            levels: $levels,
            policy: YearPolicy::fromArray($raw['policy'] ?? []),
            policyRaw: $raw['policy'] ?? [],
            rules: $rules,
        );
    }

    public function rule(int $level, int $subjectId, string $enrollmentType): ?SubjectRuleSnapshot
    {
        return $this->rules[$level][$subjectId][$enrollmentType] ?? null;
    }

    /** @return SubjectRuleSnapshot[] rules of one level and enrollment type, in display order */
    public function subjectRules(int $level, string $enrollmentType): array
    {
        $out = [];
        foreach ($this->rules[$level] ?? [] as $byType) {
            if (isset($byType[$enrollmentType])) {
                $out[] = $byType[$enrollmentType];
            }
        }

        return $out;
    }
}
