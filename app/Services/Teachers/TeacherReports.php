<?php

namespace App\Services\Teachers;

use App\Exceptions\Teachers\TeachersException;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Teachers\Teacher;
use App\Models\Teachers\TeacherAttendance;
use App\Models\Teachers\TeacherMovement;
use App\Models\Teachers\TeacherPosting;
use App\Models\Teachers\TeacherSubstitution;
use App\Models\Teachers\TeacherVisit;
use App\Models\Teachers\TeachingAssignment;
use App\Models\Teachers\TeachingClass;
use App\Models\Teachers\TimetableEntry;
use App\Models\User;
use App\Services\Academic\SubjectNameNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** The department's reports. Screen, xlsx and print all read the same array; a branch user only ever gets their own branch. */
class TeacherReports
{
    public const CATALOG = [
        'teachers' => ['title' => 'قائمة المعلمين', 'line' => 'المعلمون ومسمياتهم الوظيفية وأنواع تعاقدهم وتوثيق ملفاتهم.', 'filters' => ['branch_id', 'status', 'job_title', 'contract_type', 'gender']],
        'branches' => ['title' => 'توزيع المعلمين على الفروع', 'line' => 'أعداد المعلمين في كل فرع حسب الجنس ونوع التعاقد.', 'filters' => ['branch_id']],
        'load' => ['title' => 'النصاب الأسبوعي', 'line' => 'حصص كل معلم في الأسبوع مقارنة بنصابه.', 'filters' => ['branch_id', 'year_id']],
        'coverage' => ['title' => 'المقررات غير المغطاة', 'line' => 'مقررات الفصول التي لا معلم لها أو لم تكتمل حصصها.', 'filters' => ['branch_id', 'year_id']],
        'qualifications' => ['title' => 'المؤهلات العلمية', 'line' => 'أعلى مؤهل لكل معلم ومن لم يُسجل له مؤهل.', 'filters' => ['branch_id', 'degree_level']],
        'service' => ['title' => 'الأعمار وسنوات الخدمة', 'line' => 'عمر كل معلم ومدة خدمته.', 'filters' => ['branch_id']],
        'completeness' => ['title' => 'اكتمال الملفات', 'line' => 'البيانات والمستندات الناقصة في ملف كل معلم.', 'filters' => ['branch_id']],
        'movements' => ['title' => 'النقل والتكليف', 'line' => 'طلبات النقل والتكليف الإضافي وما انتهت إليه.', 'filters' => ['branch_id', 'type', 'status', 'from', 'to']],
        'additional' => ['title' => 'المكلفون في أكثر من فرع', 'line' => 'التكليفات الإضافية القائمة.', 'filters' => ['branch_id']],
        'attendance' => ['title' => 'حضور المعلمين', 'line' => 'أيام الحضور والغياب والتأخر في فترة.', 'filters' => ['branch_id', 'month', 'from', 'to']],
        'substitutions' => ['title' => 'حصص الاحتياط', 'line' => 'الحصص التي كُلف فيها بديل في فترة.', 'filters' => ['branch_id', 'month', 'from', 'to']],
        'visits' => ['title' => 'التوجيه الفني والميداني', 'line' => 'زيارات التوجيه في فترة وتقديراتها وتوصياتها.', 'filters' => ['branch_id', 'month', 'from', 'to']],
        'duplicates' => ['title' => 'الملفات المتشابهة', 'line' => 'ملفات بالاسم وتاريخ الميلاد نفسيهما أو بالهاتف نفسه.', 'filters' => []],
    ];

    /** @return array{key:string,title:string,columns:list<array>,rows:list<array>,summary:list<array>,filters:list<string>,notes:list<string>} */
    public function build(string $key, User $user, array $filters = []): array
    {
        abort_unless(isset(self::CATALOG[$key]), 404);
        if ($key === 'duplicates' && ! $user->hasGlobalAccessScope()) {
            throw TeachersException::forbidden('هذا التقرير للإدارة العامة.');
        }

        $f = Validator::make($filters, [
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'month' => ['nullable', 'date_format:Y-m'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...(empty($filters['from']) ? [] : ['after_or_equal:from'])],
            'status' => ['nullable', Rule::in($key === 'movements' ? array_keys(config('teachers.movement_statuses')) : ['ACTIVE', 'ENDED', 'ALL'])],
            'type' => ['nullable', Rule::in(array_keys(config('teachers.movement_types')))],
            'job_title' => ['nullable', Rule::in(array_keys(config('teachers.job_titles')))],
            'contract_type' => ['nullable', Rule::in(array_keys(config('teachers.contract_types')))],
            'gender' => ['nullable', Rule::in(array_keys(config('teachers.genders')))],
            'degree_level' => ['nullable', Rule::in([...array_keys(config('teachers.degree_levels')), 'NONE'])],
        ], [], [
            'branch_id' => 'الفرع', 'year_id' => 'العام الدراسي', 'month' => 'الشهر', 'from' => 'من تاريخ', 'to' => 'إلى تاريخ', 'status' => 'الحالة',
            'type' => 'نوع الطلب', 'job_title' => 'المسمى الوظيفي', 'contract_type' => 'نوع التعاقد', 'gender' => 'الجنس', 'degree_level' => 'المؤهل',
        ])->validate();
        $f['branch_id'] = TeacherAccess::branchFilter($user, $f['branch_id'] ?? null);

        return ['key' => $key, 'title' => self::CATALOG[$key]['title'], 'filters' => self::CATALOG[$key]['filters']]
            + $this->{$key}($f, $user) + ['notes' => []];
    }

    private function teachers(array $f, User $user): array
    {
        $contact = $user->hasPermission('teachers.view');
        $rows = $this->people($f['branch_id'], ($f['status'] ?? null) ?: 'ACTIVE')
            ->when($f['gender'] ?? null, fn ($q, $g) => $q->where('gender', $g))->get()
            ->map(function (Teacher $t) use ($contact) {
                $p = $this->posting($t);

                return [
                    'file_number' => $t->file_number, 'full_name' => $t->full_name, 'gender' => $this->label('genders', $t->gender),
                    'branch' => $t->branch?->name, 'job_code' => $p?->job_title, 'contract_code' => $p?->contract_type,
                    'job_title' => $this->label('job_titles', $p?->job_title), 'contract_type' => $this->label('contract_types', $p?->contract_type),
                    'specialization' => $t->specialization, 'status' => $this->label('statuses', $t->status), 'verified' => $t->is_verified ? 'موثق' : 'غير موثق',
                ] + ($contact ? ['identity_number' => $t->identity_number, 'phone' => $t->phone] : []);
            })
            ->when($f['job_title'] ?? null, fn ($c, $v) => $c->where('job_code', $v))
            ->when($f['contract_type'] ?? null, fn ($c, $v) => $c->where('contract_code', $v))
            ->map(fn ($r) => array_diff_key($r, ['job_code' => 1, 'contract_code' => 1]))->values();

        return [
            'columns' => $this->columns([
                'file_number' => 'رقم الملف', 'full_name' => 'الاسم', 'gender' => 'الجنس', 'branch' => 'الفرع الأساسي', 'job_title' => 'المسمى الوظيفي',
                'contract_type' => 'نوع التعاقد', 'specialization' => 'التخصص',
            ] + ($contact ? ['identity_number' => 'رقم الهوية', 'phone' => 'الهاتف'] : []) + ['status' => 'الحالة', 'verified' => 'التوثيق']),
            'rows' => $rows->all(),
            'summary' => $this->summary([
                'عدد المعلمين' => $rows->count(), 'ذكور' => $rows->where('gender', 'ذكر')->count(), 'إناث' => $rows->where('gender', 'أنثى')->count(),
                'ملفات موثقة' => $rows->where('verified', 'موثق')->count(),
            ]),
        ];
    }

    private function branches(array $f, User $user): array
    {
        // every open posting of the visible teachers: the ones of other branches only tell who works in more than one
        $all = TeacherPosting::query()->where('active_slot', 1)->whereHas('teacher', fn ($q) => $q->where('status', Teacher::ACTIVE))
            ->with('teacher:id,gender,is_verified')->get();
        $mine = $f['branch_id'] === null ? $all : $all->where('branch_id', $f['branch_id']);
        $byBranch = $mine->groupBy('branch_id');
        $contracts = config('teachers.contract_types');

        $rows = Branch::query()->when($f['branch_id'] !== null, fn ($q) => $q->whereKey($f['branch_id']))->orderBy('name')->get(['id', 'name'])
            ->map(function (Branch $b) use ($byBranch, $contracts) {
                $list = $byBranch->get($b->id, collect());
                $row = [
                    'branch' => $b->name, 'total' => $list->count(), 'primary' => $list->where('is_primary', true)->count(),
                    'additional' => $list->where('is_primary', false)->count(),
                    'male' => $list->filter(fn ($p) => $p->teacher->gender === 'MALE')->count(),
                    'female' => $list->filter(fn ($p) => $p->teacher->gender === 'FEMALE')->count(),
                    'verified' => $list->filter(fn ($p) => $p->teacher->is_verified)->count(),
                ];
                foreach (array_keys($contracts) as $code) {
                    $row[strtolower($code)] = $list->where('contract_type', $code)->count();
                }

                return $row;
            });
        $labels = ['branch' => 'الفرع', 'total' => 'العاملون', 'primary' => 'أساسي', 'additional' => 'إضافي', 'male' => 'ذكور', 'female' => 'إناث', 'verified' => 'ملفات موثقة']
            + array_combine(array_map('strtolower', array_keys($contracts)), array_values($contracts));
        $people = $mine->unique('teacher_id');
        $shared = $all->countBy('teacher_id')->filter(fn ($n) => $n > 1);

        return [
            'columns' => $this->columns($labels, array_diff(array_keys($labels), ['branch'])),
            'rows' => $rows->all(),
            'summary' => $this->summary([
                'المعلمون دون تكرار' => $people->count(),
                'يعملون في أكثر من فرع' => $people->filter(fn ($p) => $shared->has($p->teacher_id))->count(),
                'ملفات موثقة' => $people->filter(fn ($p) => $p->teacher->is_verified)->count(),
            ]),
            'notes' => ['المعلم العامل في أكثر من فرع يُحسب في كل فرع منها، ويُحسب مرة واحدة في «المعلمون دون تكرار».'],
        ];
    }

    private function load(array $f, User $user): array
    {
        $year = TeacherAccess::year($f['year_id'] ?? null);
        $teachers = $this->people($f['branch_id'])->get();
        // counts only: a shared teacher's quota covers the lessons of every branch
        $counts = TimetableEntry::withoutGlobalScopes()->where('academic_year_id', $year->id)->where('active_slot', 1)
            ->whereIn('teacher_id', $teachers->pluck('id'))->selectRaw('teacher_id, branch_id, count(*) as n')->groupBy('teacher_id', 'branch_id')->get()
            ->groupBy('teacher_id');
        $default = TeachersSettings::defaultQuota();

        $rows = $teachers->map(function (Teacher $t) use ($counts, $default, $f) {
            $mine = $counts->get($t->id, collect());
            $total = (int) $mine->sum('n');
            $quota = $t->weekly_quota ?? $default;

            return ['file_number' => $t->file_number, 'full_name' => $t->full_name, 'branch' => $t->branch?->name]
                + ($f['branch_id'] !== null ? ['here' => (int) $mine->where('branch_id', $f['branch_id'])->sum('n')] : [])
                + [
                    'lessons' => $total, 'quota' => $quota, 'difference' => $total - $quota,
                    'state' => match (true) {
                        $total === 0 => 'بلا حصص',
                        $total < $quota => 'أقل من النصاب',
                        $total === $quota => 'مكتمل',
                        default => 'زيادة',
                    },
                ];
        });

        return [
            'columns' => $this->columns(
                ['file_number' => 'رقم الملف', 'full_name' => 'الاسم', 'branch' => 'الفرع الأساسي']
                + ($f['branch_id'] !== null ? ['here' => 'حصصه في الفرع'] : [])
                + ['lessons' => 'مجموع حصصه', 'quota' => 'النصاب', 'difference' => 'الفرق', 'state' => 'الحالة'],
                ['here', 'lessons', 'quota', 'difference'],
            ),
            'rows' => $rows->all(),
            'summary' => $this->summary([
                'بلا حصص' => $rows->where('state', 'بلا حصص')->count(), 'أقل من النصاب' => $rows->where('state', 'أقل من النصاب')->count(),
                'مكتمل' => $rows->where('state', 'مكتمل')->count(), 'زيادة' => $rows->where('state', 'زيادة')->count(),
            ]),
            'notes' => ['العام الدراسي: ' . $year->name . '. مجموع الحصص يشمل حصص المعلم في كل الفروع.'],
        ];
    }

    private function coverage(array $f, User $user): array
    {
        $year = TeacherAccess::year($f['year_id'] ?? null);
        $classes = TeachingClass::query()->with(['branch:id,name', 'studyYear:id,name,level_order'])->where('academic_year_id', $year->id)->where('is_active', true)
            ->when($f['branch_id'] !== null, fn ($q) => $q->where('branch_id', $f['branch_id']))->get()
            ->sortBy(fn ($c) => [$c->branch?->name, $c->studyYear?->level_order, $c->name]);
        $courses = Course::query()->forAcademicYear((int) $year->id)->where('is_active', true)->orderBy('code')->get()->groupBy('study_year_id');
        $assigned = TeachingAssignment::query()->with('teacher:id,full_name')->withCount('openEntries')->where('academic_year_id', $year->id)->where('active_slot', 1)
            ->when($f['branch_id'] !== null, fn ($q) => $q->where('branch_id', $f['branch_id']))->get()
            ->groupBy(fn ($a) => $a->teaching_class_id . '-' . $a->course_id);

        $required = 0;
        $rows = [];
        foreach ($classes as $class) {
            foreach ($courses->get($class->study_year_id, collect()) as $course) {
                if ($class->department_id && (int) $course->department_id !== (int) $class->department_id) {
                    continue;
                }
                $required++;
                $mine = $assigned->get($class->id . '-' . $course->id, collect());
                $weekly = (int) ($mine->isEmpty() ? $course->weekly_hours : $mine->sum('weekly_periods'));
                $scheduled = (int) $mine->sum('open_entries_count');
                if ($mine->isNotEmpty() && $scheduled >= $weekly) {
                    continue;
                }
                $rows[] = [
                    'branch' => $class->branch?->name, 'class' => $class->name, 'study_year' => $class->studyYear?->name, 'course' => $course->name,
                    'teacher' => $mine->map(fn ($a) => $a->teacher?->full_name)->implode('، '), 'weekly' => $weekly, 'scheduled' => $scheduled,
                    'state' => $mine->isEmpty() ? 'بلا معلم' : 'حصص ناقصة',
                ];
            }
        }
        $none = count(array_filter($rows, fn ($r) => $r['state'] === 'بلا معلم'));

        return [
            'columns' => $this->columns([
                'branch' => 'الفرع', 'class' => 'الفصل', 'study_year' => 'السنة الدراسية', 'course' => 'المقرر', 'teacher' => 'المعلم',
                'weekly' => 'الحصص المطلوبة', 'scheduled' => 'في الجدول', 'state' => 'الحالة',
            ], ['weekly', 'scheduled']),
            'rows' => $rows,
            'summary' => $this->summary([
                'مقررات الفصول' => $required, 'مكتملة' => $required - count($rows), 'بلا معلم' => $none, 'حصص ناقصة' => count($rows) - $none,
            ]),
            'notes' => ['العام الدراسي: ' . $year->name . '.'],
        ];
    }

    private function qualifications(array $f, User $user): array
    {
        $levels = config('teachers.degree_levels'); // highest first
        $order = array_flip(array_keys($levels));
        $rows = $this->people($f['branch_id'])->with('qualifications')->get()->map(function (Teacher $t) use ($order, $levels) {
            $degrees = $t->qualifications->where('kind', 'DEGREE');
            $top = $degrees->sortBy(fn ($q) => [$order[$q->degree_level] ?? count($order), -(int) $q->year])->first();

            return [
                'code' => $top ? ($top->degree_level ?: 'OTHER') : 'NONE',
                'file_number' => $t->file_number, 'full_name' => $t->full_name, 'branch' => $t->branch?->name,
                'degree' => $top ? ($levels[$top->degree_level] ?? $levels['OTHER']) : 'لا يوجد', 'title' => $top?->title, 'major' => $top?->major,
                'institution' => $top?->institution, 'year' => $top?->year, 'courses' => $t->qualifications->where('kind', 'COURSE')->count(),
            ];
        })->when($f['degree_level'] ?? null, fn ($c, $v) => $c->where('code', $v))->values();

        $summary = ['عدد المعلمين' => $rows->count()];
        foreach ($levels + ['NONE' => 'بلا مؤهل مسجل'] as $code => $label) {
            if ($n = $rows->where('code', $code)->count()) {
                $summary[$label] = $n;
            }
        }

        return [
            'columns' => $this->columns([
                'file_number' => 'رقم الملف', 'full_name' => 'الاسم', 'branch' => 'الفرع الأساسي', 'degree' => 'أعلى مؤهل', 'title' => 'اسم المؤهل',
                'major' => 'التخصص', 'institution' => 'الجهة المانحة', 'year' => 'سنة الحصول', 'courses' => 'الدورات',
            ], ['year', 'courses']),
            'rows' => $rows->map(fn ($r) => array_diff_key($r, ['code' => 1]))->all(),
            'summary' => $this->summary($summary),
        ];
    }

    private function service(array $f, User $user): array
    {
        $today = now()->startOfDay();
        $rows = $this->people($f['branch_id'])->get()->map(function (Teacher $t) use ($today) {
            $start = $t->service_start_date ?? $t->appointment_date;
            $here = $start ? max(0, (int) $start->diffInYears($today)) : null;

            return [
                'file_number' => $t->file_number, 'full_name' => $t->full_name, 'branch' => $t->branch?->name, 'gender' => $this->label('genders', $t->gender),
                'birth_date' => $t->birth_date?->format('Y-m-d'), 'age' => $t->birth_date ? (int) $t->birth_date->diffInYears($today) : null,
                'start' => $start?->format('Y-m-d'), 'years' => $here, 'external' => $t->external_service_years,
                'total' => $here === null && ! $t->external_service_years ? null : (int) $here + $t->external_service_years,
            ];
        })->sortByDesc(fn ($r) => $r['age'] ?? -1)->values();

        $band = fn (string $key, int $from, int $to) => $rows->filter(fn ($r) => $r[$key] !== null && $r[$key] >= $from && $r[$key] <= $to)->count();

        return [
            'columns' => $this->columns([
                'file_number' => 'رقم الملف', 'full_name' => 'الاسم', 'branch' => 'الفرع الأساسي', 'gender' => 'الجنس', 'birth_date' => 'تاريخ الميلاد',
                'age' => 'العمر', 'start' => 'تاريخ المباشرة', 'years' => 'سنوات الخدمة بالمعهد', 'external' => 'سنوات خارجه', 'total' => 'مجموع الخدمة',
            ], ['age', 'years', 'external', 'total']),
            'rows' => $rows->all(),
            'summary' => $this->summary([
                'عدد المعلمين' => $rows->count(), 'العمر أقل من 30' => $band('age', 0, 29), 'من 30 إلى 39' => $band('age', 30, 39),
                'من 40 إلى 49' => $band('age', 40, 49), 'من 50 إلى 59' => $band('age', 50, 59), '60 فأكثر' => $band('age', 60, 200),
                'العمر غير مسجل' => $rows->whereNull('age')->count(), 'خدمة أقل من 5 سنوات' => $band('total', 0, 4),
                'خدمة من 5 إلى 19 سنة' => $band('total', 5, 19), 'خدمة 20 سنة فأكثر' => $band('total', 20, 200),
            ]),
        ];
    }

    private function completeness(array $f, User $user): array
    {
        // an empty file lacks every checked item, so it gives the number of items
        $checked = count(TeacherFileService::missing(new Teacher(), collect(), collect()));
        $rows = $this->people($f['branch_id'])->with(['qualifications', 'documents'])->get()->map(function (Teacher $t) use ($checked) {
            $missing = TeacherFileService::missing($t, $t->qualifications, $t->documents);

            return [
                'file_number' => $t->file_number, 'full_name' => $t->full_name, 'branch' => $t->branch?->name,
                'percent' => (int) round(100 * ($checked - count($missing)) / $checked), 'count' => count($missing),
                'missing' => implode('، ', $missing), 'verified' => $t->is_verified ? 'موثق' : 'غير موثق',
            ];
        })->sortBy(fn ($r) => [$r['percent'], $r['full_name']])->values();

        return [
            'columns' => $this->columns([
                'file_number' => 'رقم الملف', 'full_name' => 'الاسم', 'branch' => 'الفرع الأساسي', 'percent' => 'نسبة الاكتمال %', 'count' => 'عدد النواقص',
                'missing' => 'النواقص', 'verified' => 'التوثيق',
            ], ['percent', 'count']),
            'rows' => $rows->all(),
            'summary' => $this->summary([
                'عدد المعلمين' => $rows->count(), 'ملفات مكتملة' => $rows->where('count', 0)->count(), 'ملفات ناقصة' => $rows->where('count', '>', 0)->count(),
                'متوسط الاكتمال %' => (int) round($rows->avg('percent') ?? 0),
            ]),
        ];
    }

    private function movements(array $f, User $user): array
    {
        $rows = TeacherMovement::query()->with(['teacher', 'fromBranch:id,name', 'toBranch:id,name'])
            ->when($f['branch_id'] !== null, fn ($q) => $q->where(fn ($w) => $w->where('from_branch_id', $f['branch_id'])->orWhere('to_branch_id', $f['branch_id'])))
            ->when($f['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '<=', $v))
            ->orderByDesc('id')->get();
        $visible = TeacherMovement::visibleTeacherIds($rows->pluck('teacher_id'));
        $rows = $rows->map(fn (TeacherMovement $m) => [
            'number' => $m->movement_number,
            'full_name' => ($hidden = $m->hidesTeacherFrom($user, $visible)) ? TeacherMovement::HIDDEN_NAME : $m->teacher?->full_name,
            'file_number' => $hidden ? '' : $m->teacher?->file_number,
            'type' => $this->label('movement_types', $m->type), 'from' => $m->fromBranch?->name, 'to' => $m->toBranch?->name,
            'status' => $this->label('movement_statuses', $m->status), 'requested' => $m->created_at?->format('Y-m-d'),
            'effective' => $m->effective_on?->format('Y-m-d'), 'reason' => $m->reason,
        ]);

        $summary = ['عدد الطلبات' => $rows->count()];
        foreach ($rows->countBy('status') as $status => $n) {
            $summary[$status] = $n;
        }

        return [
            'columns' => $this->columns([
                'number' => 'رقم الطلب', 'full_name' => 'المعلم', 'file_number' => 'رقم الملف', 'type' => 'نوع الطلب', 'from' => 'من فرع', 'to' => 'إلى فرع',
                'status' => 'الحالة', 'requested' => 'تاريخ الطلب', 'effective' => 'تاريخ التنفيذ', 'reason' => 'السبب',
            ]),
            'rows' => $rows->all(),
            'summary' => $this->summary($summary),
        ];
    }

    private function additional(array $f, User $user): array
    {
        $b = $f['branch_id'];
        $rows = TeacherPosting::query()->with(['teacher.branch:id,name', 'branch:id,name'])->where('active_slot', 1)->where('is_primary', false)
            ->when($b !== null, fn ($q) => $q->where(fn ($w) => $w->where('branch_id', $b)->orWhereHas('teacher', fn ($t) => $t->where('branch_id', $b))))
            ->get()
            ->map(fn (TeacherPosting $p) => [
                'file_number' => $p->teacher->file_number, 'full_name' => $p->teacher->full_name, 'primary' => $p->teacher->branch?->name,
                'additional' => $p->branch?->name, 'job_title' => $this->label('job_titles', $p->job_title), 'since' => $p->start_date?->format('Y-m-d'),
            ])->sortBy('full_name')->values();

        return [
            'columns' => $this->columns([
                'file_number' => 'رقم الملف', 'full_name' => 'الاسم', 'primary' => 'الفرع الأساسي', 'additional' => 'الفرع الإضافي', 'job_title' => 'المسمى الوظيفي', 'since' => 'منذ',
            ]),
            'rows' => $rows->all(),
            'summary' => $this->summary(['عدد التكليفات' => $rows->count(), 'عدد المعلمين' => $rows->unique('file_number')->count()]),
        ];
    }

    private function attendance(array $f, User $user): array
    {
        [$from, $to] = $this->range($f);
        $statuses = config('teachers.attendance_statuses');
        $branchNames = Branch::query()->pluck('name', 'id');
        $rows = TeacherAttendance::query()->with('teacher:id,file_number,full_name')->whereDate('record_date', '>=', $from)->whereDate('record_date', '<=', $to)
            ->when($f['branch_id'] !== null, fn ($q) => $q->where('branch_id', $f['branch_id']))
            ->selectRaw('teacher_id, branch_id, status, count(*) as days, sum(late_minutes) as minutes')->groupBy('teacher_id', 'branch_id', 'status')->get()
            ->groupBy(fn ($r) => $r->teacher_id . '-' . $r->branch_id)
            ->map(function (Collection $group) use ($statuses, $branchNames) {
                $first = $group->first();
                $row = ['file_number' => $first->teacher?->file_number, 'full_name' => $first->teacher?->full_name, 'branch' => $branchNames[$first->branch_id] ?? ''];
                foreach (array_keys($statuses) as $code) {
                    $row[strtolower($code)] = (int) $group->where('status', $code)->sum('days');
                }

                return $row + ['minutes' => (int) $group->sum('minutes')];
            })->sortBy(fn ($r) => [$r['branch'], $r['full_name']])->values();

        $labels = ['file_number' => 'رقم الملف', 'full_name' => 'المعلم', 'branch' => 'الفرع'];
        $numeric = [];
        $summary = ['عدد المعلمين' => $rows->unique('file_number')->count()];
        foreach ($statuses as $code => $label) {
            $key = strtolower($code);
            $labels[$key] = $label;
            $numeric[] = $key;
            $summary[$label] = (int) $rows->sum($key);
        }

        return [
            'columns' => $this->columns($labels + ['minutes' => 'دقائق التأخير'], [...$numeric, 'minutes']),
            'rows' => $rows->all(),
            'summary' => $this->summary($summary),
            'notes' => ["الفترة من {$from} إلى {$to}. الأعداد بالأيام، من الأيام التي سُجل فيها الحضور."],
        ];
    }

    private function substitutions(array $f, User $user): array
    {
        [$from, $to] = $this->range($f);
        $branchNames = Branch::query()->pluck('name', 'id');
        $rows = TeacherSubstitution::query()
            ->with(['absentTeacher:id,full_name', 'substitute:id,full_name', 'period', 'entry.teachingClass', 'entry.assignment.course'])
            ->whereDate('record_date', '>=', $from)->whereDate('record_date', '<=', $to)
            ->when($f['branch_id'] !== null, fn ($q) => $q->where('branch_id', $f['branch_id']))
            ->orderBy('record_date')->orderBy('branch_id')->get()
            ->sortBy(fn ($s) => [$s->record_date->format('Y-m-d'), $s->branch_id, $s->period?->period_no])
            ->map(fn (TeacherSubstitution $s) => [
                'date' => $s->record_date->format('Y-m-d'), 'branch' => $branchNames[$s->branch_id] ?? '', 'period' => $s->period?->period_no,
                'class' => $s->entry?->teachingClass?->name, 'course' => $s->entry?->assignment?->course?->name,
                'absent' => $s->absentTeacher?->full_name, 'substitute' => $s->substitute?->full_name,
                'status' => $this->label('substitution_statuses', $s->status), 'notes' => $s->notes,
            ])->values();

        $summary = ['عدد التكليفات' => $rows->count()];
        foreach (config('teachers.substitution_statuses') as $label) {
            $summary[$label] = $rows->where('status', $label)->count();
        }

        return [
            'columns' => $this->columns([
                'date' => 'التاريخ', 'branch' => 'الفرع', 'period' => 'الحصة', 'class' => 'الفصل', 'course' => 'المقرر', 'absent' => 'المعلم الغائب',
                'substitute' => 'البديل', 'status' => 'الحالة', 'notes' => 'ملاحظات',
            ], ['period']),
            'rows' => $rows->all(),
            'summary' => $this->summary($summary),
            'notes' => ["الفترة من {$from} إلى {$to}."],
        ];
    }

    private function visits(array $f, User $user): array
    {
        [$from, $to] = $this->range($f);
        $rows = TeacherVisit::query()->with(['branch:id,name', 'teacher:id,full_name'])->whereNull('cancelled_at')
            ->when($f['branch_id'] !== null, fn ($q) => $q->where('branch_id', $f['branch_id']))
            ->whereDate('visit_date', '>=', $from)->whereDate('visit_date', '<=', $to)->orderBy('visit_date')->orderBy('id')->get();
        $summary = ['عدد الزيارات' => $rows->count()];
        foreach (['kind' => 'visit_kinds', 'rating' => 'visit_ratings'] as $column => $list) {
            foreach (array_filter($rows->countBy($column)->all(), 'strlen', ARRAY_FILTER_USE_KEY) as $code => $n) {
                $summary[$this->label($list, $code)] = $n;
            }
        }

        return [
            'columns' => $this->columns(['date' => 'التاريخ', 'kind' => 'النوع', 'branch' => 'الفرع', 'teacher' => 'المعلم', 'topic' => 'الموضوع', 'supervisor' => 'الموجه', 'rating' => 'التقدير', 'recommendations' => 'التوصيات']),
            'rows' => $rows->map(fn (TeacherVisit $v) => ['date' => $v->visit_date->format('Y-m-d'), 'kind' => $v->kindLabel(), 'branch' => $v->branch?->name, 'teacher' => (string) $v->teacher?->full_name,
                'topic' => (string) $v->topic, 'supervisor' => $v->supervisor_name, 'rating' => $this->label('visit_ratings', $v->rating), 'recommendations' => (string) $v->recommendations])->all(),
            'summary' => $this->summary($summary),
            'notes' => ["الفترة من {$from} إلى {$to}. التقارير الملغاة لا تُحسب."],
        ];
    }

    private function duplicates(array $f, User $user): array
    {
        $contact = $user->hasPermission('teachers.view');
        $teachers = Teacher::query()->with('branch:id,name')->orderBy('id')->get();
        $keys = [
            'الاسم وتاريخ الميلاد' => fn (Teacher $t) => $t->birth_date
                ? str_replace(' ', '', SubjectNameNormalizer::normalize($t->full_name)) . '|' . $t->birth_date->format('Y-m-d') : '',
            // the last 9 digits: the same number written with or without the country code
            'رقم الهاتف' => fn (Teacher $t) => substr(preg_replace('/\D/', '', (string) $t->phone), -9),
        ];

        $rows = [];
        $summary = [];
        $group = 0;
        foreach ($keys as $reason => $key) {
            $groups = $teachers->groupBy($key)->filter(fn ($g, $k) => (string) $k !== '' && $g->count() > 1);
            $summary['تشابه في ' . $reason] = $groups->count();
            foreach ($groups as $same) {
                $group++;
                foreach ($same as $t) {
                    $rows[] = [
                        'group' => $group, 'match' => $reason, 'file_number' => $t->file_number, 'full_name' => $t->full_name,
                        'birth_date' => $t->birth_date?->format('Y-m-d'),
                    ] + ($contact ? ['phone' => $t->phone] : []) + ['branch' => $t->branch?->name, 'status' => $this->label('statuses', $t->status)];
                }
            }
        }

        return [
            'columns' => $this->columns([
                'group' => 'المجموعة', 'match' => 'وجه التشابه', 'file_number' => 'رقم الملف', 'full_name' => 'الاسم', 'birth_date' => 'تاريخ الميلاد',
            ] + ($contact ? ['phone' => 'الهاتف'] : []) + ['branch' => 'الفرع الأساسي', 'status' => 'الحالة'], ['group']),
            'rows' => $rows,
            'summary' => $this->summary($summary),
            'notes' => ['التشابه لا يعني أن الملفين لشخص واحد؛ راجع الملفين قبل أي إجراء.'],
        ];
    }

    /** Teachers working in the branch (ACTIVE), or whose service ended there (ENDED), or both (ALL). */
    private function people(?int $branchId, string $status = 'ACTIVE'): Builder
    {
        return Teacher::query()->with(['branch:id,name', 'postings'])
            ->where(function (Builder $q) use ($branchId, $status) {
                if ($status !== 'ENDED') {
                    $q->where(fn (Builder $a) => $a->workingIn($branchId));
                }
                if ($status !== 'ACTIVE') {
                    $q->orWhere(fn (Builder $e) => $e->where('teachers.status', Teacher::ENDED)
                        ->when($branchId !== null, fn ($b) => $b->where('teachers.branch_id', $branchId)));
                }
            })->orderBy('full_name')->orderBy('id');
    }

    /** The open primary posting, or the last one of an ended teacher. */
    private function posting(Teacher $t): ?TeacherPosting
    {
        return $t->postings->where('is_primary', true)->where('branch_id', $t->branch_id)->sortByDesc(fn ($p) => [$p->active_slot ?? 0, $p->id])->first();
    }

    /** @return array{0:string,1:string} from/to when given, the missing end from the month of the other; else the month asked for, else this month */
    private function range(array $f): array
    {
        // a typed date wins over the month the page prefills
        $asked = substr(($f['from'] ?? null) ?: (($f['to'] ?? null) ?: ''), 0, 7) ?: (($f['month'] ?? null) ?: now()->format('Y-m'));
        $month = Carbon::createFromFormat('!Y-m', $asked);

        return [($f['from'] ?? null) ?: $month->toDateString(), ($f['to'] ?? null) ?: $month->copy()->endOfMonth()->toDateString()];
    }

    private function label(string $list, ?string $code): string
    {
        return (string) (config("teachers.{$list}")[$code] ?? '');
    }

    private function columns(array $labels, array $numeric = []): array
    {
        return array_map(fn ($k) => ['key' => $k, 'label' => $labels[$k], 'num' => in_array($k, $numeric, true)], array_keys($labels));
    }

    private function summary(array $values): array
    {
        return array_map(fn ($k) => ['label' => (string) $k, 'value' => $values[$k]], array_keys($values));
    }
}
