<?php

namespace App\Models\Builders;

use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * Eloquent builder for append-only models: every mutating call throws.
 * (Layer 2 of 3: model hooks -> this builder -> database triggers in AppendOnlyGuard.)
 */
class AppendOnlyBuilder extends Builder
{
    protected function refuse(): never
    {
        throw new RuntimeException('SECURITY VIOLATION: هذا السجل للإضافة فقط ولا يمكن تعديله أو حذفه (append-only).');
    }

    public function update(array $values)
    {
        $this->refuse();
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        $this->refuse();
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        $this->refuse();
    }

    public function delete()
    {
        $this->refuse();
    }

    public function forceDelete()
    {
        $this->refuse();
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        $this->refuse();
    }
}
