<?php

namespace App\Models\Books;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Books sent from the central store to a branch. They belong to neither store until the branch confirms what arrived. */
class BookIssue extends Model
{
    public const PENDING = 'PENDING';

    public const RECEIVED = 'RECEIVED';

    public const CANCELLED = 'CANCELLED';

    public const STATUSES = [self::PENDING => 'في الطريق', self::RECEIVED => 'استلمه الفرع', self::CANCELLED => 'ملغى'];

    protected $table = 'textbook_issues';

    protected $guarded = ['id'];

    protected $casts = ['branch_id' => 'integer', 'received_at' => 'datetime', 'cancelled_at' => 'datetime'];

    public function getNumberAttribute(): string
    {
        return sprintf('BK-%05d', $this->id);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(BookIssueItem::class, 'textbook_issue_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
