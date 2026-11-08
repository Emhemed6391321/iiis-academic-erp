<?php

namespace App\Services\Reports;

use App\Domain\Rules\Snapshot\YearPolicy;
use App\Services\Academic\NoEffectiveRuleSet;
use App\Services\Academic\RuleSetIntegrityException;
use App\Services\Academic\RuleSetResolver;

/**
 * What the reports read from a year's policy (feature 003 through RuleSetResolver, never hard-coded): the top-N, the tie style
 * and the grade bands. A year without a published rule set (or with a damaged one) falls back to the configured data fallback
 * and the report says so; nothing is invented from a literal in the query classes.
 */
class YearReportPolicy
{
    public function __construct(private readonly RuleSetResolver $resolver) {}

    private function policy(int $yearId): ?YearPolicy
    {
        try {
            return $this->resolver->effectiveFor($yearId)->policy;
        } catch (NoEffectiveRuleSet|RuleSetIntegrityException) {
            return null;
        }
    }

    public function hasPolicy(int $yearId): bool
    {
        return $this->policy($yearId) !== null;
    }

    public function topStudentsCount(int $yearId): int
    {
        return max(1, $this->policy($yearId)?->topStudentsCount ?? (int) config('reports.top_students_fallback', 10));
    }

    public function tieMode(int $yearId): string
    {
        $mode = $this->policy($yearId)?->tieMode ?? (string) config('reports.tie_mode', 'DENSE');

        return in_array($mode, TopStudentsRanker::MODES, true) ? $mode : 'DENSE';
    }

    /** @return list<array{key: string, label: string, from_bp: int}> ascending by lower bound */
    public function gradeBands(int $yearId): array
    {
        $bands = array_map(fn ($b) => ['key' => $b->key, 'label' => $b->label, 'from_bp' => $b->fromBp], $this->policy($yearId)?->gradeBands ?? []);
        usort($bands, fn ($a, $b) => $a['from_bp'] <=> $b['from_bp']);

        return $bands;
    }

    public static function tieNote(string $mode, int $n): string
    {
        return match ($mode) {
            'COMPETITION' => "الترتيب تنافسي: المتعادلون بالرتبة نفسها والذي يليهم يتخطى (1، 2، 2، 4)؛ تُدرج كل رتبة حتى {$n}.",
            'EXACT_N' => "تُقتطع القائمة عند أول {$n} طالباً حتى لو تعادل آخرهم مع غيره.",
            default => "ترتيب كثيف: المتعادلون بالرتبة نفسها والذي يليهم يأخذ الرتبة التالية مباشرة (1، 2، 2، 3)؛ تُدرج كل رتبة حتى {$n} وقد تزيد القائمة عن {$n} عند التعادل.",
        };
    }
}
