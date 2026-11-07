<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Models\Traits\BelongsToBranch;

class AdministrativeRequest extends Model
{
    use HasFactory, BelongsToBranch;

    public const TYPE_AGE_EXCEPTION = 'AGE_EXCEPTION';
    public const TYPE_GRADE_LEVEL = 'GRADE_LEVEL_ENROLLMENT';
    public const TYPE_LATE_REGISTRATION = 'LATE_REGISTRATION';
    public const TYPE_NON_LIBYAN = 'NON_LIBYAN_REGISTRATION';
    public const TYPE_LEGACY_REGISTRATION_REVIEW = 'LEGACY_REGISTRATION_REVIEW';
    public const TYPE_CORE_DATA_CHANGE = 'CORE_DATA_CHANGE';
    public const TYPE_ENROLLMENT_TYPE_CHANGE = 'ENROLLMENT_TYPE_CHANGE';
    public const TYPE_ENROLLMENT_STATUS_CHANGE = 'ENROLLMENT_STATUS_CHANGE';
    public const TYPE_TRANSFER = 'TRANSFER';
    public const TYPE_EXCEPTIONAL_YEAR = 'EXCEPTIONAL_YEAR';
    public const TYPE_DECISION_CORRECTION = 'DECISION_CORRECTION';
    public const TYPE_GRADE_UNLOCK = 'GRADE_UNLOCK'; // feature 004; decided with marks.unlock_decide (config/admin_requests.php)
    // feature 005; RESULTS_APPROVAL is decided with results.approve_release (payload.kind RELEASE|RECOMPUTE|ROLLOVER|YEAR_CLOSE|YEAR_REOPEN), the others with enrollment_changes.decide
    public const TYPE_RESULTS_APPROVAL = 'RESULTS_APPROVAL';
    public const TYPE_ENROLLMENT_SUSPENSION = 'ENROLLMENT_SUSPENSION';
    public const TYPE_ENROLLMENT_RESUME = 'ENROLLMENT_RESUME';
    public const TYPE_FILE_WITHDRAWAL = 'FILE_WITHDRAWAL';
    public const TYPE_NEXT_YEAR_TYPE_CHANGE = 'NEXT_YEAR_TYPE_CHANGE';

    public const STATUS_PENDING = 'PENDING_HQ';
    public const STATUS_APPROVED = 'APPROVED';
    public const STATUS_REJECTED = 'REJECTED';

    protected $fillable = [
        'request_no',
        'request_type',
        'status',
        'branch_id',
        'requested_by',
        'subject_name',
        'national_id',
        'passport_number',
        'administrative_number',
        'study_year_id',
        'justification',
        'decided_by',
        'decided_at',
        'decision_notes',
        'consumed_at',
        'student_id',
        'reasons',
        'payload',
        'source_type',
        'source_id',
        'workflow_managed',
        'notified_at',
    ];

    protected $casts = [
        'decided_at' => 'datetime',
        'consumed_at' => 'datetime',
        'notified_at' => 'datetime',
        'reasons' => 'array',
        'payload' => 'array',
        'workflow_managed' => 'boolean',
    ];

    /** All reason types of the request (FR-038); a single-type request has reasons = [its type]. */
    public function reasonTypes(): array
    {
        $reasons = array_values(array_filter((array) $this->reasons));

        return $reasons !== [] ? $reasons : [$this->request_type];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(AdministrativeRequestFile::class, 'request_id');
    }

    public function decision(): HasOne
    {
        return $this->hasOne(AdministrativeDecision::class, 'request_id');
    }
}
