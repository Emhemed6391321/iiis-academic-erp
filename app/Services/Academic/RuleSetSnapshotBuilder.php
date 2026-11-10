<?php

namespace App\Services\Academic;

use App\Domain\Rules\Snapshot\RuleSetSnapshot;
use App\Domain\Rules\Support\Decimal;
use App\Models\RuleSetVersion;
use App\Models\StudyYear;
use Illuminate\Support\Facades\DB;

/**
 * Turns the rows of a rule-set version into the frozen snapshot content and its canonical SHA-256 (research R5).
 *
 * Content shape (what is stored in rule_set_versions.snapshot and hashed):
 *   {schema_version, levels: int[], policy: {...}, rules: [flat rule arrays]}
 * Marks are stored as decimal strings ("80.00") so no float ever reaches the hash. The hash does not depend on key
 * order (objects are key-sorted, lists keep their order), so a database that reorders JSON keys cannot break it.
 */
final class RuleSetSnapshotBuilder
{
    private const DECIMAL_FIELDS = ['max_mark', 'min_mark', 'max_coursework', 'max_exam', 'exam_min_value', 'raise_points', 'second_round_max_exam'];
    private const BOOLEAN_FIELDS = ['require_total_min', 'require_exam_min', 'raise_in_second_round', 'is_exemptible'];

    /**
     * @param  array<string, mixed>|null  $frozen  stored content whose level list and subject names are reused (used by
     *                                              rules:verify so a later catalogue rename cannot look like tampering)
     * @return array<string, mixed>
     */
    public function content(RuleSetVersion $version, ?array $frozen = null): array
    {
        $yearId = (int) $version->ruleSet()->value('academic_year_id');
        $levels = $frozen['levels'] ?? StudyYear::query()->orderBy('level_order')->pluck('level_order')->map(fn ($v) => (int) $v)->all();
        $frozenNames = [];
        foreach ($frozen['rules'] ?? [] as $rule) {
            $frozenNames[(int) $rule['subject_id']] = ['name' => $rule['name'], 'official_code' => $rule['official_code']];
        }
        $yearNames = DB::table('subject_year_names')->where('academic_year_id', $yearId)->pluck('name', 'subject_id')->all();

        $rows = DB::table('subject_rules as r')
            ->join('study_years as y', 'y.id', '=', 'r.study_year_id')
            ->join('subjects as s', 's.id', '=', 'r.subject_id')
            ->where('r.rule_set_version_id', $version->id)
            ->select('r.*', 'y.level_order', 's.official_code', 's.default_name')
            ->get();

        // display order of subjects inside a level: official code first, then id
        $order = [];
        foreach ($rows->sortBy(fn ($r) => sprintf('%05d-%010d', $r->level_order, $r->official_code ?? 0) . '-' . sprintf('%010d', $r->subject_id)) as $row) {
            $order[$row->level_order][$row->subject_id] ??= count($order[$row->level_order] ?? []) + 1;
        }

        $rules = [];
        foreach ($rows as $row) {
            $name = $frozenNames[$row->subject_id]['name'] ?? ($yearNames[$row->subject_id] ?? $row->default_name);
            $rule = [
                'level' => (int) $row->level_order,
                'subject_id' => (int) $row->subject_id,
                'official_code' => $frozenNames[$row->subject_id]['official_code'] ?? ($row->official_code !== null ? (int) $row->official_code : null),
                'name' => (string) $name,
                'enrollment_type' => $row->enrollment_type,
                'sort_order' => $order[$row->level_order][$row->subject_id],
                'exam_min_mode' => $row->exam_min_mode,
                'exam_min_percent_bp' => $row->exam_min_percent_bp !== null ? (int) $row->exam_min_percent_bp : null,
                'exam_min_rounding' => $row->exam_min_rounding,
                'raise_scope' => $row->raise_scope,
                'term_scheme' => $row->term_scheme,
                'combine_method' => $row->combine_method,
                'terms' => $this->decodeTerms($row->terms),
            ];
            foreach (self::DECIMAL_FIELDS as $field) {
                $rule[$field] = $row->{$field} === null ? null : Decimal::format(Decimal::fromScalar($row->{$field}));
            }
            // M-6: a NULL cap is omitted, so snapshots (and hashes) of years that never set it stay byte-identical
            if ($row->max_period !== null) {
                $rule['max_period'] = Decimal::format(Decimal::fromScalar($row->max_period));
            }
            // A NULL second-round criterion is omitted too, for the same reason: published hashes stay as they were.
            foreach (['second_round_min_mark', 'second_round_exam_min'] as $field) {
                if ($row->{$field} !== null) {
                    $rule[$field] = Decimal::format(Decimal::fromScalar($row->{$field}));
                }
            }
            foreach (self::BOOLEAN_FIELDS as $field) {
                $rule[$field] = (bool) $row->{$field};
            }
            $rules[] = $rule;
        }
        usort($rules, fn (array $a, array $b) => [$a['level'], $a['sort_order'], $a['subject_id'], $a['enrollment_type']] <=> [$b['level'], $b['sort_order'], $b['subject_id'], $b['enrollment_type']]);

        return [
            'schema_version' => (int) $version->policy_schema_version,
            'levels' => array_values($levels),
            'policy' => $version->policy,
            'rules' => $rules,
        ];
    }

    /** SHA-256 of the canonical JSON of the content (key order independent). */
    public function hash(array $content): string
    {
        return hash('sha256', json_encode($this->canonical($content), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** Hydrates the engine snapshot from stored (or freshly built) content. */
    public function hydrate(RuleSetVersion $version, array $content, ?string $hash = null): RuleSetSnapshot
    {
        return RuleSetSnapshot::fromArray($content + [
            'version_id' => $version->id,
            'rule_set_id' => $version->rule_set_id,
            'academic_year_id' => (int) $version->ruleSet()->value('academic_year_id'),
            'version_no' => $version->version_no,
            'content_hash' => $hash ?? $this->hash($content),
        ]);
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $mapped = array_map(fn ($v) => $this->canonical($v), $value);
        if (! array_is_list($mapped)) {
            ksort($mapped, SORT_STRING);
        }

        return $mapped;
    }

    /** @return array<int, array<string, mixed>> */
    private function decodeTerms(mixed $terms): array
    {
        if (is_string($terms)) {
            $terms = json_decode($terms, true, 512, JSON_THROW_ON_ERROR);
        }

        return array_values((array) $terms);
    }
}
