<?php

namespace App\Services\Teachers;

use App\Exceptions\Teachers\TeachersException;
use App\Models\AcademicYear;
use App\Models\Teachers\ReserveDuty;
use App\Models\Teachers\Teacher;
use App\Models\Teachers\TeacherAttendance;
use App\Models\Teachers\TeacherPosting;
use App\Models\Teachers\TeacherSubstitution;
use App\Models\Teachers\TeachingPeriod;
use App\Models\Teachers\TimetableEntry;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The daily work of a branch: the weekly reserve roster, teacher attendance and the cover of absent teachers' lessons. */
class SubstitutionService
{
    public function __construct(
        private readonly TeachingCalendar $calendar,
        private readonly AuditLedger $audit,
        private readonly TeacherPostingService $postings,
    ) {}

    /** @return array<string, mixed> */
    public function reserves(int $branchId, AcademicYear $year, User $user): array
    {
        $duties = ReserveDuty::query()->with('teacher:id,full_name')->where('branch_id', $branchId)->where('academic_year_id', $year->id)
            ->where('active_slot', 1)->orderBy('id')->get();
        // a lesson time switched off later still shows the duties left on it, so they can be ended
        $periods = TeachingPeriod::query()->where('branch_id', $branchId)
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $duties->pluck('teaching_period_id')))
            ->orderBy('period_no')->get(['id', 'period_no', 'start_time', 'end_time', 'is_active']);

        return [
            'weekdays' => collect($this->calendar->weekdays())->map(fn ($label, $n) => ['n' => $n, 'label' => $label])->values(),
            'periods' => $periods,
            'items' => $duties->map(fn (ReserveDuty $d) => [
                'id' => $d->id, 'weekday' => $d->weekday, 'period_id' => (int) $d->teaching_period_id,
                'teacher' => ['id' => $d->teacher->id, 'full_name' => $d->teacher->full_name],
            ]),
            'can_manage' => $user->hasPermission('teachers.timetable.manage') && ! $year->is_locked,
        ];
    }

    public function addReserve(int $branchId, int $teacherId, int $weekday, int $periodId, User $user): ReserveDuty
    {
        return $this->write(function () use ($branchId, $teacherId, $weekday, $periodId, $user) {
            $year = TeacherAccess::writableYear();
            $teacher = Teacher::query()->findOrFail($teacherId);
            $period = TeachingPeriod::query()->where('branch_id', $branchId)->findOrFail($periodId);
            if (! Teacher::query()->workingIn($branchId)->whereKey($teacher->id)->exists()) {
                throw TeachersException::refuse('المعلم لا يعمل في هذا الفرع.', 'not_in_branch');
            }
            if (! $period->is_active) {
                throw TeachersException::refuse('هذه الحصة موقوفة في أوقات الحصص.', 'period_inactive');
            }
            if (! isset($this->calendar->weekdays()[$weekday])) {
                throw TeachersException::refuse('هذا اليوم ليس من أيام الدراسة.', 'weekend');
            }
            // every branch of the teacher: the times decide, not the period numbers
            $busy = TimetableEntry::withoutGlobalScopes()->with(['period' => fn ($q) => $q->withoutGlobalScopes()])
                ->where('teacher_id', $teacher->id)->where('academic_year_id', $year->id)->where('weekday', $weekday)->where('active_slot', 1)->get()
                ->contains(fn (TimetableEntry $e) => self::overlaps($e->period, $period));
            if ($busy) {
                throw TeachersException::refuse('للمعلم حصة في هذا الوقت، فلا يُضاف إلى الاحتياط.', 'teacher_busy');
            }
            $key = ['academic_year_id' => $year->id, 'teacher_id' => $teacher->id, 'weekday' => $weekday, 'teaching_period_id' => $period->id, 'active_slot' => 1];
            if (ReserveDuty::query()->where($key)->exists()) {
                throw TeachersException::conflict('المعلم مضاف إلى احتياط هذه الحصة من قبل.');
            }
            // the unique key holds the branch's own period id, so another branch's duty at the same hour passes it
            $reserved = ReserveDuty::withoutGlobalScopes()->with(['period' => fn ($q) => $q->withoutGlobalScopes()])
                ->where('teacher_id', $teacher->id)->where('academic_year_id', $year->id)->where('weekday', $weekday)->where('active_slot', 1)->get()
                ->contains(fn (ReserveDuty $d) => self::overlaps($d->period, $period));
            if ($reserved) {
                throw TeachersException::refuse('المعلم في الاحتياط في وقت يتداخل مع هذه الحصة.', 'teacher_busy');
            }

            $duty = ReserveDuty::create($key + ['branch_id' => $branchId, 'started_on' => now()->toDateString(), 'created_by' => $user->id]);
            $this->record('RESERVE_DUTY_CHANGED', 'teacher_reserve_duty', $duty->id, null, $key + ['branch_id' => $branchId], $branchId, 'إضافة معلم إلى جدول الاحتياط');

            return $duty;
        });
    }

    public function endReserve(int $id, User $user): void
    {
        $this->write(function () use ($id) {
            $duty = ReserveDuty::query()->lockForUpdate()->findOrFail($id);
            if ($duty->active_slot === null) {
                throw TeachersException::conflict('أُنهي هذا الاحتياط من قبل.');
            }
            TeacherAccess::writableYear($duty->academic_year_id);
            $lastDay = $this->postings->lastLessonDay((int) $duty->teacher_id, (int) $duty->branch_id);
            $duty->update(['active_slot' => null, 'ended_on' => $lastDay]);
            $this->record('RESERVE_DUTY_CHANGED', 'teacher_reserve_duty', $duty->id, ['active_slot' => 1], ['active_slot' => null, 'ended_on' => $lastDay],
                (int) $duty->branch_id, 'إنهاء احتياط أسبوعي');
        });
    }

    /** @return array<string, mixed> */
    public function attendanceDay(int $branchId, string $date): array
    {
        $why = null;
        try {
            $this->assertOpen($date);
        } catch (TeachersException $e) {
            $why = $e->getMessage();
        }
        $records = TeacherAttendance::query()->where('branch_id', $branchId)->whereDate('record_date', $date)->get()->keyBy('teacher_id');
        $lessons = $this->lessons($branchId, $this->yearOf($date), $date)->get(['teacher_id'])->countBy('teacher_id');
        $items = $this->roster($branchId, $date)->map(function (Teacher $t) use ($records, $lessons) {
            $record = $records->get($t->id);

            return [
                'teacher' => ['id' => $t->id, 'full_name' => $t->full_name, 'file_number' => $t->file_number],
                'lessons' => $lessons->get($t->id, 0),
                'status' => $record?->status,
                'status_label' => $record ? config('teachers.attendance_statuses.' . $record->status) : null,
                'late_minutes' => $record?->late_minutes ?? 0,
                'notes' => $record?->notes,
            ];
        });
        $counts = $items->pluck('status')->filter()->countBy();

        return [
            'date' => $date,
            'recordable' => $why === null,
            'why' => $why,
            'items' => $items->values(),
            'summary' => ['total' => $items->count(), 'unrecorded' => $items->whereNull('status')->count()]
                + array_merge(array_fill_keys(array_keys(config('teachers.attendance_statuses')), 0), $counts->all()),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items  validated rows: teacher_id, status, late_minutes, notes
     * @return int how many rows were added or changed
     */
    public function saveAttendance(int $branchId, string $date, array $items, User $user): int
    {
        return $this->write(function () use ($branchId, $date, $items, $user) {
            $year = $this->assertOpen($date);
            $roster = $this->roster($branchId, $date)->keyBy('id');
            $records = TeacherAttendance::query()->where('branch_id', $branchId)->whereDate('record_date', $date)->get()->keyBy('teacher_id');
            $covered = TeacherSubstitution::query()->where('branch_id', $branchId)->whereDate('record_date', $date)->where('active_slot', 1)
                ->pluck('absent_teacher_id')->flip();
            // every branch: a shared teacher cannot be away here while covering a lesson elsewhere
            $covering = TeacherSubstitution::withoutGlobalScopes()->whereDate('record_date', $date)->where('active_slot', 1)
                ->whereIn('status', ['ASSIGNED', 'DONE'])->pluck('substitute_teacher_id')->flip();
            $old = $new = [];

            foreach ($items as $item) {
                $id = (int) $item['teacher_id'];
                $teacher = $roster->get($id);
                if (! $teacher) {
                    Teacher::query()->findOrFail($id);
                    throw TeachersException::refuse('المعلم لا يعمل في هذا الفرع في هذا التاريخ.', 'not_in_branch');
                }
                $values = [
                    'status' => $item['status'],
                    'late_minutes' => $item['status'] === 'LATE' ? (int) ($item['late_minutes'] ?? 0) : 0,
                    'notes' => $item['notes'] ?? null,
                ];
                if ($covered->has($id) && ! in_array($values['status'], config('teachers.away_statuses'), true)) {
                    throw TeachersException::refuse("للمعلم {$teacher->full_name} تكليف احتياط قائم في هذا اليوم. ألغ التكليف أولاً ثم غيّر حالته.", 'substitution_exists');
                }
                if ($covering->has($id) && in_array($values['status'], config('teachers.away_statuses'), true)) {
                    throw TeachersException::refuse("المعلم {$teacher->full_name} مكلف بحصة احتياط في هذا اليوم. ألغ التكليف أو سجّله «لم تُنفذ» ثم غيّر حالته.", 'substitution_exists');
                }
                $record = $records->get($id);
                $before = $record?->only(['status', 'late_minutes', 'notes']);
                if ($before === $values) {
                    continue;
                }
                if ($record) {
                    $record->update($values + ['updated_by' => $user->id]);
                } else {
                    TeacherAttendance::create($values + [
                        'branch_id' => $branchId, 'academic_year_id' => $year->id, 'teacher_id' => $id, 'record_date' => $date, 'recorded_by' => $user->id,
                    ]);
                }
                $old[$id] = $before;
                $new[$id] = $values;
            }

            if ($new !== []) {
                $this->record('TEACHER_ATTENDANCE_SAVED', 'teacher_attendance_day', $branchId . ':' . $date, $old, $new, $branchId, 'حضور المعلمين ليوم ' . $date);
            }

            return count($new);
        });
    }

    /** @return array<string, mixed> the teaching days of the month and every teacher's marks on them */
    public function attendanceMonth(int $branchId, string $month): array
    {
        $from = $month . '-01';
        $to = Carbon::parse($from)->endOfMonth()->toDateString();
        $year = $this->yearOf($from, $to);
        $dates = $this->calendar->workingDates($year, max($from, $year->start_date->toDateString()), min($to, $year->end_date->toDateString()));
        $records = TeacherAttendance::query()->where('branch_id', $branchId)->whereDate('record_date', '>=', $from)->whereDate('record_date', '<=', $to)
            ->get()->groupBy('teacher_id');
        $zero = array_fill_keys(array_keys(config('teachers.attendance_statuses')), 0);

        return [
            'days' => array_map(function (string $date) {
                $weekday = Carbon::parse($date)->dayOfWeek;

                return ['date' => $date, 'weekday' => $weekday, 'label' => config('teachers.weekdays.' . $weekday)];
            }, $dates),
            'rows' => $this->roster($branchId, $from, $to)->map(function (Teacher $t) use ($records, $dates, $zero) {
                $marks = $records->get($t->id, collect())->mapWithKeys(fn (TeacherAttendance $r) => [$r->record_date->toDateString() => $r->status])->only($dates);

                return [
                    'teacher' => ['id' => $t->id, 'full_name' => $t->full_name, 'file_number' => $t->file_number],
                    'marks' => (object) $marks->all(),
                    'totals' => array_merge($zero, $marks->countBy()->all()),
                ];
            })->values(),
        ];
    }

    /** @return array<string, mixed> the lessons of the teachers who are away that day, with their cover */
    public function substitutionDay(int $branchId, string $date): array
    {
        $away = TeacherAttendance::query()->where('branch_id', $branchId)->whereDate('record_date', $date)
            ->whereIn('status', config('teachers.away_statuses'))->pluck('status', 'teacher_id');
        $covers = TeacherSubstitution::query()->with('substitute:id,full_name')->where('branch_id', $branchId)->whereDate('record_date', $date)
            ->where('active_slot', 1)->get()->keyBy('timetable_entry_id');
        // a lesson already covered stays listed even when it was later ended with an earlier date (backdated end of service)
        $inForce = $this->lessons($branchId, $this->yearOf($date), $date)->select('id');
        $lessons = TimetableEntry::query()->where('branch_id', $branchId)->whereIn('teacher_id', $away->keys())
            ->where(fn (Builder $q) => $q->whereIn('id', $inForce)->orWhereIn('id', $covers->keys()))
            ->with(['period', 'teachingClass', 'assignment.course', 'teacher:id,full_name'])->get()
            ->sortBy(fn (TimetableEntry $e) => [$e->period->period_no, $e->teachingClass->name])
            ->map(function (TimetableEntry $e) use ($away, $covers) {
                $cover = $covers->get($e->id);

                return [
                    'entry_id' => $e->id,
                    'period' => ['id' => $e->period->id, 'no' => $e->period->period_no, 'start' => $e->period->start_time, 'end' => $e->period->end_time],
                    'class' => ['id' => $e->teachingClass->id, 'name' => $e->teachingClass->name],
                    'course' => ['id' => $e->assignment->course->id, 'name' => $e->assignment->course->name],
                    'absent_teacher' => ['id' => $e->teacher->id, 'full_name' => $e->teacher->full_name],
                    'absence_status' => $away[$e->teacher_id],
                    'absence_status_label' => config('teachers.attendance_statuses.' . $away[$e->teacher_id]),
                    'substitution' => $cover ? [
                        'id' => $cover->id, 'teacher' => ['id' => $cover->substitute->id, 'full_name' => $cover->substitute->full_name],
                        'status' => $cover->status, 'status_label' => config('teachers.substitution_statuses.' . $cover->status), 'notes' => $cover->notes,
                    ] : null,
                ];
            })->values();
        $covered = $lessons->whereNotNull('substitution')->count();

        return ['lessons' => $lessons, 'summary' => ['total' => $lessons->count(), 'covered' => $covered, 'uncovered' => $lessons->count() - $covered]];
    }

    /** @return Collection<int, array<string, mixed>> who may cover the lesson, best first */
    public function candidates(int $entryId, string $date): Collection
    {
        $this->assertOpen($date);
        $entry = $this->lessonNeedingCover($entryId, $date);
        $onReserve = ReserveDuty::query()->where('branch_id', $entry->branch_id)->where('academic_year_id', $entry->academic_year_id)
            ->where('weekday', $entry->weekday)->where('teaching_period_id', $entry->teaching_period_id)->whereDate('started_on', '<=', $date)
            ->where(fn ($q) => $q->whereNull('ended_on')->orWhereDate('ended_on', '>=', $date))->pluck('teacher_id')->flip();
        $pool = $this->pool($entry, $date)->whereNull('why');
        $month = Carbon::parse($date);
        $covers = TeacherSubstitution::withoutGlobalScopes()->whereIn('substitute_teacher_id', $pool->keys())->where('active_slot', 1)
            ->whereDate('record_date', '>=', $month->copy()->startOfMonth()->toDateString())
            ->whereDate('record_date', '<=', $month->copy()->endOfMonth()->toDateString())
            ->pluck('substitute_teacher_id')->countBy();
        $course = $entry->assignment->course->name;

        return $pool->map(function (array $row, int $id) use ($onReserve, $covers, $course) {
            $speciality = trim((string) $row['teacher']->specialization);

            return [
                'id' => $id,
                'full_name' => $row['teacher']->full_name,
                'on_reserve' => $onReserve->has($id),
                'today_lessons' => $row['today'],
                'week_lessons' => $row['week'],
                'month_substitutions' => $covers->get($id, 0),
                'specialization_match' => $speciality !== '' && (str_contains($course, $speciality) || str_contains($speciality, $course)),
            ];
        })->sortBy([['on_reserve', 'desc'], ['month_substitutions', 'asc'], ['today_lessons', 'asc'], ['full_name', 'asc']])->values();
    }

    public function assign(int $entryId, string $date, int $teacherId, ?string $notes, User $user): TeacherSubstitution
    {
        return $this->write(function () use ($entryId, $date, $teacherId, $notes, $user) {
            $this->assertOpen($date);
            $entry = $this->lessonNeedingCover($entryId, $date);
            // one assignment at a time per substitute: two lessons of different period numbers may still overlap in time
            Teacher::withoutGlobalScopes()->whereKey($teacherId)->lockForUpdate()->value('id');
            if (TeacherSubstitution::query()->where('timetable_entry_id', $entry->id)->whereDate('record_date', $date)->where('active_slot', 1)->exists()) {
                throw TeachersException::conflict('كُلف معلم بهذه الحصة من قبل. حدّث الصفحة.');
            }
            $row = $this->pool($entry, $date)->get($teacherId);
            if (! $row) {
                Teacher::query()->findOrFail($teacherId);
                throw $teacherId === (int) $entry->teacher_id
                    ? TeachersException::refuse('لا يُكلف المعلم الغائب بحصته.', 'substitute_away')
                    : TeachersException::refuse('المعلم لا يعمل في هذا الفرع في هذا التاريخ.', 'not_in_branch');
            }
            if ($row['why'] === 'away') {
                throw TeachersException::refuse('المعلم مسجل غائباً في هذا اليوم.', 'substitute_away');
            }
            if ($row['why'] === 'busy') {
                throw TeachersException::refuse('للمعلم حصة أو تكليف آخر في الوقت نفسه.', 'substitute_busy');
            }

            $values = [
                'branch_id' => $entry->branch_id, 'academic_year_id' => $entry->academic_year_id, 'record_date' => $date,
                'timetable_entry_id' => $entry->id, 'teaching_period_id' => $entry->teaching_period_id,
                'absent_teacher_id' => $entry->teacher_id, 'substitute_teacher_id' => $teacherId, 'status' => 'ASSIGNED', 'notes' => $notes,
            ];
            $substitution = TeacherSubstitution::create($values + ['active_slot' => 1, 'created_by' => $user->id]);
            $this->record('TEACHER_SUBSTITUTION_SAVED', 'teacher_substitution', $substitution->id, null, $values, (int) $entry->branch_id, 'تكليف معلم بديل');

            return $substitution;
        });
    }

    /** @param array{status: string, notes?: ?string} $values */
    public function updateSubstitution(int $id, array $values, User $user): void
    {
        $this->write(function () use ($id, $values, $user) {
            $row = TeacherSubstitution::query()->lockForUpdate()->findOrFail($id);
            TeacherAccess::writableYear($row->academic_year_id);
            if ($row->status === 'CANCELLED') {
                throw TeachersException::conflict('التكليف ملغى ولا يقبل التعديل.');
            }
            if (in_array($values['status'], ['ASSIGNED', 'DONE'], true) && TeacherAttendance::withoutGlobalScopes()->where('teacher_id', $row->substitute_teacher_id)
                ->whereDate('record_date', $row->record_date)->whereIn('status', config('teachers.away_statuses'))->exists()) {
                throw TeachersException::refuse('المعلم البديل مسجل غائباً في هذا اليوم.', 'substitute_away');
            }
            $old = $row->only(array_keys($values));
            $row->update($values + ['updated_by' => $user->id] + ($values['status'] === 'CANCELLED' ? ['active_slot' => null] : []));
            $this->record('TEACHER_SUBSTITUTION_SAVED', 'teacher_substitution', $row->id, $old, $values, (int) $row->branch_id, 'تعديل تكليف معلم بديل');
        });
    }

    /** Refuses a date of a closed year, a future day, a day outside the year or a holiday. */
    private function assertOpen(string $date): AcademicYear
    {
        $year = TeacherAccess::writableYear($this->yearOf($date)->id);
        $this->calendar->assertRecordable($year, $date);

        return $year;
    }

    /** The year the dates fall in (the current one first), else the current year. */
    private function yearOf(string $from, ?string $to = null): AcademicYear
    {
        return AcademicYear::query()->whereDate('start_date', '<=', $to ?? $from)->whereDate('end_date', '>=', $from)
            ->orderByDesc('is_current')->first() ?? TeacherAccess::year();
    }

    /** Teachers who worked in the branch on a day of the range, by name. @return Collection<int, Teacher> */
    private function roster(int $branchId, string $from, ?string $to = null): Collection
    {
        // read without the teacher scope: a past day of this branch keeps the teachers who have since left it
        $ids = TeacherPosting::withoutGlobalScopes()->where('branch_id', $branchId)->whereDate('start_date', '<=', $to ?? $from)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $from))->select('teacher_id');

        return Teacher::withoutGlobalScopes()->whereIn('id', $ids)->orderBy('full_name')->orderBy('id')->get(['id', 'full_name', 'file_number', 'specialization']);
    }

    private function lessons(int $branchId, AcademicYear $year, string $date): Builder
    {
        return TimetableEntry::query()->where('branch_id', $branchId)->where('academic_year_id', $year->id)->onDate($date);
    }

    /** A lesson of the branch in force that day whose teacher is recorded away. */
    private function lessonNeedingCover(int $entryId, string $date): TimetableEntry
    {
        $entry = TimetableEntry::query()->with(['period', 'assignment.course'])->findOrFail($entryId);
        if ((int) $entry->academic_year_id !== (int) $this->yearOf($date)->id || ! TimetableEntry::query()->whereKey($entry->id)->onDate($date)->exists()) {
            throw TeachersException::refuse('الحصة ليست في جدول هذا اليوم.', 'not_scheduled');
        }
        $away = TeacherAttendance::query()->where('branch_id', $entry->branch_id)->where('teacher_id', $entry->teacher_id)
            ->whereDate('record_date', $date)->whereIn('status', config('teachers.away_statuses'))->exists();
        if (! $away) {
            throw TeachersException::refuse('معلم الحصة غير مسجل غائباً. سجّل حضوره أولاً.', 'teacher_present');
        }

        return $entry;
    }

    /**
     * Every teacher of the lesson's branch except its own, keyed by id, with why they cannot cover it (null = free). Absence, lessons and
     * other cover are read in all branches: the same person cannot be in two places.
     *
     * @return Collection<int, array{teacher: Teacher, why: ?string, today: int, week: int}>
     */
    private function pool(TimetableEntry $entry, string $date): Collection
    {
        $roster = $this->roster((int) $entry->branch_id, $date)->where('id', '!=', $entry->teacher_id)->keyBy('id');
        $anyBranch = ['period' => fn ($q) => $q->withoutGlobalScopes()];
        $away = TeacherAttendance::withoutGlobalScopes()->whereIn('teacher_id', $roster->keys())->whereDate('record_date', $date)
            ->whereIn('status', config('teachers.away_statuses'))->pluck('teacher_id')->flip();
        $lessons = TimetableEntry::withoutGlobalScopes()->with($anyBranch)->whereIn('teacher_id', $roster->keys())
            ->where('academic_year_id', $entry->academic_year_id)->whereDate('valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $date))->get()->groupBy('teacher_id');
        $covers = TeacherSubstitution::withoutGlobalScopes()->with($anyBranch)->whereIn('substitute_teacher_id', $roster->keys())
            ->where('active_slot', 1)->whereDate('record_date', $date)->get()->groupBy('substitute_teacher_id');

        return $roster->map(function (Teacher $t) use ($entry, $away, $lessons, $covers) {
            $week = $lessons->get($t->id, collect());
            $today = $week->where('weekday', $entry->weekday);
            $busy = $today->concat($covers->get($t->id, collect()))->contains(fn ($other) => self::overlaps($other->period, $entry->period));

            return ['teacher' => $t, 'why' => $away->has($t->id) ? 'away' : ($busy ? 'busy' : null), 'today' => $today->count(), 'week' => $week->count()];
        });
    }

    private static function overlaps(TeachingPeriod $a, TeachingPeriod $b): bool
    {
        return $a->start_time < $b->end_time && $b->start_time < $a->end_time;
    }

    /** A transaction in which losing a race on a unique index reads as a conflict, not a fault. */
    private function write(Closure $work): mixed
    {
        try {
            return DB::transaction($work);
        } catch (UniqueConstraintViolationException) {
            throw TeachersException::conflict('سجل مستخدم آخر هذه البيانات قبلك. حدّث الصفحة ثم أعد المحاولة.');
        }
    }

    private function record(string $event, string $entity, int|string $id, ?array $old, array $new, int $branchId, string $description): void
    {
        $this->audit->record(new AuditRecord(eventType: $event, entityType: $entity, entityId: $id, old: $old, new: $new, branchId: $branchId, description: $description));
    }
}
