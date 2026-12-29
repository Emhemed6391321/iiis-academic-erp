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
    public const COMPONENTS = ['COURSEWORK', 'EXAM', 'TOTAL', 'PERIOD', 'PERIOD_EXAM'];

    /** Sheets of these periods are always approved centrally, whatever the year policy lists (INTEGRATION 4.2). */
    private const ALWAYS_CENTRAL_PERIOD_KEYS = ['DIPLOMA_FINAL', 'SECOND_ROUND_DIPLOMA'];

    /** period_key => [rule term key, field]; the same mapping the result computation uses. */
    private const TERM_OF_PERIOD = [
        'S1_COURSEWORK' => ['S1', 'coursework'], 'S1_EXAM' => ['S1', 'exam'],
        'S2_COURSEWORK' => ['S2', 'coursework'], 'S2_EXAM' => ['S2', 'exam'],
        'P1_COURSEWORK' => ['P1', 'coursework'], 'P2_COURSEWORK' => ['P2', 'coursework'],
        'P1_EXAM' => ['P1', 'exam'], 'P2_EXAM' => ['P2', 'exam'],
        'DIPLOMA_FINAL' => ['FINAL', 'exam'],
    ];

    public function __construct(private readonly RuleSetSnapshotBuilder $builder) {}

    /** The version in force: the year's one PUBLISHED version, otherwise the last FROZEN one (results were finally approved on it). */
    public function effectiveVersion(int $academicYearId): ?RuleSetVersion
    {
        return RuleSetVersion::query()
            ->whereHas('ruleSet', fn ($q) => $q->where('academic_year_id', $academicYearId))
            ->whereIn('status', [RuleSetVersion::PUBLISHED, RuleSetVersion::FROZEN])
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [RuleSetVersion::PUBLISHED])->orderByDesc('published_at')->orderByDesc('version_no')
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
    public function limitsFor(RuleSetSnapshot $snapshot, int $subjectId, string $enrollmentType, string $component, bool $secondRound = false, ?string $periodKey = null): ?MarkLimits
    {
        if (! in_array($component, self::COMPONENTS, true)) {
            throw new InvalidArgumentException("مكوّن الدرجة غير معروف: {$component}");
        }
        $rule = $this->ruleOf($snapshot, $subjectId, $enrollmentType);
        if ($rule === null) {
            return null;
        }

        // The exam of a periodic assessment (grade 3) exists only when the rule gives its period an exam cap; without one the
        // period is a single mark and the exam sheet holds nobody (a cap of 0 means the field does not exist).
        if ($component === 'PERIOD_EXAM') {
            $periodTerm = $this->termOf($rule, $periodKey);

            return new MarkLimits($periodTerm !== null && $periodTerm[1] === 'exam' ? (int) ($periodTerm[0]->maxExam ?? 0) : 0);
        }

        // A sheet of one term is bounded by that term's cap (the engine refuses a mark above it), not by the whole-year cap.
        $term = $secondRound ? null : $this->termOf($rule, $periodKey);
        if ($term !== null) {
            [$termRule, $field] = $term;
            if ($field === 'coursework' && $termRule->maxCoursework !== null && in_array($component, ['COURSEWORK', 'PERIOD'], true)) {
                return new MarkLimits($component === 'PERIOD' && $rule->maxPeriod !== null ? min($rule->maxPeriod, $termRule->maxCoursework) : $termRule->maxCoursework);
            }
            if ($field === 'exam' && $termRule->maxExam !== null && $component === 'EXAM') {
                return new MarkLimits($termRule->maxExam, $termRule->minExam);
            }
        }

        return match ($component) {
            'COURSEWORK' => new MarkLimits($rule->maxCoursework),
            // M-6: the cap of one periodic assessment; until the head of studies sets it, the coursework maximum bounds the cell
            'PERIOD' => new MarkLimits($rule->maxPeriod ?? $rule->maxCoursework),
            'PERIOD_EXAM' => new MarkLimits(0),
            'EXAM' => $secondRound
                ? new MarkLimits($rule->secondRoundMaxExam ?? $rule->maxExam, $rule->secondRoundExamMin ?? $this->examMinimum($rule))
                : new MarkLimits($rule->maxExam, $this->examMinimum($rule)),
            'TOTAL' => new MarkLimits($rule->maxMark, $rule->minMark),
        };
    }

    /**
     * The three limit columns of one mark cell. $uncapped: an excused-absence sitting of a later round, judged as a first-round one.
     *
     * @return array{max_value: ?string, min_value: ?string, is_required: bool}
     */
    public function cellLimits(RuleSetSnapshot $snapshot, int $levelOrder, int $subjectId, string $enrollmentType, string $component, string $periodKey, bool $computerExempt, bool $uncapped): array
    {
        $secondRound = in_array($periodKey, ['SECOND_ROUND', 'SECOND_ROUND_DIPLOMA'], true) && ! $uncapped;
        $limits = $this->limitsFor($snapshot, $subjectId, $enrollmentType, $component, $secondRound, $periodKey);
        $exempt = $computerExempt && ($snapshot->rule($levelOrder, $subjectId, $enrollmentType)?->isExemptible ?? false);
        $money = fn (?int $hundredths): ?string => $hundredths === null ? null : number_format($hundredths / 100, 2, '.', '');

        return ['max_value' => $money($limits?->max), 'min_value' => $money($limits?->min), 'is_required' => $limits !== null && $limits->max > 0 && ! $exempt];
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

    /** @return array{0: \App\Domain\Rules\Snapshot\TermRule, 1: string}|null the rule term a period's sheet feeds and the field it fills */
    private function termOf(SubjectRuleSnapshot $rule, ?string $periodKey): ?array
    {
        $map = self::TERM_OF_PERIOD[$periodKey ?? ''] ?? null;
        if ($map === null) {
            return null;
        }
        foreach ($rule->terms as $termRule) {
            if ($termRule->key === $map[0]) {
                return [$termRule, $map[1]];
            }
        }

        return null;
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
