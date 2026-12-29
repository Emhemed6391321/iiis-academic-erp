<?php

namespace App\Services\Teachers;

use App\Exceptions\Teachers\TeachersException;
use App\Models\Branch;
use App\Models\SystemAuditTrail;
use App\Models\Teachers\Teacher;
use App\Models\Teachers\TeacherDocument;
use App\Models\Teachers\TeacherMovement;
use App\Models\Teachers\TeacherNote;
use App\Models\Teachers\TeacherPosting;
use App\Models\Teachers\TeacherQualification;
use App\Models\Teachers\TeachingAssignment;
use App\Models\Teachers\TimetableEntry;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Safety\SerialNumberAllocator;
use App\Services\SecureFileVaultService;
use App\Support\InstituteClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Shuchkin\SimpleXLSXGen;

/** The teacher's file: the list, its reads and every write on it. The caller passes a teacher found through the scoped model. */
class TeacherFileService
{
    private const LIBYAN = ['', 'ليبي', 'ليبية', 'ليبيا'];

    /** A change of one of these sends a verified file back to the general administration (FR-05). */
    private const CORE = ['full_name', 'identity_number', 'birth_date', 'nationality'];

    private const EVENTS = [
        'TEACHER_CREATED' => 'إنشاء الملف', 'TEACHER_UPDATED' => 'تعديل الملف', 'TEACHER_VERIFIED' => 'توثيق الملف',
        'TEACHER_SERVICE_ENDED' => 'إنهاء الخدمة', 'TEACHER_REINSTATED' => 'إعادة إلى العمل', 'TEACHER_DOCUMENT_ADDED' => 'إضافة مستند',
        'TEACHER_NOTE_ADDED' => 'إضافة ملاحظة', 'TEACHER_NOTE_CANCELLED' => 'إلغاء ملاحظة',
    ];

    public function __construct(
        private readonly TeacherPostingService $postings,
        private readonly AuditLedger $audit,
        private readonly SecureFileVaultService $vault,
    ) {}

    // ------------------------------------------------------------------ input

    public static function latinDigits(string $value): string
    {
        $map = [];
        foreach (['٠١٢٣٤٥٦٧٨٩', '۰۱۲۳۴۵۶۷۸۹'] as $set) {
            foreach (mb_str_split($set) as $n => $digit) {
                $map[$digit] = (string) $n;
            }
        }

        return strtr($value, $map);
    }

    public static function normalizeIdentity(?string $value): string
    {
        return mb_strtoupper((string) preg_replace('/[\s\p{Cf}]+/u', '', self::latinDigits((string) $value)));
    }

    public static function identityError(?string $nationality, string $identity): ?string
    {
        if (in_array(trim((string) $nationality), self::LIBYAN, true)) {
            return preg_match('/^[12]\d{11}$/', $identity) ? null : 'الرقم الوطني 12 رقماً يبدأ بـ 1 أو 2.';
        }

        return preg_match('/^[A-Z0-9]{5,20}$/', $identity) ? null : 'رقم جواز السفر من 5 إلى 20 حرفاً إنجليزياً أو رقماً.';
    }

    /** Normalises what was typed before it is validated. */
    public static function clean(array $input): array
    {
        if (array_key_exists('identity_number', $input)) {
            $input['identity_number'] = self::normalizeIdentity(is_string($input['identity_number']) ? $input['identity_number'] : '');
        }
        foreach (['phone', 'phone_alt', 'emergency_phone'] as $key) {
            if (is_string($input[$key] ?? null)) {
                $input[$key] = preg_replace('/[\s\-().\p{Cf}]+/u', '', self::latinDigits($input[$key])) ?: null;
            }
        }
        if (is_string($input['full_name'] ?? null)) {
            $input['full_name'] = trim(preg_replace('/\s+/u', ' ', $input['full_name']));
        }
        if (blank($input['nationality'] ?? null)) {
            $input['nationality'] = 'ليبي';
        }

        return $input;
    }

    public static function rules(): array
    {
        $phone = 'regex:/^\+?\d{7,15}$/';
        $serviceDate = ['nullable', 'date_format:Y-m-d', 'after_or_equal:1950-01-01', 'before_or_equal:' . now()->addYear()->toDateString()];
        $in = fn (string $list) => Rule::in(array_keys(config("teachers.{$list}")));

        return [
            'full_name' => ['required', 'string', 'max:150'],
            'gender' => ['required', $in('genders')],
            'birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:' . now()->subYears(18)->toDateString(), 'after_or_equal:' . now()->subYears(80)->toDateString()],
            'nationality' => ['required', 'string', 'max:60'],
            'identity_number' => ['required', 'string', 'max:30'],
            'marital_status' => ['nullable', $in('marital_statuses')],
            'phone' => ['required', 'string', $phone],
            'phone_alt' => ['nullable', 'string', $phone],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string', 'max:255'],
            'emergency_name' => ['nullable', 'string', 'max:150'],
            'emergency_relation' => ['nullable', 'string', 'max:60'],
            'emergency_phone' => ['nullable', 'string', $phone],
            'specialization' => ['nullable', 'string', 'max:150'],
            'appointment_date' => $serviceDate,
            'service_start_date' => $serviceDate,
            'external_service_years' => ['nullable', 'integer', 'between:0,60'],
            'previous_experience' => ['nullable', 'string', 'max:2000'],
            'weekly_quota' => ['nullable', 'integer', 'between:1,40'],
            'job_title' => ['required', $in('job_titles')],
            'contract_type' => ['required', $in('contract_types')],
        ];
    }

    public static function messages(): array
    {
        return ['phone.regex' => 'رقم الهاتف غير صحيح.', 'phone_alt.regex' => 'رقم الهاتف الثاني غير صحيح.', 'emergency_phone.regex' => 'هاتف الطوارئ غير صحيح.'];
    }

    public static function attributes(): array
    {
        return [
            'branch_id' => 'الفرع', 'full_name' => 'الاسم الكامل', 'gender' => 'الجنس', 'birth_date' => 'تاريخ الميلاد', 'nationality' => 'الجنسية',
            'identity_number' => 'رقم الهوية', 'marital_status' => 'الحالة الاجتماعية', 'phone' => 'الهاتف', 'phone_alt' => 'الهاتف الثاني',
            'email' => 'البريد الإلكتروني', 'address' => 'العنوان', 'emergency_name' => 'اسم جهة الطوارئ', 'emergency_relation' => 'صلة القرابة',
            'emergency_phone' => 'هاتف الطوارئ', 'specialization' => 'التخصص', 'appointment_date' => 'تاريخ التعيين',
            'service_start_date' => 'تاريخ مباشرة العمل', 'external_service_years' => 'سنوات الخدمة خارج المعهد',
            'previous_experience' => 'الخبرات السابقة', 'weekly_quota' => 'النصاب الأسبوعي', 'job_title' => 'المسمى الوظيفي',
            'contract_type' => 'نوع التعاقد', 'reason' => 'السبب', 'status' => 'الحالة', 'end_reason' => 'سبب انتهاء الخدمة',
            'ended_on' => 'تاريخ انتهاء الخدمة', 'notes' => 'ملاحظات', 'start_date' => 'تاريخ المباشرة', 'kind' => 'النوع',
            'degree_level' => 'المؤهل', 'title' => 'العنوان أو المسمى', 'institution' => 'الجهة', 'major' => 'التخصص', 'year' => 'السنة',
            'hours' => 'عدد الساعات', 'doc_type' => 'نوع المستند', 'file' => 'الملف', 'body' => 'نص الملاحظة', 'is_verified' => 'موثق', 'updated_at' => 'وقت آخر تعديل',
        ];
    }

    // ------------------------------------------------------------------ reads

    public function list(User $user, array $filters): Builder
    {
        $branchId = TeacherAccess::branchFilter($user, $filters['branch_id'] ?? null);
        $status = $filters['status'] ?? Teacher::ACTIVE;
        $query = Teacher::query()->where('status', $status)->search($filters['q'] ?? null);
        if ($branchId !== null) {
            $status === Teacher::ACTIVE
                ? $query->whereHas('openPostings', fn (Builder $p) => $p->where('branch_id', $branchId))
                : $query->where('branch_id', $branchId);
        }
        foreach (['job_title', 'contract_type'] as $column) {
            if (filled($filters[$column] ?? null)) {
                // the open primary posting, or the last one of an ended teacher: the latest of the primary branch
                $query->where(TeacherPosting::query()->select($column)->whereColumn('teacher_id', 'teachers.id')
                    ->whereColumn('branch_id', 'teachers.branch_id')->latest('id')->limit(1)->toBase(), $filters[$column]);
            }
        }
        if (filled($filters['gender'] ?? null)) {
            $query->where('gender', $filters['gender']);
        }
        if (filled($filters['verified'] ?? null)) {
            $query->where('is_verified', (bool) $filters['verified']);
        }

        return $query->orderBy('full_name')->orderBy('id');
    }

    /** @param Collection<int, Teacher> $teachers */
    public function rows(User $user, Collection $teachers, ?int $branchId): array
    {
        $teachers->load(['branch:id,name', 'postings.branch:id,name']);
        $private = $user->hasPermission('teachers.view');

        return $teachers->map(function (Teacher $t) use ($user, $branchId, $private) {
            $posting = $this->mainPosting($t);
            $here = $user->hasGlobalAccessScope() ? $branchId : (int) $user->branch_id;
            $row = [
                'id' => $t->id, 'file_number' => $t->file_number, 'full_name' => $t->full_name,
                'gender' => $t->gender, 'gender_label' => config("teachers.genders.{$t->gender}"),
                'specialization' => $t->specialization, 'branch_id' => $t->branch_id, 'branch_name' => $t->branch?->name,
                'job_title' => $posting?->job_title, 'job_title_label' => config('teachers.job_titles.' . $posting?->job_title),
                'contract_type' => $posting?->contract_type, 'contract_type_label' => config('teachers.contract_types.' . $posting?->contract_type),
                'status' => $t->status, 'status_label' => config("teachers.statuses.{$t->status}"),
                'is_verified' => $t->is_verified,
                'is_primary_here' => $here === null || (int) $t->branch_id === $here,
                'additional_branches' => $t->postings->where('active_slot', 1)->where('branch_id', '!=', $t->branch_id)->map(fn ($p) => $p->branch?->name)->values()->all(),
                'can_edit' => TeacherAccess::canEdit($user, $t),
            ];

            return $private ? $row + ['identity_number' => $t->identity_number, 'phone' => $t->phone] : $row;
        })->values()->all();
    }

    /** Whether the number is free, across every institute; who holds it is told only to a user who may see that file. */
    public function identityCheck(string $nationality, string $identity, ?int $except): array
    {
        $normalized = self::normalizeIdentity($identity);
        $error = self::identityError($nationality, $normalized);
        // `except` counts only for a visible file, so it cannot be used to probe another branch's records
        $except = $except && Teacher::query()->whereKey($except)->exists() ? $except : null;
        $holder = $normalized === '' ? null : Teacher::withoutGlobalScopes()->where('identity_number', $normalized)
            ->when($except, fn ($q) => $q->whereKeyNot($except))->value('id');
        $mine = $holder ? Teacher::query()->find($holder) : null;

        return [
            'normalized' => $normalized,
            'valid' => $error === null,
            'message' => $holder ? $this->duplicateMessage((int) $holder) : ($error ?? ''),
            'exists' => $holder !== null,
            'in_my_branch' => $mine !== null,
            'teacher_id' => $mine?->id,
            'full_name' => $mine?->full_name,
        ];
    }

    /** Everything the file page and the printed file show. */
    public function file(User $user, Teacher $teacher): array
    {
        $teacher->load(['branch:id,name', 'postings.branch:id,name', 'verifier:id,name']);
        $posting = $this->mainPosting($teacher);
        $seesNotes = $user->hasPermission('teachers.notes');
        $qualifications = TeacherQualification::query()->where('teacher_id', $teacher->id)->orderByDesc('year')->orderByDesc('id')->get();
        $documents = $teacher->documents()->with('uploader:id,name')->get();
        $notes = $seesNotes ? $teacher->notes()->with('author:id,name')->get() : null;
        $cancellers = User::query()->whereIn('id', $qualifications->pluck('cancelled_by')->merge($notes?->pluck('cancelled_by') ?? [])->filter())->pluck('name', 'id');
        $year = TeacherAccess::year();
        $yearId = $year->id;
        $assignments = TeachingAssignment::query()->where('teacher_id', $teacher->id)->where('academic_year_id', $yearId)->where('active_slot', 1)
            ->with(['teachingClass:id,name,branch_id', 'teachingClass.branch:id,name', 'course:id,name'])->withCount('openEntries')->get();
        $movements = TeacherMovement::query()->where('teacher_id', $teacher->id)->with(['fromBranch:id,name', 'toBranch:id,name'])->orderByDesc('id')->get();

        $global = $user->hasGlobalAccessScope();
        $primaryHere = $global || (int) $teacher->branch_id === (int) $user->branch_id;
        $active = $teacher->isActive();

        $data = Arr::except($teacher->attributesToArray(), ['created_by', 'verified_by']) + [
            'gender_label' => config("teachers.genders.{$teacher->gender}"),
            'marital_status_label' => config('teachers.marital_statuses.' . $teacher->marital_status),
            'status_label' => config("teachers.statuses.{$teacher->status}"),
            'end_reason_label' => config('teachers.end_reasons.' . $teacher->end_reason),
            'branch_name' => $teacher->branch?->name,
            'job_title' => $posting?->job_title, 'job_title_label' => config('teachers.job_titles.' . $posting?->job_title),
            'contract_type' => $posting?->contract_type, 'contract_type_label' => config('teachers.contract_types.' . $posting?->contract_type),
            'age' => $teacher->birth_date ? (int) $teacher->birth_date->diffInYears(now()) : null,
            'service_years' => $this->serviceYears($teacher),
            'effective_quota' => $teacher->weekly_quota ?? TeachersSettings::defaultQuota(),
            'verified_by_name' => $teacher->verifier?->name,
        ];
        $data['verified_at'] = $teacher->verified_at?->toDateString();
        // the edit form sends it back, so that an older copy of the file cannot overwrite a newer one
        $data['updated_at'] = $teacher->updated_at?->format('Y-m-d H:i:s');

        return [
            'teacher' => $data,
            'postings' => $teacher->postings->map(fn (TeacherPosting $p) => [
                'id' => $p->id, 'branch_id' => $p->branch_id, 'branch_name' => $p->branch?->name, 'is_primary' => $p->is_primary,
                'job_title' => $p->job_title, 'job_title_label' => config("teachers.job_titles.{$p->job_title}"),
                'contract_type' => $p->contract_type, 'contract_type_label' => config("teachers.contract_types.{$p->contract_type}"),
                'start_date' => $p->start_date?->toDateString(), 'end_date' => $p->end_date?->toDateString(), 'active' => $p->active_slot === 1,
            ])->values()->all(),
            'qualifications' => $qualifications->map(fn (TeacherQualification $q) => [
                'id' => $q->id, 'kind' => $q->kind, 'degree_level' => $q->degree_level,
                'degree_level_label' => config('teachers.degree_levels.' . $q->degree_level), 'title' => $q->title, 'institution' => $q->institution,
                'major' => $q->major, 'year' => $q->year, 'hours' => $q->hours,
                'cancelled_at' => $q->cancelled_at?->toDateString(), 'cancelled_by' => $cancellers[$q->cancelled_by] ?? null,
            ])->all(),
            'documents' => $documents->map(fn (TeacherDocument $d) => [
                'id' => $d->id, 'doc_type' => $d->doc_type, 'doc_type_label' => config("teachers.document_types.{$d->doc_type}"),
                'title' => $d->title, 'original_name' => $d->original_name, 'mime' => $d->mime,
                'uploaded_at' => $d->created_at?->toDateString(), 'uploaded_by' => $d->uploader?->name,
            ])->all(),
            'notes' => $notes?->map(fn (TeacherNote $n) => [
                'id' => $n->id, 'kind' => $n->kind, 'kind_label' => config("teachers.note_kinds.{$n->kind}"), 'body' => $n->body,
                'author' => $n->author?->name, 'created_at' => $n->created_at?->toDateString(),
                'cancelled_at' => $n->cancelled_at?->toDateString(), 'cancelled_by' => $cancellers[$n->cancelled_by] ?? null,
                'cancel_reason' => $n->cancel_reason,
            ])->all(),
            'assignments' => $assignments->map(fn (TeachingAssignment $a) => [
                'id' => $a->id, 'branch_name' => $a->teachingClass?->branch?->name, 'class' => $a->teachingClass?->name,
                'course' => $a->course?->name, 'weekly_periods' => $a->weekly_periods, 'scheduled' => $a->open_entries_count,
            ])->all(),
            'timetable_count' => TimetableEntry::query()->where('teacher_id', $teacher->id)->where('academic_year_id', $yearId)->where('active_slot', 1)->count(),
            'movements' => $movements->map(fn (TeacherMovement $m) => [
                'id' => $m->id, 'number' => $m->movement_number, 'type' => $m->type, 'type_label' => config("teachers.movement_types.{$m->type}"),
                'status' => $m->status, 'status_label' => config("teachers.movement_statuses.{$m->status}"),
                'from_branch' => $m->fromBranch?->name, 'to_branch' => $m->toBranch?->name, 'reason' => $m->reason,
                'requested_at' => $m->created_at?->toDateString(), 'effective_on' => $m->effective_on?->toDateString(),
            ])->all(),
            'missing' => self::missing($teacher, $qualifications, $documents),
            'year_name' => $year->name,
            'can' => [
                'edit' => TeacherAccess::canEdit($user, $teacher),
                'verify' => $active && ! $teacher->is_verified && $user->hasPermission('teachers.verify'),
                'end' => $active && $primaryHere && $user->hasPermission('teachers.archive'),
                'reinstate' => ! $active && $primaryHere && $user->hasPermission('teachers.archive'),
                'notes' => $seesNotes && $primaryHere,
                'move' => $active && ($user->hasPermission('teachers.transfers.decide') || ($primaryHere && $user->hasPermission('teachers.transfers.request'))),
            ],
            'open_lessons' => $this->postings->openLessons($teacher, $global ? null : (int) $user->branch_id),
        ];
    }

    /** The audit entries of the file, from every branch the teacher has worked in: the history moves with the file. */
    public function log(User $user, Teacher $teacher): array
    {
        $rows = SystemAuditTrail::withoutGlobalScopes()->where('entity_type', 'teacher')->where('entity_id', (string) $teacher->id)
            ->when(! $user->hasPermission('teachers.notes'), fn ($q) => $q->whereNotIn('event_type', ['TEACHER_NOTE_ADDED', 'TEACHER_NOTE_CANCELLED']))
            ->orderByDesc('id')->limit(200)->get();
        $users = User::query()->whereIn('id', $rows->pluck('user_id')->filter()->unique())->pluck('name', 'id');
        $branches = Branch::query()->pluck('name', 'id');

        return $rows->map(function (SystemAuditTrail $row) use ($users, $branches) {
            $old = json_decode((string) $row->getRawOriginal('old_values'), true) ?: [];
            $new = json_decode((string) $row->getRawOriginal('new_values'), true) ?: [];
            $show = fn (string $key, mixed $v) => match (true) {
                $v === null || $v === '' => null,
                is_bool($v) => $v ? 'نعم' : 'لا',
                $key === 'branch_id' => $branches[$v] ?? $v,
                $key === 'gender' => config("teachers.genders.{$v}", $v),
                $key === 'marital_status' => config("teachers.marital_statuses.{$v}", $v),
                $key === 'job_title' => config("teachers.job_titles.{$v}", $v),
                $key === 'contract_type' => config("teachers.contract_types.{$v}", $v),
                $key === 'status' => config("teachers.statuses.{$v}", $v),
                $key === 'end_reason' => config("teachers.end_reasons.{$v}", $v),
                $key === 'degree_level' => config("teachers.degree_levels.{$v}", $v),
                $key === 'doc_type' => config("teachers.document_types.{$v}", $v),
                $key === 'kind' => (['DEGREE' => 'مؤهل', 'COURSE' => 'دورة'] + config('teachers.note_kinds'))[$v] ?? $v,
                default => $v,
            };

            return [
                'at' => InstituteClock::show($row->created_at),
                'by' => $users[$row->user_id] ?? null,
                'event_label' => self::EVENTS[$row->event_type] ?? $row->description,
                'changes' => collect(array_keys($new + $old))->map(fn ($key) => [
                    'label' => self::attributes()[$key] ?? $key, 'old' => $show($key, $old[$key] ?? null), 'new' => $show($key, $new[$key] ?? null),
                ])->values()->all(),
                'reason' => $row->reason,
            ];
        })->all();
    }

    /** The filtered list as an .xlsx file. */
    public function export(User $user, array $filters): string
    {
        $teachers = $this->list($user, $filters)->get();
        $rows = $this->rows($user, $teachers, TeacherAccess::branchFilter($user, $filters['branch_id'] ?? null));
        $byId = $teachers->keyBy('id');
        // a raw cell is never read as a formula, a number or a date
        $text = fn (mixed $v) => "\0" . $v;

        $sheet = [['رقم الملف', 'الاسم الكامل', 'الجنس', 'رقم الهوية', 'الجنسية', 'تاريخ الميلاد', 'الهاتف', 'التخصص', 'الفرع الأساسي',
            'الفروع الإضافية', 'المسمى الوظيفي', 'نوع التعاقد', 'تاريخ التعيين', 'تاريخ المباشرة', 'الحالة', 'التوثيق']];
        foreach ($rows as $r) {
            $t = $byId[$r['id']];
            $sheet[] = array_map($text, [
                $r['file_number'], $r['full_name'], $r['gender_label'], $t->identity_number, $t->nationality, $t->birth_date?->toDateString(),
                $t->phone, $r['specialization'], $r['branch_name'], implode('، ', $r['additional_branches']), $r['job_title_label'],
                $r['contract_type_label'], $t->appointment_date?->toDateString(), $t->service_start_date?->toDateString(), $r['status_label'],
                $r['is_verified'] ? 'موثق' : 'غير موثق',
            ]);
        }

        $this->audit->record(new AuditRecord(
            eventType: 'TEACHERS_LIST_EXPORTED', entityType: 'teachers_list', branchId: $user->branch_id,
            description: 'تصدير قائمة المعلمين', payload: ['count' => count($rows), 'filters' => array_filter($filters, 'filled')],
        ));

        return (string) SimpleXLSXGen::fromArray($sheet, 'المعلمون')->rightToLeft();
    }

    // ------------------------------------------------------------------ writes on the file

    /** @param array<string, mixed> $data validated by rules(), with branch_id for a central user */
    public function create(User $user, array $data): Teacher
    {
        $branchId = TeacherAccess::requireBranch($user, $data['branch_id'] ?? null);
        $job = $data['job_title'];
        $contract = $data['contract_type'];
        $data = Arr::except($data, ['branch_id', 'job_title', 'contract_type']);
        $data['external_service_years'] ??= 0;
        $this->assertIdentity($data['nationality'], $data['identity_number']);

        return app(SerialNumberAllocator::class)->issue('teachers', 'file_number', 'T-', 5, function (string $number) use ($user, $data, $branchId, $job, $contract) {
            // inside the retried transaction: two users saving the same identity end with this refusal, not with a retry
            $this->assertIdentity($data['nationality'], $data['identity_number']);
            $teacher = Teacher::create($data + ['file_number' => $number, 'branch_id' => $branchId, 'status' => Teacher::ACTIVE, 'created_by' => $user->id]);
            $this->postings->openPrimary($teacher, $branchId, $job, $contract, $data['service_start_date'] ?? now()->toDateString(), (int) $user->id);
            $this->record('TEACHER_CREATED', $teacher, new: array_filter($data, 'filled') + ['branch_id' => $branchId, 'job_title' => $job, 'contract_type' => $contract]);

            return $teacher;
        });
    }

    public function update(User $user, Teacher $teacher, array $data, string $reason, string $seenUpdatedAt): void
    {
        TeacherAccess::assertCanEdit($user, $teacher);
        $job = Arr::pull($data, 'job_title');
        $contract = Arr::pull($data, 'contract_type');
        if (array_key_exists('external_service_years', $data)) {
            $data['external_service_years'] ??= 0;
        }
        $this->assertIdentity($data['nationality'], $data['identity_number'], $teacher->id);

        DB::transaction(function () use ($user, $teacher, $data, $job, $contract, $reason, $seenUpdatedAt) {
            $teacher = $this->locked($teacher);
            TeacherAccess::assertCanEdit($user, $teacher);
            if ($teacher->updated_at?->format('Y-m-d H:i:s') !== $seenUpdatedAt) {
                throw TeachersException::conflict('عُدّل الملف من مستخدم آخر. حدّث الصفحة ثم أعد التعديل.');
            }
            $teacher->fill($data);
            $old = $new = [];
            foreach (array_keys($teacher->getDirty()) as $key) {
                $old[$key] = $teacher->getRawOriginal($key);
                $new[$key] = $teacher->getAttributes()[$key];
            }
            if ($teacher->getOriginal('is_verified') && array_intersect(array_keys($new), self::CORE)) {
                $teacher->fill(['is_verified' => false, 'verified_by' => null, 'verified_at' => null]);
                $old['is_verified'] = true;
                $new['is_verified'] = false;
            }
            $teacher->save();

            $posting = $this->postings->primary($teacher);
            // copied from the file at creation and editable nowhere else; a later posting has its own start date
            if (isset($new['service_start_date']) && TeacherPosting::withoutGlobalScopes()->where('teacher_id', $teacher->id)->where('is_primary', true)->count() === 1) {
                $posting->start_date = $data['service_start_date'];
            }
            foreach (['job_title' => $job, 'contract_type' => $contract] as $key => $value) {
                if ($posting->{$key} !== $value) {
                    $old[$key] = $posting->{$key};
                    $new[$key] = $value;
                }
            }
            $posting->update(['job_title' => $job, 'contract_type' => $contract]);
            // a change of the posting alone must also outdate the other copies of the form
            $teacher->touch();
            $this->record('TEACHER_UPDATED', $teacher, $old, $new, $reason);
        });
    }

    public function verify(User $user, Teacher $teacher): void
    {
        DB::transaction(function () use ($user, $teacher) {
            $teacher = $this->locked($teacher);
            if (! $teacher->isActive() || $teacher->is_verified) {
                throw TeachersException::conflict($teacher->is_verified ? 'الملف موثق بالفعل.' : 'خدمة المعلم منتهية.');
            }
            $teacher->update(['is_verified' => true, 'verified_by' => $user->id, 'verified_at' => now()]);
            $this->record('TEACHER_VERIFIED', $teacher, ['is_verified' => false], ['is_verified' => true]);
        });
    }

    public function endService(User $user, Teacher $teacher, array $data): void
    {
        $this->assertPrimaryBranch($user, $teacher);
        DB::transaction(function () use ($user, $teacher, $data) {
            $teacher = $this->locked($teacher);
            if (! $teacher->isActive()) {
                throw TeachersException::conflict('خدمة المعلم منتهية بالفعل.');
            }
            if (TeacherMovement::withoutGlobalScopes()->where('teacher_id', $teacher->id)->where('active_slot', 1)->exists()) {
                throw TeachersException::refuse('للمعلم طلب نقل أو تكليف لم يُبت فيه. أنهِ الطلب أو ألغه أولاً.', 'movement_open');
            }
            $lessons = $this->postings->openLessons($teacher);
            $this->postings->endAll($teacher, 'إنهاء الخدمة', $user, $data['ended_on']);
            $new = ['status' => Teacher::ENDED, 'ended_on' => $data['ended_on'], 'end_reason' => $data['end_reason'], 'end_notes' => $data['notes'] ?? null];
            $teacher->update($new);
            $this->record('TEACHER_SERVICE_ENDED', $teacher, ['status' => Teacher::ACTIVE], Arr::except($new, 'end_notes') + ['notes' => $new['end_notes']], $data['reason'], ['lessons_ended' => $lessons]);
        });
    }

    public function reinstate(User $user, Teacher $teacher, array $data): void
    {
        $this->assertPrimaryBranch($user, $teacher);
        $branchId = TeacherAccess::requireBranch($user, $data['branch_id']);
        DB::transaction(function () use ($user, $teacher, $data, $branchId) {
            $teacher = $this->locked($teacher);
            if ($teacher->isActive()) {
                throw TeachersException::conflict('المعلم على رأس العمل بالفعل.');
            }
            if ($teacher->ended_on && $data['start_date'] < $teacher->ended_on->toDateString()) {
                throw TeachersException::refuse('تاريخ المباشرة قبل تاريخ انتهاء الخدمة.', 'validation');
            }
            $old = ['status' => Teacher::ENDED, 'ended_on' => $teacher->ended_on?->toDateString(), 'end_reason' => $teacher->end_reason];
            $teacher->update(['status' => Teacher::ACTIVE, 'branch_id' => $branchId, 'ended_on' => null, 'end_reason' => null, 'end_notes' => null]);
            $this->postings->openPrimary($teacher, $branchId, $data['job_title'], $data['contract_type'], $data['start_date'], (int) $user->id);
            $this->record('TEACHER_REINSTATED', $teacher, $old, [
                'status' => Teacher::ACTIVE, 'branch_id' => $branchId, 'job_title' => $data['job_title'], 'contract_type' => $data['contract_type'],
                'start_date' => $data['start_date'],
            ], $data['reason']);
        });
    }

    // ------------------------------------------------------------------ qualifications, documents, notes

    public function saveQualification(User $user, Teacher $teacher, array $data, ?int $itemId = null): TeacherQualification
    {
        TeacherAccess::assertCanEdit($user, $teacher);
        $data['degree_level'] = $data['kind'] === 'DEGREE' ? ($data['degree_level'] ?? null) : null;
        $data['hours'] = $data['kind'] === 'COURSE' ? ($data['hours'] ?? null) : null;

        return DB::transaction(function () use ($user, $teacher, $data, $itemId) {
            if ($itemId === null) {
                $item = TeacherQualification::create($data + ['teacher_id' => $teacher->id, 'created_by' => $user->id]);
                $old = null;
            } else {
                $item = $this->qualification($teacher, $itemId);
                $old = $item->only(array_keys($data));
                $item->update($data);
            }
            // the event needs a reason and the screen asks for none here
            $this->record('TEACHER_UPDATED', $teacher, $old, $data, $itemId === null ? 'إضافة مؤهل أو دورة' : 'تصحيح مؤهل أو دورة', ['qualification_id' => $item->id]);

            return $item;
        });
    }

    public function cancelQualification(User $user, Teacher $teacher, int $itemId, string $reason): void
    {
        TeacherAccess::assertCanEdit($user, $teacher);
        DB::transaction(function () use ($user, $teacher, $itemId, $reason) {
            $item = $this->qualification($teacher, $itemId);
            $item->update(['cancelled_at' => now(), 'cancelled_by' => $user->id]);
            $this->record('TEACHER_UPDATED', $teacher, ['kind' => $item->kind, 'title' => $item->title], null, $reason, ['cancelled_qualification_id' => $item->id]);
        });
    }

    public function addDocument(User $user, Teacher $teacher, UploadedFile $file, string $type, ?string $title): TeacherDocument
    {
        TeacherAccess::assertCanEdit($user, $teacher);
        $stored = $this->vault->storeSecure($file, 'teachers/documents', (int) $teacher->branch_id);
        if (! $stored['success']) {
            throw TeachersException::refuse($stored['error'], 'file_refused');
        }

        try {
            return DB::transaction(function () use ($user, $teacher, $file, $type, $title, $stored) {
                $document = TeacherDocument::create([
                    'teacher_id' => $teacher->id, 'doc_type' => $type, 'title' => $title, 'vault_path' => $stored['path'], 'mime' => $stored['mime'],
                    'original_name' => mb_substr($file->getClientOriginalName(), 0, 200), 'file_hash' => $stored['hash'], 'uploaded_by' => $user->id,
                ]);
                $this->record('TEACHER_DOCUMENT_ADDED', $teacher, null, ['doc_type' => $type, 'title' => $title], payload: ['document_id' => $document->id]);

                return $document;
            });
        } catch (\Throwable $e) {
            $this->vault->discard([$stored['path']]);
            throw $e;
        }
    }

    /** @return array{0: TeacherDocument, 1: string} the row and its decrypted bytes; the read is audited */
    public function readDocument(Teacher $teacher, int $itemId): array
    {
        $document = TeacherDocument::query()->where('teacher_id', $teacher->id)->findOrFail($itemId);
        $content = $this->vault->retrieveDecrypted($document->vault_path);
        abort_if($content === null, 404, 'الملف غير موجود في الخزنة.');
        $this->audit->record(new AuditRecord(
            eventType: 'SECURE_FILE_ACCESSED', entityType: 'teacher_document', entityId: $document->id, branchId: (int) $teacher->branch_id,
            description: 'فتح مستند من ملف المعلم ' . $teacher->file_number,
        ));

        return [$document, $content];
    }

    public function addNote(User $user, Teacher $teacher, string $kind, string $body): TeacherNote
    {
        $this->assertPrimaryBranch($user, $teacher);

        return DB::transaction(function () use ($user, $teacher, $kind, $body) {
            $note = TeacherNote::create(['teacher_id' => $teacher->id, 'kind' => $kind, 'body' => $body, 'author_id' => $user->id]);
            // the text stays in its own table: the log is read by users who may not read notes
            $this->record('TEACHER_NOTE_ADDED', $teacher, null, ['kind' => $kind], payload: ['note_id' => $note->id]);

            return $note;
        });
    }

    public function cancelNote(User $user, Teacher $teacher, int $itemId, string $reason): void
    {
        $this->assertPrimaryBranch($user, $teacher);
        DB::transaction(function () use ($user, $teacher, $itemId, $reason) {
            $note = TeacherNote::query()->where('teacher_id', $teacher->id)->lockForUpdate()->findOrFail($itemId);
            if ($note->cancelled_at) {
                throw TeachersException::conflict('الملاحظة ملغاة بالفعل.');
            }
            $note->update(['cancelled_at' => now(), 'cancelled_by' => $user->id, 'cancel_reason' => $reason]);
            $this->record('TEACHER_NOTE_CANCELLED', $teacher, ['kind' => $note->kind], null, $reason, ['note_id' => $note->id]);
        });
    }

    // ------------------------------------------------------------------ helpers

    private function record(string $event, Teacher $teacher, ?array $old = null, ?array $new = null, ?string $reason = null, array $payload = []): void
    {
        $this->audit->record(new AuditRecord(
            eventType: $event, entityType: 'teacher', entityId: $teacher->id, old: $old, new: $new, reason: $reason,
            branchId: (int) $teacher->branch_id, description: self::EVENTS[$event] . ' ' . $teacher->file_number, payload: $payload,
        ));
    }

    private function locked(Teacher $teacher): Teacher
    {
        return Teacher::query()->lockForUpdate()->findOrFail($teacher->id);
    }

    private function qualification(Teacher $teacher, int $itemId): TeacherQualification
    {
        $item = TeacherQualification::query()->where('teacher_id', $teacher->id)->lockForUpdate()->findOrFail($itemId);
        if ($item->cancelled_at) {
            throw TeachersException::conflict('السجل ملغى ولا يقبل التعديل.');
        }

        return $item;
    }

    /** FR-03: an additional branch reads the file and changes nothing in it. */
    private function assertPrimaryBranch(User $user, Teacher $teacher): void
    {
        if (! $user->hasGlobalAccessScope() && (int) $teacher->branch_id !== (int) $user->branch_id) {
            throw TeachersException::forbidden('ملف المعلم يعدّله فرعه الأساسي أو الإدارة العامة.');
        }
    }

    private function assertIdentity(string $nationality, string $identity, ?int $selfId = null): void
    {
        if ($error = self::identityError($nationality, $identity)) {
            throw TeachersException::refuse($error, 'validation', ['identity_number' => [$error]]);
        }
        $holder = Teacher::withoutGlobalScopes()->where('identity_number', $identity)->when($selfId, fn ($q) => $q->whereKeyNot($selfId))->value('id');
        if ($holder) {
            throw TeachersException::refuse($this->duplicateMessage((int) $holder), 'duplicate_identity');
        }
    }

    /** A holder the user may not see is never named; one whose service has ended cannot be asked for, only reinstated. */
    private function duplicateMessage(int $holderId): string
    {
        if ($visible = Teacher::query()->find($holderId)) {
            return "المعلم مسجل بالفعل: {$visible->full_name} ({$visible->file_number}).";
        }

        return Teacher::withoutGlobalScopes()->whereKey($holderId)->value('status') === Teacher::ENDED
            ? 'رقم الهوية مسجل لمعلم منتهية خدمته. راجع الإدارة العامة لإعادته إلى العمل في فرعك.'
            : 'رقم الهوية مسجل لمعلم في فرع آخر. اطلب تكليفه في فرعك من صفحة النقل والتكليف.';
    }

    /** The open primary posting, or the last one of an ended teacher (needs `postings` loaded). */
    private function mainPosting(Teacher $teacher): ?TeacherPosting
    {
        return $teacher->postings->where('branch_id', $teacher->branch_id)->sortByDesc('id')->first();
    }

    private function serviceYears(Teacher $teacher): ?int
    {
        $start = $teacher->service_start_date ?? $teacher->appointment_date;
        if (! $start) {
            return $teacher->external_service_years ?: null;
        }
        $end = $teacher->ended_on ?? Carbon::today();

        return ($start->lte($end) ? (int) $start->diffInYears($end) : 0) + $teacher->external_service_years;
    }

    /** @return string[] what the file still lacks */
    public static function missing(Teacher $teacher, Collection $qualifications, Collection $documents): array
    {
        $labels = self::attributes();
        $missing = [];
        foreach (['birth_date', 'specialization', 'appointment_date', 'service_start_date', 'marital_status', 'address', 'emergency_phone'] as $key) {
            if (blank($teacher->{$key})) {
                $missing[] = $labels[$key];
            }
        }
        if ($qualifications->whereNull('cancelled_at')->where('kind', 'DEGREE')->isEmpty()) {
            $missing[] = 'المؤهل العلمي';
        }
        if ($documents->where('doc_type', 'IDENTITY')->isEmpty()) {
            $missing[] = 'صورة إثبات الهوية';
        }

        return $missing;
    }
}
