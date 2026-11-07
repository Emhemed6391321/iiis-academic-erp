<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Scopes\DecisionBranchScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Numbered administrative decision. Append-only (model/builder/database trigger, FR-026):
 * a correction is a LATER decision whose supersedes_decision_id points at the original.
 */
class AdministrativeDecision extends Model
{
    use HasFactory, AppendOnly;

    protected $fillable = [
        'decision_number',
        'request_id',
        'outcome',
        'issued_by',
        'issued_at',
        'notes',
        'decision_type',
        'student_id',
        'branch_id',
        'counterparty_branch_id',
        'supersedes_decision_id',
        'reasons',
    ];

    protected $casts = [
        'issued_at' => 'datetime',
        'reasons' => 'array',
    ];

    /**
     * READ-only branch isolation. Deliberately NOT the BelongsToBranch trait: its creating hook would stamp a branch on
     * decisions issued by HQ users (who have none). Legacy decisions with a NULL branch stay visible to central users only.
     * R-5: the receiving branch of a transfer (counterparty_branch_id) sees the decision too.
     */
    protected static function booted(): void
    {
        static::addGlobalScope(new DecisionBranchScope);
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(AdministrativeRequest::class, 'request_id');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** R-5: the receiving branch of a transfer decision (null for every other decision type). */
    public function counterpartyBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'counterparty_branch_id');
    }

    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_decision_id');
    }
}
