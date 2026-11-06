<?php

namespace App\Support;

use Illuminate\Database\QueryException;

/**
 * Tells WHICH unique index of `students` was violated (SQLite and MySQL messages):
 * an academic_number collision is a retryable race; an identity collision is a genuine duplicate registration.
 */
final class UniqueViolation
{
    public const ACADEMIC_NUMBER = 'academic_number';
    public const IDENTITY = 'identity';
    public const OTHER = 'other';

    private const IDENTITY_COLUMNS = ['national_id', 'administrative_number', 'passport_number'];

    public static function kind(QueryException $e): string
    {
        return self::classify($e->getMessage());
    }

    public static function classify(string $message): string
    {
        if (! str_contains($message, 'UNIQUE constraint failed') && ! str_contains($message, 'Duplicate entry')) {
            return self::OTHER;
        }

        if (str_contains($message, 'students.academic_number') || str_contains($message, 'students_academic_number_unique')) {
            return self::ACADEMIC_NUMBER;
        }

        foreach (self::IDENTITY_COLUMNS as $col) {
            if (str_contains($message, "students.{$col}") || str_contains($message, "students_{$col}_unique")) {
                return self::IDENTITY;
            }
        }

        return self::OTHER;
    }
}
