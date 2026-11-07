<?php

namespace App\Models\Marks;

use Illuminate\Database\Eloquent\Model;

/**
 * Per-year seat number pattern (scope BRANCH or CENTRAL). Tokens: {branch_code} {level} {year} {seq:N} {section}.
 * Editable until the first number of that (year, scope) is issued, then locked_at is set.
 */
class SeatNumberPattern extends Model
{
    public const SORT_NAME_ALPHA = 'NAME_ALPHA';

    protected $table = 'seat_number_patterns';

    protected $guarded = ['id'];

    protected $casts = ['locked_at' => 'datetime'];

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }
}
