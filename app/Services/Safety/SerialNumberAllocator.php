<?php

namespace App\Services\Safety;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Collision-safe serial / sequence allocation (INTEGRATION.md section 2.2).
 * No lockForUpdate (a no-op on SQLite): correctness comes from UNIQUE indexes plus retry.
 */
class SerialNumberAllocator
{
    /**
     * Next 'PREFIX-NNNNNN' (zero padded) for $table.$column; $insert receives the candidate and must INSERT it.
     */
    public function issue(string $table, string $column, string $prefix, int $padding, Closure $insert, int $attempts = 5): mixed
    {
        return $this->withRetry(function () use ($table, $column, $prefix, $padding, $insert) {
            $last = DB::table($table)->where($column, 'like', $prefix . '%')->max($column);
            $next = 1;
            if ($last !== null && preg_match('/(\d+)$/', (string) $last, $m)) {
                $next = ((int) $m[1]) + 1;
            }
            $candidate = $prefix . str_pad((string) $next, $padding, '0', STR_PAD_LEFT);

            return DB::transaction(fn () => $insert($candidate));
        }, $attempts);
    }

    /**
     * Next integer (max + 1) inside the scope returned by $scopedQuery.
     */
    public function issueInt(Closure $scopedQuery, string $column, Closure $insert, int $attempts = 5): mixed
    {
        return $this->withRetry(function () use ($scopedQuery, $column, $insert) {
            $next = ((int) $scopedQuery()->max($column)) + 1;

            return DB::transaction(fn () => $insert($next));
        }, $attempts);
    }

    /**
     * Run $attempt up to $attempts times, retrying ONLY on a unique-constraint violation.
     */
    public function withRetry(Closure $attempt, int $attempts = 5): mixed
    {
        $last = null;
        for ($i = 1; $i <= max(1, $attempts); $i++) {
            try {
                return $attempt($i);
            } catch (UniqueConstraintViolationException $e) {
                $last = $e;
            }
        }

        throw new RuntimeException('تعذّر إصدار رقم تسلسلي فريد بعد عدة محاولات بسبب تزاحم الطلبات. أعد المحاولة.', 0, $last);
    }
}
