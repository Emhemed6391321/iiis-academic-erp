<?php

namespace App\Models\Teachers;

use App\Models\Branch;
use App\Models\Concerns\NeverDeleted;
use App\Models\Scopes\TeacherVisibilityScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Teacher extends Model
{
    use NeverDeleted;

    public const ACTIVE = 'ACTIVE';
    public const ENDED = 'ENDED';

    protected $guarded = ['id'];

    protected $hidden = ['photo_path'];

    protected $casts = [
        'birth_date' => 'date:Y-m-d', 'appointment_date' => 'date:Y-m-d', 'service_start_date' => 'date:Y-m-d', 'ended_on' => 'date:Y-m-d',
        'is_verified' => 'boolean', 'verified_at' => 'datetime', 'external_service_years' => 'integer', 'weekly_quota' => 'integer',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new TeacherVisibilityScope());
    }

    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function verifier(): BelongsTo { return $this->belongsTo(User::class, 'verified_by'); }
    /** Every posting, open and ended; the teacher itself was already checked by the visibility scope. */
    public function postings(): HasMany { return $this->hasMany(TeacherPosting::class)->orderByDesc('active_slot')->orderByDesc('is_primary')->orderByDesc('id'); }
    public function openPostings(): HasMany { return $this->hasMany(TeacherPosting::class)->where('active_slot', 1)->orderByDesc('is_primary'); }
    public function qualifications(): HasMany { return $this->hasMany(TeacherQualification::class)->whereNull('cancelled_at')->orderByDesc('year'); }
    public function documents(): HasMany { return $this->hasMany(TeacherDocument::class)->orderByDesc('id'); }
    public function notes(): HasMany { return $this->hasMany(TeacherNote::class)->orderByDesc('id'); }
    public function assignments(): HasMany { return $this->hasMany(TeachingAssignment::class); }
    public function movements(): HasMany { return $this->hasMany(TeacherMovement::class)->orderByDesc('id'); }

    public function isActive(): bool { return $this->status === self::ACTIVE; }

    /** Active teachers with an open posting (primary or additional) in the branch; null = every branch. */
    public function scopeWorkingIn(Builder $q, ?int $branchId): Builder
    {
        return $q->where('teachers.status', self::ACTIVE)
            ->whereHas('openPostings', fn (Builder $p) => $branchId === null ? $p : $p->where('branch_id', $branchId));
    }

    /** Every word must appear in the name, or the text is the start of the file number / identity number / phone. */
    public function scopeSearch(Builder $q, ?string $text): Builder
    {
        foreach (array_slice(preg_split('/\s+/u', trim((string) $text), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 5) as $word) {
            $term = '%' . addcslashes($word, '\\%_') . '%';
            $q->where(fn (Builder $w) => $w->whereLike('teachers.full_name', $term)->orWhereLike('teachers.file_number', $term)
                ->orWhereLike('teachers.identity_number', $term)->orWhereLike('teachers.phone', $term));
        }

        return $q;
    }
}
