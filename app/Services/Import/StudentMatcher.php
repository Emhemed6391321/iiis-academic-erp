<?php

namespace App\Services\Import;

use App\Services\Academic\SubjectNameNormalizer;

/**
 * Who a staged student row is (FR-017..FR-019), as pure functions over what the validator already looked up:
 *   - the live students its identifiers point at (national id, passport / administrative number, legacy number, ministry
 *     number): none -> create, one -> exact link, several -> conflict (hold for a person);
 *   - with no identifier match, a live student born on the SAME date whose name is close (normalised: diacritics, alef /
 *     ya / ta-marbuta; at least name_parts_min of the four names equal and similarity >= name_similarity_min) ->
 *     needs_review (hold). A look-alike is NEVER linked automatically.
 * Birth date is mandatory in the students file (client decision H-4), so the date check can be relied upon.
 */
final class StudentMatcher
{
    /**
     * @param  int[]  $identifierMatches  live student ids that any identifier of the row points at
     * @param  array<string, mixed>  $values  the staged row values
     * @param  array<int, object>  $sameBirthDate  live students born on the row's birth date (id + the four name columns)
     * @return array{status: string, student_id: ?int, planned: string}
     */
    public static function decide(array $identifierMatches, array $values, array $sameBirthDate): array
    {
        $ids = array_values(array_unique($identifierMatches));
        if (count($ids) > 1) {
            return ['status' => 'conflict', 'student_id' => null, 'planned' => 'hold'];
        }
        if (count($ids) === 1) {
            return ['status' => 'exact', 'student_id' => $ids[0], 'planned' => 'link'];
        }
        $candidate = $sameBirthDate === [] ? null : self::lookAlike($values, $sameBirthDate);
        if ($candidate !== null) {
            return ['status' => 'needs_review', 'student_id' => (int) $candidate->id, 'planned' => 'hold'];
        }

        return ['status' => 'none', 'student_id' => null, 'planned' => 'create'];
    }

    /** Arabic name folding for comparison (tashkeel, tatweel, alef forms, ta-marbuta, alef maksura, spacing). */
    public static function normalizeName(string $name): string
    {
        return SubjectNameNormalizer::normalize($name);
    }

    public static function fullName(array $v): string
    {
        if (($v['full_name_ar'] ?? '') !== '') {
            return (string) $v['full_name_ar'];
        }

        return trim(implode(' ', array_filter([$v['first_name'] ?? '', $v['father_name'] ?? '', $v['grandfather_name'] ?? '', $v['family_name'] ?? ''])));
    }

    /**
     * The four name parts of a staged row (first, father, grandfather, family), each compacted ("عبد الله" == "عبدالله").
     *
     * @return string[]
     */
    public static function partsOfRow(array $v): array
    {
        if (($v['first_name'] ?? '') !== '' || ($v['family_name'] ?? '') !== '') {
            return array_map([self::class, 'compact'], [$v['first_name'] ?? '', $v['father_name'] ?? '', $v['grandfather_name'] ?? '', $v['family_name'] ?? '']);
        }
        $words = preg_split('/\s+/u', self::normalizeName((string) ($v['full_name_ar'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($words) >= 4) {
            return [self::compact($words[0]), self::compact($words[1]), self::compact($words[2]), self::compact($words[count($words) - 1])];
        }

        return array_map([self::class, 'compact'], array_pad($words, 4, ''));
    }

    /** @return string[] */
    public static function partsOfStudent(object $s): array
    {
        return array_map([self::class, 'compact'], [(string) $s->first_name, (string) $s->father_name, (string) $s->grandfather_name, (string) $s->family_name]);
    }

    private static function compact(string $part): string
    {
        return str_replace(' ', '', self::normalizeName($part));
    }

    /** @param  array<int, object>  $candidates */
    private static function lookAlike(array $v, array $candidates): ?object
    {
        $mine = self::partsOfRow($v);
        $min = (int) config('import.name_parts_min', 3);
        if (count(array_filter($mine, fn ($p) => $p !== '')) < $min) {
            return null;
        }
        foreach ($candidates as $c) {
            $theirs = self::partsOfStudent($c);
            $same = 0;
            foreach ($mine as $i => $part) {
                if ($part !== '' && $part === ($theirs[$i] ?? null)) {
                    $same++;
                }
            }
            similar_text(implode(' ', $mine), implode(' ', $theirs), $pct);
            if ($same >= $min && $pct / 100 >= (float) config('import.name_similarity_min', 0.90)) {
                return $c;
            }
        }

        return null;
    }
}
