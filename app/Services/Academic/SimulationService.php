<?php

namespace App\Services\Academic;

use App\Domain\Rules\Engine\RuleEngine;
use App\Domain\Rules\Input\EvaluationContext;
use App\Domain\Rules\Input\StudentMarks;
use App\Domain\Rules\Input\SubjectMarks;
use App\Domain\Rules\Result\LevelResult;
use App\Domain\Rules\Snapshot\RuleSetSnapshot;
use App\Exceptions\Academic\RuleSetException;
use App\Models\RuleSetVersion;
use InvalidArgumentException;
use Throwable;

/**
 * Preview / simulation of trial marks against any rule-set version, draft or not (FR-064..067). It runs the same pure
 * engine as the real result flows and performs NO write of any kind: it only reads the version rows (drafts) or the
 * stored, hash-verified snapshot (published / frozen). No academic number lives here; everything comes from the version.
 */
final class SimulationService
{
    private const LEVEL_FIELDS = ['total_mark', 'total_max', 'percent_bp', 'outcome', 'passed_all_subjects'];
    private const SUBJECT_FIELDS = ['status', 'mark', 'max', 'min', 'raised', 'reason_codes'];
    /** Applied-rule fields that are not a change of outcome: the impact preview skips them, the side-by-side view shows them. */
    private const RULE_ONLY_FIELDS = ['max', 'min'];
    private const EXPECTED_KEYS = ['total_mark', 'total_max', 'percent_bp', 'percent_display', 'grade_band', 'outcome'];

    public function __construct(
        private readonly RuleSetSnapshotBuilder $builder,
        private readonly RuleSetResolver $resolver,
    ) {}

    /**
     * Engine snapshot of any version. A draft is built live from its rows (never stored); a published or frozen
     * version uses its stored snapshot after the hash check.
     *
     * @throws RuleSetIntegrityException
     */
    public function snapshotOf(RuleSetVersion $version): RuleSetSnapshot
    {
        if ($version->status === RuleSetVersion::DRAFT) {
            return $this->builder->hydrate($version, $this->builder->content($version));
        }

        return $this->resolver->snapshotOf($version);
    }

    /**
     * @param  array<string, mixed>  $input  level, enrollment_type, round, marks, flags
     * @return array{version: array<string, mixed>, result: array<string, mixed>}
     *
     * @throws RuleSetException
     */
    public function simulate(RuleSetVersion $version, array $input): array
    {
        $snapshot = $this->snapshotOf($version);

        return ['version' => $this->versionSummary($version, $snapshot), 'result' => $this->evaluate($snapshot, $input)->toArray()];
    }

    /**
     * Both versions side by side plus every difference (SC-011).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function compare(RuleSetVersion $a, RuleSetVersion $b, array $input): array
    {
        $first = $this->simulate($a, $input);
        $second = $this->simulate($b, $input);

        return $first + [
            'compare_with' => $second,
            'differences' => $this->differences($first['result'], $second['result']),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws RuleSetException
     */
    public function evaluate(RuleSetSnapshot $snapshot, array $input): LevelResult
    {
        $level = (int) $input['level'];
        $type = (string) $input['enrollment_type'];
        $rules = $snapshot->subjectRules($level, $type);
        if ($rules === []) {
            throw new RuleSetException('NO_RULES_FOR_LEVEL', "لا توجد قواعد للمستوى {$level} وصفة القيد {$type} في هذا الإصدار.");
        }

        $byCode = [];
        $byId = [];
        foreach ($rules as $rule) {
            $byId[$rule->subjectId] = $rule->subjectId;
            if ($rule->officialCode !== null) {
                $byCode[$rule->officialCode] = $rule->subjectId;
            }
        }
        $marks = [];
        foreach (self::checkMarks((array) ($input['marks'] ?? [])) as $key => $data) {
            $marks[$byCode[$key] ?? $byId[$key] ?? $key] = $data;
        }
        $flags = (array) ($input['flags'] ?? []);

        try {
            return (new RuleEngine())->evaluate(
                $snapshot,
                StudentMarks::fromArray($marks),
                new EvaluationContext($level, $type, (string) $input['round'], (bool) ($flags['medical_report'] ?? false)),
            );
        } catch (InvalidArgumentException $e) {
            throw new RuleSetException('INVALID_MARKS', $e->getMessage());
        }
    }

    /**
     * Shape check of pasted marks, independent of any version: numeric keys, each value a marks array the engine accepts.
     *
     * @param  array<int|string, mixed>  $marks
     * @return array<int, array<string, mixed>> key (official code or subject id) => raw marks
     *
     * @throws RuleSetException
     */
    public static function checkMarks(array $marks): array
    {
        $out = [];
        foreach ($marks as $key => $data) {
            if (! is_int($key) && ! (is_string($key) && ctype_digit($key))) {
                throw new RuleSetException('INVALID_MARKS', "مفتاح المقرر «{$key}» يجب أن يكون الرمز الرسمي أو رقم المقرر.");
            }
            if (! is_array($data)) {
                throw new RuleSetException('INVALID_MARKS', "درجات المقرر {$key} يجب أن تكون كائناً.");
            }
            try {
                SubjectMarks::fromArray((int) $key, $data);
            } catch (Throwable $e) {
                throw new RuleSetException('INVALID_MARKS', "درجات المقرر {$key} غير صالحة: " . ($e instanceof InvalidArgumentException ? $e->getMessage() : 'قيمة غير مقروءة.'));
            }
            $out[(int) $key] = $data;
        }

        return $out;
    }

    /**
     * Value-level differences between two level results (arrays from LevelResult::toArray). subject_key is null for
     * level-wide fields. With $resultsOnly a changed limit (max / min) alone is not a difference, only changed outcomes are.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @return array<int, array{subject_key: ?int, official_code: ?int, name: ?string, field: string, a: mixed, b: mixed}>
     */
    public function differences(array $a, array $b, bool $resultsOnly = false): array
    {
        $out = [];
        $levelA = $this->levelView($a);
        $levelB = $this->levelView($b);
        foreach ($levelA as $field => $value) {
            if ($value !== $levelB[$field]) {
                $out[] = ['subject_key' => null, 'official_code' => null, 'name' => null, 'field' => $field, 'a' => $value, 'b' => $levelB[$field]];
            }
        }

        $subjectsA = array_column($a['subjects'] ?? [], null, 'subject_key');
        $subjectsB = array_column($b['subjects'] ?? [], null, 'subject_key');
        foreach (array_unique([...array_keys($subjectsA), ...array_keys($subjectsB)]) as $key) {
            $sa = $subjectsA[$key] ?? null;
            $sb = $subjectsB[$key] ?? null;
            foreach (self::SUBJECT_FIELDS as $field) {
                if ($resultsOnly && in_array($field, self::RULE_ONLY_FIELDS, true)) {
                    continue;
                }
                $va = $sa[$field] ?? null;
                $vb = $sb[$field] ?? null;
                if ($va !== $vb) {
                    $out[] = [
                        'subject_key' => (int) $key, 'official_code' => $sa['official_code'] ?? $sb['official_code'] ?? null,
                        'name' => $sa['name'] ?? $sb['name'] ?? null, 'field' => $field, 'a' => $va, 'b' => $vb,
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * Keys of the saved expectation that the result no longer matches (empty means it still holds).
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>|null  $expected
     * @return string[]
     */
    public function mismatches(array $result, ?array $expected): array
    {
        $actual = [
            'total_mark' => $result['total_mark'] ?? null,
            'total_max' => $result['total_max'] ?? null,
            'percent_bp' => $result['percent_bp'] ?? null,
            'percent_display' => $result['percent_display'] ?? null,
            'grade_band' => $result['grade_band']['key'] ?? null,
            'outcome' => $result['outcome'] ?? null,
        ];
        $out = [];
        foreach (self::EXPECTED_KEYS as $key) {
            if (array_key_exists($key, $expected ?? []) && $expected[$key] !== $actual[$key]) {
                $out[] = $key;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function levelView(array $result): array
    {
        $view = [];
        foreach (self::LEVEL_FIELDS as $field) {
            $view[$field] = $result[$field] ?? null;
        }
        $view['grade_band'] = $result['grade_band']['key'] ?? null;
        $view['second_round_eligible'] = $result['second_round_eligibility']['eligible'] ?? null;
        $view['absence_limit'] = $result['absence']['limit'] ?? null;
        $view['absence_blocks_second_round'] = $result['absence']['blocks_second_round'] ?? null;

        return $view;
    }

    /** @return array<string, mixed> */
    private function versionSummary(RuleSetVersion $version, RuleSetSnapshot $snapshot): array
    {
        return [
            'id' => $version->id,
            'version_no' => $version->version_no,
            'status' => $version->status,
            'content_hash' => $snapshot->contentHash,
        ];
    }
}
