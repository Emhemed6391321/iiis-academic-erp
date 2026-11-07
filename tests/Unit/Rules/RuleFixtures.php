<?php

namespace Tests\Unit\Rules;

use App\Domain\Rules\Input\EvaluationContext;
use App\Domain\Rules\Snapshot\RuleSetSnapshot;

/** Loads the golden fixtures (tests/Fixtures/academic) as plain data. No database, no application container. */
final class RuleFixtures
{
    public static function path(string $relative): string
    {
        return dirname(__DIR__, 2) . '/Fixtures/academic/' . $relative;
    }

    /** @return array<string, mixed> */
    public static function raw(string $relative): array
    {
        return json_decode((string) file_get_contents(self::path($relative)), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param  callable(array<string,mixed>):array<string,mixed>|null  $mutate */
    public static function snapshot(string $name, ?callable $mutate = null): RuleSetSnapshot
    {
        $raw = self::raw("rulesets/{$name}.json");

        return RuleSetSnapshot::fromArray($mutate ? $mutate($raw) : $raw);
    }

    /** Every rule of the snapshot raw data is set to "no raise" (used to isolate other behaviour). */
    public static function withoutRaise(array $raw): array
    {
        foreach ($raw['rules'] as $i => $rule) {
            $raw['rules'][$i]['raise_points'] = null;
            $raw['rules'][$i]['raise_scope'] = 'NONE';
            $raw['rules'][$i]['raise_in_second_round'] = false;
        }

        return $raw;
    }

    /** Sets one field on one rule (matched by subject id and enrollment type). */
    public static function setRule(array $raw, int $subjectId, string $type, string $field, mixed $value): array
    {
        foreach ($raw['rules'] as $i => $rule) {
            if ((int) $rule['subject_id'] === $subjectId && $rule['enrollment_type'] === $type) {
                $raw['rules'][$i][$field] = $value;
            }
        }

        return $raw;
    }

    public static function ctx(int $level, string $type, string $round, bool $medicalReport = false): EvaluationContext
    {
        return new EvaluationContext($level, $type, $round, $medicalReport);
    }

    /** @return array<int|string, mixed> the "subjects" map of a marks fixture */
    public static function marksSubjects(string $relative): array
    {
        return self::raw($relative)['subjects'];
    }
}
