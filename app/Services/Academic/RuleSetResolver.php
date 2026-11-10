<?php

namespace App\Services\Academic;

use App\Domain\Rules\Snapshot\RuleSetSnapshot;
use App\Domain\Rules\Snapshot\SubjectRuleSnapshot;
use App\Domain\Rules\Support\Decimal;
use App\Domain\Rules\Support\Rounding;
use App\Models\RuleSetVersion;
use InvalidArgumentException;

/**
 * The only way other features read rules (INTEGRATION 2): the effective version of a year as an engine snapshot whose
 * stored hash is verified on every read. Nobody reads subject_rules rows directly.
 */
final class RuleSetResolver
{
    public const COMPONENTS = ['COURSEWORK', 'EXAM', 'TOTAL', 'PERIOD'];

    /** Sheets of these periods are always approved centrally, whatever the year policy lists (INTEGRATION 4.2). */
    private const ALWAYS_CENTRAL_PERIOD_KEYS = ['DIPLOMA_FINAL', 'SECOND_ROUND_DIPLOMA'];

    public function __construct(private readonly RuleSetSnapshotBuilder $builder) {}

    /** The effective version: the highest version number among PUBLISHED and FROZEN versions of the year. */
    public function effectiveVersion(int $academicYearId): ?RuleSetVersion
    {
        return RuleSetVersion::query()
            ->whereHas('ruleSet', fn ($q) => $q->where('academic_year_id', $academicYearId))
            ->whereIn('status', [RuleSetVersion::PUBLISHED, RuleSetVersion::FROZEN])
            ->orderByDesc('version_no')
            ->first();
    }

    public function hasEffective(int $academicYearId): bool
    {
        return $this->effectiveVersion($academicYearId) !== null;
    }

    /**
     * @throws NoEffectiveRuleSet
     * @throws RuleSetIntegrityException when the stored snapshot does not match its hash
     */
    public function effectiveFor(int $academicYearId): RuleSetSnapshot
    {
        $version = $this->effectiveVersion($academicYearId) ?? throw new NoEffectiveRuleSet($academicYearId);

        return $this->snapshotOf($version);
    }

    /** @throws RuleSetIntegrityException */
    public function snapshotOf(RuleSetVersion $version): RuleSetSnapshot
    {
        $content = $version->snapshot;
        if (! is_array($content) || $version->content_hash === null || $this->builder->hash($content) !== $version->content_hash) {
            throw new RuleSetIntegrityException($version->id);
        }

        return $this->builder->hydrate($version, $content, $version->content_hash);
    }

    /**
     * Limits of one component of a subject for an enrollment type, or null when the year has no rule for it.
     *
     * @throws InvalidArgumentException for an unknown component
     */
    public function limitsFor(RuleSetSnapshot $snapshot, int $subjectId, string $enrollmentType, string $component, bool $secondRound = false): ?MarkLimits
    {
        if (! in_array($component, self::COMPONENTS, true)) {
            throw new InvalidArgumentException("مكوّن الدرجة غير معروف: {$component}");
        }
        $rule = $this->ruleOf($snapshot, $subjectId, $enrollmentType);
        if ($rule === null) {
            return null;
        }

        return match ($component) {
            'COURSEWORK' => new MarkLimits($rule->maxCoursework),
            // M-6: the cap of one periodic assessment; until the head of studies sets it, the coursework maximum bounds the cell
            'PERIOD' => new MarkLimits($rule->maxPeriod ?? $rule->maxCoursework),
            'EXAM' => $secondRound
                ? new MarkLimits($rule->secondRoundMaxExam ?? $rule->maxExam, $rule->secondRoundExamMin ?? $this->examMinimum($rule))
                : new MarkLimits($rule->maxExam, $this->examMinimum($rule)),
            'TOTAL' => new MarkLimits($rule->maxMark, $rule->minMark),
        };
    }

    /**
     * Whether a sheet of this period must be approved centrally. Driven by policy.central_approval.required_period_keys;
     * the diploma sheets are central regardless of what the policy lists.
     */
    public function requiresCentral(RuleSetSnapshot $snapshot, string $periodKey, string $round, int $levelOrder): bool
    {
        return in_array($periodKey, self::ALWAYS_CENTRAL_PERIOD_KEYS, true)
            || in_array($periodKey, $snapshot->policy->centralPeriodKeys, true);
    }

    private function ruleOf(RuleSetSnapshot $snapshot, int $subjectId, string $enrollmentType): ?SubjectRuleSnapshot
    {
        // a subject belongs to one level, so the level is not part of the signature
        foreach ($snapshot->rules as $bySubject) {
            if (isset($bySubject[$subjectId][$enrollmentType])) {
                return $bySubject[$subjectId][$enrollmentType];
            }
        }

        return null;
    }

    /** Same computation as the engine's exam minimum (SubjectEvaluator::examMinimum), without its trace. */
    private function examMinimum(SubjectRuleSnapshot $rule): ?int
    {
        if ($rule->examMinMode === 'ABSOLUTE') {
            return $rule->examMinValue;
        }
        if ($rule->examMinMode !== 'PERCENT' || $rule->examMinPercentBp === null) {
            return null;
        }
        $exact = Rounding::divide($rule->maxExam * $rule->examMinPercentBp, Decimal::BP_SCALE, 'HALF_UP');

        return Rounding::toWholeMarks($exact, $rule->examMinRounding ?? 'NEAREST');
    }
}
