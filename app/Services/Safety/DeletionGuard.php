<?php

namespace App\Services\Safety;

use App\Exceptions\DeletionBlockedException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Data-driven guard in front of every cascading hard delete (feature 001, US2).
 * The registry lives in config/deletion_guard.php; counts are unscoped DB::table queries so a branch
 * scope can never produce a false "empty".
 *
 * Usage: check() to inspect, assertDeletable() right before (and inside the transaction of) the delete.
 */
class DeletionGuard
{
    public function check(string $entity, int|string $id): GuardResult
    {
        $def = config("deletion_guard.entities.{$entity}");
        if (! is_array($def)) {
            throw new InvalidArgumentException("كيان غير مسجل في حارس الحذف: {$entity}");
        }

        $blockers = [];
        foreach ($def['blockers'] ?? [] as $b) {
            $count = $this->countBlocker($b, $id);
            if ($count > 0) {
                $blockers[] = ['key' => $b['table'], 'table' => $b['table'], 'label' => $b['label'], 'count' => $count];
            }
        }

        $columns = $def['blocker_columns'] ?? [];
        if ($columns !== [] && Schema::hasTable($def['table'])) {
            $row = DB::table($def['table'])->where('id', $id)->first();
            foreach ($columns as $c) {
                if (! $row || ! property_exists($row, $c['column'])) {
                    continue;
                }
                $v = $row->{$c['column']};
                if ($v === null || $v === '' || $v === 0 || $v === '0') {
                    continue;
                }
                $blockers[] = ['key' => $c['column'], 'table' => $def['table'], 'label' => $c['label'], 'count' => is_numeric($v) ? (int) $v : 1];
            }
        }

        $alternative = $def['alternative'] ?? null;
        if ($alternative && isset($alternative['endpoint'])) {
            $alternative['endpoint'] = str_replace('{id}', (string) $id, $alternative['endpoint']);
        }

        return new GuardResult($entity, $id, $blockers === [], $blockers, $alternative);
    }

    /** @throws DeletionBlockedException */
    public function assertDeletable(string $entity, int|string $id, ?string $name = null): void
    {
        $result = $this->check($entity, $id);
        if (! $result->allowed) {
            throw new DeletionBlockedException($result, $this->message($result, $name));
        }
    }

    /** Arabic 409 message: «لا يمكن حذف الطالب «…» لوجود سجلات مرتبطة: 12 درجات، ...». */
    public function message(GuardResult $result, ?string $name = null): string
    {
        $noun = (string) config("deletion_guard.entities.{$result->entity}.label", 'السجل');
        $subject = $name !== null && $name !== '' ? "{$noun} «{$name}»" : $noun;
        $parts = array_map(fn ($b) => "{$b['count']} {$b['label']}", $result->blockers);
        $msg = "لا يمكن حذف {$subject} لوجود سجلات مرتبطة: " . implode('، ', $parts) . '.';
        if (! empty($result->alternative['label'])) {
            $msg .= ' البديل المتاح: ' . $result->alternative['label'] . '.';
        }

        return $msg;
    }

    /** @param array<string, mixed> $b */
    private function countBlocker(array $b, int|string $id): int
    {
        if (! Schema::hasTable($b['table']) || ! Schema::hasColumn($b['table'], $b['fk'])) {
            return 0;
        }

        $q = DB::table($b['table']);
        if (isset($b['via'])) {
            $via = $b['via'];
            if (! Schema::hasTable($via['table']) || ! Schema::hasColumn($via['table'], $via['fk'])) {
                return 0;
            }
            $q->whereIn($b['fk'], DB::table($via['table'])->where($via['fk'], $id)->select('id'));
        } else {
            $q->where($b['fk'], $id);
        }
        foreach ($b['where'] ?? [] as $col => $val) {
            $q->where($col, $val);
        }

        return (int) $q->count();
    }
}
