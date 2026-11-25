<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Search a student by name or academic number: every word typed must appear in one of the four name parts or in the number,
 * so "أحمد حسن" finds a student whose first name is أحمد and whose father is حسن. Narrows a query, never widens it: the caller's
 * branch and section scopes stay in force. At most five words; LIKE wildcards in the input are escaped.
 */
final class StudentSearch
{
    /** @return list<string> */
    public static function words(?string $text): array
    {
        return array_values(array_slice(array_filter(preg_split('/\s+/u', trim((string) $text)) ?: [], fn ($w) => $w !== ''), 0, 5));
    }

    /** Adds the conditions to a query on the students table (or a relation to it). */
    public static function apply(Builder|QueryBuilder $students, ?string $text): Builder|QueryBuilder
    {
        foreach (self::words($text) as $word) {
            $term = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $word) . '%';
            $students->where(function ($w) use ($term) {
                $w->where('academic_number', 'like', $term)->orWhere('first_name', 'like', $term)
                    ->orWhere('father_name', 'like', $term)->orWhere('grandfather_name', 'like', $term)
                    ->orWhere('family_name', 'like', $term);
            });
        }

        return $students;
    }
}
