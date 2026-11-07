<?php

namespace App\Services\Academic;

/**
 * Pure conversion rules of feature 003 (research R6): legacy flags -> unified lifecycle, the mirror columns
 * that the single writer keeps in step, and the label helpers. No database access here.
 */
final class YearLifecycleMapper
{
    public const DRAFT = 'DRAFT';
    public const ACTIVE = 'ACTIVE';
    public const CLOSED = 'CLOSED';

    public const LIFECYCLES = [self::DRAFT, self::ACTIVE, self::CLOSED];

    /** Hijri year = Gregorian start year minus this offset (proposal only; flagged label_hijri_is_proposed). */
    private const HIJRI_OFFSET = 578;

    /**
     * @return array{lifecycle: string, issues: list<string>}
     */
    public static function fromLegacy(bool $isCurrent, bool $isLocked, ?string $status): array
    {
        if ($isLocked || in_array($status, ['LOCKED', 'ARCHIVED'], true)) {
            return ['lifecycle' => self::CLOSED, 'issues' => []];
        }
        if ($isCurrent) {
            return ['lifecycle' => self::ACTIVE, 'issues' => []];
        }
        if ($status === 'ACTIVE') {
            return ['lifecycle' => self::DRAFT, 'issues' => ['AMBIGUOUS_YEAR_STATE']];
        }

        return ['lifecycle' => self::DRAFT, 'issues' => []];
    }

    /** @return array{is_current: int, is_locked: int, status: string} */
    public static function mirror(string $lifecycle): array
    {
        return match ($lifecycle) {
            self::ACTIVE => ['is_current' => 1, 'is_locked' => 0, 'status' => 'ACTIVE'],
            self::CLOSED => ['is_current' => 0, 'is_locked' => 1, 'status' => 'LOCKED'],
            self::DRAFT => ['is_current' => 0, 'is_locked' => 0, 'status' => 'DRAFT'],
            default => throw new \InvalidArgumentException("Unknown lifecycle {$lifecycle}"),
        };
    }

    /** "YYYY-YYYY" with consecutive years, or null. */
    public static function labelFromCodeOrName(?string $code, ?string $name): ?string
    {
        foreach ([$code, $name] as $candidate) {
            if ($candidate !== null && self::isConsecutiveLabel($candidate)) {
                return trim($candidate);
            }
        }

        return null;
    }

    public static function isConsecutiveLabel(string $label): bool
    {
        if (! preg_match('/^\s*(\d{4})\s*[-\/]\s*(\d{4})\s*$/u', $label, $m)) {
            return false;
        }

        return (int) $m[2] === (int) $m[1] + 1;
    }

    /** Proposed Hijri label for a Gregorian label "YYYY-YYYY", e.g. 2018-2019 -> 1440-1441. */
    public static function hijriProposal(string $gregorian): ?string
    {
        if (! preg_match('/^(\d{4})-(\d{4})$/', $gregorian, $m)) {
            return null;
        }
        $start = (int) $m[1] - self::HIJRI_OFFSET;

        return $start . '-' . ($start + 1);
    }
}
