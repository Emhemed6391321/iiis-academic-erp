<?php

namespace App\Models\Teachers;

use App\Models\Branch;
use App\Models\Concerns\NeverDeleted;
use App\Models\Scopes\TeacherVisibilityScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A supervision report: TECHNICAL about one teacher, FIELD about the institute. Cancelled with a reason, never edited or deleted. */
class TeacherVisit extends Model
{
    use NeverDeleted;

    public const TECHNICAL = 'TECHNICAL';

    protected $guarded = ['id'];

    protected $casts = ['visit_date' => 'date:Y-m-d', 'cancelled_at' => 'datetime'];

    /** Seen by the branch where it took place and by the general administration. */
    public function scopeSeenBy(Builder $q, User $user): void
    {
        $q->when(! $user->hasGlobalAccessScope(), fn ($w) => $w->where('branch_id', $user->branch_id ?? -1));
    }

    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    /** Without the visibility scope: the branch keeps the name on its own report after the teacher moves. */
    public function teacher(): BelongsTo { return $this->belongsTo(Teacher::class)->withoutGlobalScope(TeacherVisibilityScope::class); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function canceller(): BelongsTo { return $this->belongsTo(User::class, 'cancelled_by'); }

    public function kindLabel(): string { return config('teachers.visit_kinds')[$this->kind]; }
    public function ratingLabel(): string { return config('teachers.visit_ratings')[$this->rating] ?? '-'; }
}
