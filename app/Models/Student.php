<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Concerns\HasImportProvenance;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\Traits\BelongsToBranch;
use Carbon\Carbon;

class Student extends Model
{
    use HasFactory, BelongsToBranch;
    use HasImportProvenance;

    /** Disability types that make the student blind (drives the `blind` requirement flag and, in US8, the computer exemption). */
    public const BLIND_DISABILITY_LABELS = ['بصرية / كف بصر', 'بصرية', 'العمى / كف البصر'];

    /**
     * توافق الحالات الداخلية المخزّنة مع حالات القيد المعتمدة. القيم المخزنة لا تتغير.
     * - حالات سير الطلب (مسودة، بانتظار الاعتماد، مرفوض للتعديل) ليست حالة قيد.
     * - «منقطع» تتبع القيد السنوي (EnrollmentStatusService::change)، و«معيد» و«سنة استثنائية» لا تُشتق من الحالات الحالية.
     */
    public const ENROLLMENT_STATUS_LABELS = [
        'NEW_DRAFT' => 'طلب قيد الإعداد (غير مقيد)',
        'PENDING_HQ' => 'طلب بانتظار اعتماد الإدارة العامة (غير مقيد)',
        'REJECTED_REVISION' => 'مرفوض (غير مقيد)',
        'ENROLLED_ACTIVE' => 'مستجد',
        'SUSPENDED' => 'موقوف',
        'DISCONTINUED' => 'منقطع',
        'GRADUATED' => 'خريج',
        'IMPORTED' => 'مستورد',
        'TRANSFERRED' => 'منقول',
        'EXPELLED' => 'مفصول',
    ];

    /** الجنسية التي تُفرض تلقائياً عند تصنيف الجنسية «ليبي». */
    public const LIBYAN_NATIONALITY = 'ليبي';

    /** تصنيفات الجنسية التي تعني أن الطالب ليبي. */
    public const LIBYAN_CATEGORIES = ['LIBYAN', 'LIBYAN_NO_NATIONAL_ID'];

    /** Every word of the term must appear in one of the four name parts, so a full name of several words finds the student. */
    public function scopeWhereNameMatches($query, string $term)
    {
        $words = preg_split('/\s+/u', trim($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return $query->where(function ($q) use ($words) {
            foreach ($words as $word) {
                $like = '%' . $word . '%';
                $q->where(fn ($w) => $w->where('first_name', 'like', $like)->orWhere('father_name', 'like', $like)
                    ->orWhere('grandfather_name', 'like', $like)->orWhere('family_name', 'like', $like));
            }
        });
    }

    /** Students holding an official enrollment (excludes drafts, pending and rejected files). */
    public function scopeEnrolled($query)
    {
        return $query->where($this->getTable() . '.academic_status', 'ENROLLED_ACTIVE');
    }

    /** Files that are not an official enrolment yet: drafts, pending and rejected ones. */
    public const PRE_ENROLLMENT_STATUSES = ['NEW_DRAFT', 'PENDING_HQ', 'REJECTED_REVISION'];

    /** Students that count in registry statistics and dashboards (everything except the pre-enrolment files, FR-022). */
    public function scopeRegistered($query)
    {
        return $query->whereNotIn($this->getTable() . '.academic_status', self::PRE_ENROLLMENT_STATUSES);
    }

    public function getEnrollmentStatusLabelAttribute(): string
    {
        return self::ENROLLMENT_STATUS_LABELS[$this->academic_status] ?? (string) $this->academic_status;
    }

    protected $fillable = [
        'academic_number',
        'national_id',
        'branch_id',
        'department_id',
        'current_study_year_id',
        'first_name',
        'father_name',
        'grandfather_name',
        'family_name',
        'mother_name',
        'gender',
        'birth_date',
        'birth_place',
        'nationality',
        'nationality_category',
        'administrative_number',
        'phone',
        'guardian_phone',
        'study_type',
        'academic_status',
        'enrolled_academic_year_id',
        'approved_by',
        'approved_at',
        'notes',
        'is_archived',
        'archived_at',
        'archived_by',
        'archive_reason',
        // حقول إضافية لملف الطالب الكامل
        'profile_photo_path',
        'is_special_needs',
        'special_needs_desc',
        'medical_report_path',
        'data_verified_by',
        'data_verified_at',
        // 30+ Quality Check & Profile fields
        'religion',
        'passport_number',
        'username',
        'email',
        'address',
        'guardian_name',
        'guardian_relationship',
        'emergency_contact',
        'bus_route',
        'registration_type',
        'previous_school',
        'previous_level',
        'health_status',
        'blood_type',
        'chronic_diseases',
        'allergies',
        'ministry_student_id',
        'digital_signature_path',
        'has_disability',
        'disability_type',
        'disability_details',
        'chronic_diseases_list',
        'national_id_doc',
        'birth_certificate_doc',
        'education_form_doc',
        'equivalency_doc',
        'studied_abroad',
        // computer_exempt / computer_exempt_at are derived by ComputerExemptionService and set with forceFill only (never mass-assignable).
    ];

    protected $casts = [
        'birth_date'       => 'date',
        'approved_at'      => 'datetime',
        'data_verified_at' => 'datetime',
        'archived_at'      => 'datetime',
        'is_archived'      => 'boolean',
        'is_special_needs' => 'boolean',
        'has_disability'   => 'boolean',
        'studied_abroad'   => 'boolean',
        'computer_exempt'  => 'boolean',
        'computer_exempt_at' => 'datetime',
        'chronic_diseases_list' => 'array',
    ];

    protected $appends = ['full_name', 'name', 'age', 'status_label', 'study_type_label', 'profile_photo_url', 'signature_url', 'medical_report_url', 'birth_date_formatted'];

    // ===================================================================
    // Accessors
    // ===================================================================

    public function getFullNameAttribute(): string
    {
        return trim("{$this->first_name} {$this->father_name} {$this->grandfather_name} {$this->family_name}");
    }

    public function getNameAttribute(): string
    {
        return $this->full_name;
    }

    public function getAgeAttribute(): ?int
    {
        return $this->birth_date ? Carbon::parse($this->birth_date)->age : null;
    }

    /**
     * تاريخ الميلاد بصيغة DD/MM/YYYY مع السن (للعرض في الواجهة)
     */
    public function getBirthDateFormattedAttribute(): ?string
    {
        if (!$this->birth_date) return null;
        $d = Carbon::parse($this->birth_date);
        return $d->format('d/m/Y');
    }

    /**
     * رابط صورة الطالب — مُعالَج لتجنب تكرار storage/ في المسار
     */
    public function getProfilePhotoUrlAttribute(): ?string
    {
        return app(\App\Services\SecureFileVaultService::class)->urlFor($this->profile_photo_path);
    }

    /** رابط التوقيع الرقمي — رابط موقّع للخزنة، أو /storage/ للمسارات القديمة حتى يتم ترحيلها. */
    public function getSignatureUrlAttribute(): ?string
    {
        return app(\App\Services\SecureFileVaultService::class)->urlFor($this->digital_signature_path);
    }

    /** رابط التقرير الطبي — نفس قاعدة الصورة والتوقيع. */
    public function getMedicalReportUrlAttribute(): ?string
    {
        return app(\App\Services\SecureFileVaultService::class)->urlFor($this->medical_report_path);
    }

    public function getStatusLabelAttribute(): string
    {
        $status = $this->academic_status ?? $this->enrollment_status ?? 'ENROLLED_ACTIVE';
        return match($status) {
            'NEW_DRAFT'         => 'مسودة جديدة',
            'PENDING_HQ'        => 'قيد اعتماد الإدارة',
            'REJECTED_REVISION' => 'مرفوض',
            'ENROLLED_ACTIVE', 'ACTIVE', 'REGULAR' => 'مقيد نشط',
            'SUSPENDED'         => 'إيقاف قيد',
            'DISCONTINUED'      => 'منقطع',
            'TRANSFERRED'       => 'منقول',
            'GRADUATED'         => 'خريج',
            'IMPORTED'          => 'مستورد',
            'EXPELLED'          => 'مطرود',
            'ARCHIVED'          => 'مؤرشف',
            default             => (string)$status,
        };
    }

    public function getStudyTypeLabelAttribute(): string
    {
        $type = $this->study_type ?? 'REGULAR';
        return match($type) {
            'REGULAR'  => 'نظامي',
            'INTISAB'  => 'انتساب',
            default    => (string)$type,
        };
    }

    public function getIsDataVerifiedAttribute(): bool
    {
        return !empty($this->data_verified_at);
    }

    public function getIsDataApprovedAttribute(): bool
    {
        return !empty($this->approved_at);
    }

    // ===================================================================
    // Relations — Core
    // ===================================================================

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function currentStudyYear(): BelongsTo
    {
        return $this->belongsTo(StudyYear::class, 'current_study_year_id');
    }

    public function studyYear(): BelongsTo
    {
        return $this->belongsTo(StudyYear::class, 'current_study_year_id');
    }

    public function enrolledAcademicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class, 'enrolled_academic_year_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function dataVerifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'data_verified_by');
    }

    // ===================================================================
    // Relations — Documents & Lifecycle
    // ===================================================================

    /** Permanent old study numbers (feature 007): text, several per student, never edited or deleted. */
    public function legacyNumbers(): HasMany
    {
        return $this->hasMany(\App\Models\Import\LegacyStudyNumber::class)->whereNull('import_voided_at')->orderBy('id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(StudentDocument::class);
    }

    /** Date, reason and author of the present interruption («منقطع»); null when the student is not interrupted. */
    public function interruption(): ?array
    {
        if ($this->academic_status !== 'DISCONTINUED') {
            return null;
        }
        $row = $this->statusHistory()->where('event_type', 'DISCONTINUED')->with('changedBy:id,name')->latest('id')->first();

        return $row ? ['date' => $row->event_date?->format('Y-m-d'), 'reason' => $row->reason, 'by' => $row->changedBy?->name] : null;
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(StudentTransfer::class);
    }

    public function grades(): HasMany
    {
        return $this->hasMany(StudentGrade::class);
    }

    // ===================================================================
    // Relations — Student File Module (الجداول الجديدة)
    // ===================================================================

    public function notes(): HasMany
    {
        return $this->hasMany(StudentNote::class)->latest();
    }

    public function behaviors(): HasMany
    {
        return $this->hasMany(StudentBehavior::class)->latest('violation_date');
    }

    public function excuses(): HasMany
    {
        return $this->hasMany(ExcuseRequest::class)->latest();
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(StudentStatusHistory::class, 'student_id')->latest('event_date');
    }

    public function enrollmentStatusRequests(): HasMany
    {
        return $this->hasMany(EnrollmentStatusRequest::class)->latest();
    }

    public function attendance(): HasMany
    {
        return $this->hasMany(StudentAttendance::class)->latest('record_date');
    }

    public function archiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }
}
