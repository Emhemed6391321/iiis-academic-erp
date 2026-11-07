<?php

namespace App\Services\Academic;

/**
 * Pure matcher (research R8, FR-018/019): a legacy course is linked only when exactly one subject fits.
 *  1. code prefix + level -> official code (level * 1000 + 100 + suffix), e.g. QRN101 at level 1 -> 1101;
 *  2. otherwise the normalised course name against the names of the subjects of the same level;
 *  3. zero or several candidates -> UNMATCHED / AMBIGUOUS, never linked.
 */
final class CourseSubjectMatcher
{
    /** @param array<string, int> $prefixSuffixes  e.g. ['QRN' => 1] (suffix within the level block 1101..1112) */
    public function __construct(private readonly array $prefixSuffixes) {}

    /**
     * @param  list<array{id: int, official_code: ?int, level: int, names: list<string>}>  $subjects
     * @return array{status: string, subject_id?: int, method?: string}
     */
    public function match(string $courseCode, int $levelOrder, string $courseName, array $subjects): array
    {
        $prefix = strtoupper((string) preg_replace('/[^A-Za-z].*$/', '', trim($courseCode)));
        if (isset($this->prefixSuffixes[$prefix])) {
            $officialCode = $levelOrder * 1000 + 100 + $this->prefixSuffixes[$prefix];
            foreach ($subjects as $s) {
                if ($s['official_code'] === $officialCode && $s['level'] === $levelOrder) {
                    return ['status' => 'MATCHED', 'subject_id' => $s['id'], 'method' => 'PREFIX'];
                }
            }
        }

        $wanted = SubjectNameNormalizer::normalize($courseName);
        $candidates = [];
        foreach ($subjects as $s) {
            if ($s['level'] !== $levelOrder) {
                continue;
            }
            foreach ($s['names'] as $name) {
                if (SubjectNameNormalizer::normalize($name) === $wanted) {
                    $candidates[$s['id']] = true;

                    break;
                }
            }
        }

        if (count($candidates) === 1) {
            return ['status' => 'MATCHED', 'subject_id' => (int) array_key_first($candidates), 'method' => 'NAME'];
        }

        return ['status' => count($candidates) > 1 ? 'AMBIGUOUS' : 'UNMATCHED'];
    }
}
