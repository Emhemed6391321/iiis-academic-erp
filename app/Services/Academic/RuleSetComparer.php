<?php

namespace App\Services\Academic;

use App\Models\RuleSetVersion;

/**
 * Value-by-value comparison of two rule-set versions over flat dotted keys (contracts/api.md "compare").
 * Paths: policy.<dotted>, rules.<level>.<subject id>.<TYPE>.<field>, rules.<...>.terms.<term key>.<field>, levels.
 * A key present in only one side is "added" (only in b) or "removed" (only in a); different values are "changed".
 */
final class RuleSetComparer
{
    /** Derived or display-only rule fields that are not compared. */
    private const SKIPPED_RULE_FIELDS = ['level', 'subject_id', 'enrollment_type', 'name', 'official_code', 'sort_order'];

    public function __construct(private readonly RuleSetSnapshotBuilder $builder) {}

    /** @return array<int, array{path: string, a: mixed, b: mixed, change: string}> */
    public function compare(RuleSetVersion $a, RuleSetVersion $b): array
    {
        return $this->diff($this->flatten($this->builder->content($a)), $this->flatten($this->builder->content($b)));
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @return array<int, array{path: string, a: mixed, b: mixed, change: string}>
     */
    public function diff(array $a, array $b): array
    {
        $out = [];
        foreach ($a as $path => $value) {
            if (! array_key_exists($path, $b)) {
                $out[] = ['path' => $path, 'a' => $value, 'b' => null, 'change' => 'removed'];
            } elseif ($b[$path] !== $value) {
                $out[] = ['path' => $path, 'a' => $value, 'b' => $b[$path], 'change' => 'changed'];
            }
        }
        foreach ($b as $path => $value) {
            if (! array_key_exists($path, $a)) {
                $out[] = ['path' => $path, 'a' => null, 'b' => $value, 'change' => 'added'];
            }
        }
        usort($out, fn (array $x, array $y) => strnatcmp($x['path'], $y['path']));

        return $out;
    }

    /**
     * Flat dotted view of a snapshot content (or of any nested array under $prefix).
     *
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    public function flatten(array $content): array
    {
        $flat = [];
        $this->walk($content['policy'] ?? [], 'policy', $flat);
        $flat['levels'] = implode(',', $content['levels'] ?? []);
        foreach ($content['rules'] ?? [] as $rule) {
            $prefix = "rules.{$rule['level']}.{$rule['subject_id']}.{$rule['enrollment_type']}";
            foreach ($rule as $field => $value) {
                if (in_array($field, self::SKIPPED_RULE_FIELDS, true)) {
                    continue;
                }
                if ($field === 'terms') {
                    foreach ($value as $term) {
                        $this->walk(array_diff_key($term, ['key' => 1]), "{$prefix}.terms.{$term['key']}", $flat);
                    }

                    continue;
                }
                $flat["{$prefix}.{$field}"] = $value;
            }
        }

        return $flat;
    }

    /** @param array<string, mixed> $flat */
    public function walk(mixed $value, string $path, array &$flat): void
    {
        if (is_array($value) && $value !== []) {
            foreach ($value as $key => $child) {
                $this->walk($child, "{$path}.{$key}", $flat);
            }

            return;
        }
        $flat[$path] = $value === [] ? '[]' : $value;
    }
}
