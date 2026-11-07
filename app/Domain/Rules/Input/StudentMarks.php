<?php

namespace App\Domain\Rules\Input;

/** All subject marks of one student for one level, one enrollment type and one round. Order of input does not matter. */
final readonly class StudentMarks
{
    /** @param array<int, SubjectMarks> $subjects  subject id => marks */
    public function __construct(public array $subjects) {}

    /** @param array<int|string, array<string, mixed>> $subjects  subject id => raw marks */
    public static function fromArray(array $subjects): self
    {
        $out = [];
        foreach ($subjects as $subjectId => $data) {
            $out[(int) $subjectId] = SubjectMarks::fromArray((int) $subjectId, $data);
        }
        ksort($out);

        return new self($out);
    }
}
