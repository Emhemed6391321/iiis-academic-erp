<?php

namespace App\Services\Teachers;

use App\Exceptions\Teachers\TeachersException;
use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\Teachers\ReserveDuty;
use App\Models\Teachers\Teacher;
use App\Models\Teachers\TeacherSubstitution;
use App\Models\Teachers\TeachingAssignment;
use App\Models\Teachers\TeachingClass;
use App\Models\Teachers\TeachingPeriod;
use App\Models\Teachers\TimetableEntry;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lesson times, classes, assignments and the weekly timetable. The caller looks records up through the scoped models first; the
 * cross-branch reads here (a teacher's lessons elsewhere) drop the scopes on purpose.
 */
class TimetableService
{
    public function __construct(
        private readonly AuditLedger $audit,
        private readonly TeacherPostingService $postings,
        private readonly TeachingCalendar $calendar,
    ) {}

    // ---- lesson times -------------------------------------------------------------------------------------------------

    public function periods(int $branchId): array
    {
        return TeachingPeriod::query()->where('branch_id', $branchId)->orderBy('period_no')->get()
            ->map(fn (TeachingPeriod $p) => $p->only(['id', 'period_no', 'start_time', 'end_time', 'is_active']))->all();
    }

    /** The whole list of the branch: a number left out becomes inactive. */
    public function savePeriods(User $user, int $branchId, array $items): void
    {
        $items = collect($items)->map(fn (array $i) => [
            'period_no' => (int) $i['period_no'], 'start_time' => $i['start_time'], 'end_time' => $i['end_time'], 'is_active' => (bool) $i['is_active'],
        ])->sortBy('period_no')->values();

        $previous = null;
        foreach ($items as $item) {
            if ($item['end_time'] <= $item['start_time']) {
                throw TeachersException::refuse("الحصة {$item['period_no']}: وقت النهاية يجب أن يكون بعد وقت البداية.");
            }
            if ($item['is_active']) {
                if ($previous && $item['start_time'] < $previous['end_time']) {
                    throw TeachersException::refuse("الحصة {$item['period_no']} تبدأ قبل نهاية الحصة {$previous['period_no']}. رتّب الأوقات دون تداخل.");
                }
                $previous = $item;
            }
        }

        $this->write(function () use ($user, $branchId, $items) {
            $old = $this->periods($branchId);
            $existing = TeachingPeriod::query()->where('branch_id', $branchId)->get()->keyBy('period_no');
            $used = $this->running()->where('branch_id', $branchId)->pluck('teaching_period_id')->flip();
            $reserved = $this->running(ReserveDuty::class)->where('branch_id', $branchId)->pluck('teaching_period_id')->flip();
            $moved = collect();
            foreach ($existing as $no => $period) {
                $item = $items->firstWhere('period_no', $no);
                if ($period->is_active && ! ($item['is_active'] ?? false) && $used->has($period->id)) {
                    throw TeachersException::refuse("الحصة {$no} فيها حصص قائمة في الجدول. أنهِ هذه الحصص قبل إيقافها.", 'period_in_use');
                }
                if ($period->is_active && ! ($item['is_active'] ?? false) && $reserved->has($period->id)) {
                    throw TeachersException::refuse("الحصة {$no} فيها معلمون في الاحتياط. أنهِ احتياطهم قبل إيقافها.", 'period_in_use');
                }
                if ($item && ($used->has($period->id) || $reserved->has($period->id)) && ($period->start_time !== $item['start_time'] || $period->end_time !== $item['end_time'])) {
                    $moved->put($period->id, $item);
                }
            }
            $this->assertNewTimesFree($branchId, $moved);

            foreach ($items as $item) {
                $period = $existing->get($item['period_no']);
                $period ? $period->update($item) : TeachingPeriod::create(['branch_id' => $branchId] + $item);
            }
            $existing->filter(fn (TeachingPeriod $p) => ! $items->contains('period_no', $p->period_no))->each->update(['is_active' => false]);

            $this->log($user, 'TEACHING_PERIODS_CHANGED', 'branch', $branchId, $branchId, ['periods' => $old], ['periods' => $this->periods($branchId)]);
        });
    }

    /** @param Collection<int, array> $moved new times keyed by period id */
    private function assertNewTimesFree(int $branchId, Collection $moved): void
    {
        $mine = $this->running()->where('branch_id', $branchId)->whereIn('teaching_period_id', $moved->keys())->get()->toBase()
            ->concat($this->running(ReserveDuty::class)->where('branch_id', $branchId)->whereIn('teaching_period_id', $moved->keys())->get());
        $others = fn (string $model) => $this->running($model)->where('branch_id', '!=', $branchId)->whereIn('teacher_id', $mine->pluck('teacher_id')->unique())
            ->with(['teacher', 'period' => fn ($q) => $q->withoutGlobalScopes()])->get();
        $elsewhere = $others(TimetableEntry::class)->toBase()->concat($others(ReserveDuty::class));

        $names = [];
        foreach ($mine as $lesson) {
            $time = $moved[$lesson->teaching_period_id];
            foreach ($elsewhere->where('teacher_id', $lesson->teacher_id)->where('weekday', $lesson->weekday)->where('academic_year_id', $lesson->academic_year_id) as $other) {
                if ($time['start_time'] < $other->period->end_time && $other->period->start_time < $time['end_time']) {
                    $names[$other->teacher_id] = $other->teacher->full_name;
                }
            }
        }
        if ($names) {
            throw TeachersException::refuse('الأوقات الجديدة تتداخل مع حصة أو احتياط في فرع آخر للمعلم: ' . implode('، ', $names) . '.', 'schedule_conflict');
        }
    }

    // ---- classes ------------------------------------------------------------------------------------------------------

    public function classes(int $branchId, int $yearId): array
    {
        $classes = TeachingClass::query()->where('branch_id', $branchId)->where('academic_year_id', $yearId)
            ->with(['studyYear', 'department'])->orderBy('name')->get()->sortBy(fn (TeachingClass $c) => $c->studyYear?->level_order)->values();
        $ids = $classes->modelKeys();
        $assigned = TeachingAssignment::query()->whereIn('teaching_class_id', $ids)->where('active_slot', 1)
            ->selectRaw('teaching_class_id, sum(weekly_periods) as total')->groupBy('teaching_class_id')->pluck('total', 'teaching_class_id');
        $scheduled = TimetableEntry::query()->whereIn('teaching_class_id', $ids)->where('active_slot', 1)
            ->selectRaw('teaching_class_id, count(*) as total')->groupBy('teaching_class_id')->pluck('total', 'teaching_class_id');

        return $classes->map(fn (TeachingClass $c) => [
            'id' => $c->id, 'name' => $c->name, 'study_year_id' => (int) $c->study_year_id, 'study_year' => $c->studyYear?->name,
            'department_id' => $c->department_id === null ? null : (int) $c->department_id, 'department' => $c->department?->name,
            'gender_type' => $c->gender_type, 'gender_type_label' => config('teachers.class_genders')[$c->gender_type] ?? $c->gender_type,
            'room' => $c->room, 'is_active' => $c->is_active,
            'assigned_periods' => (int) ($assigned[$c->id] ?? 0), 'scheduled' => (int) ($scheduled[$c->id] ?? 0),
        ])->all();
    }

    /** A new class of $branchId when $class is null; an existing one keeps its branch and year. */
    public function saveClass(User $user, ?TeachingClass $class, array $data, ?int $branchId = null): TeachingClass
    {
        $year = TeacherAccess::writableYear($class ? $class->academic_year_id : ($data['year_id'] ?? null));
        $branchId = $class ? (int) $class->branch_id : $branchId;
        $values = [
            'name' => trim($data['name']), 'study_year_id' => (int) $data['study_year_id'],
            'department_id' => isset($data['department_id']) ? (int) $data['department_id'] : null,
            'gender_type' => $data['gender_type'], 'room' => $data['room'] ?? null,
            'is_active' => (bool) ($data['is_active'] ?? $class?->is_active ?? true),
        ];

        return $this->write(function () use ($user, $class, $values, $year, $branchId) {
            $taken = TeachingClass::query()->where('branch_id', $branchId)->where('academic_year_id', $year->id)
                ->where('study_year_id', $values['study_year_id'])->where('name', $values['name'])
                ->when($class, fn ($q) => $q->whereKeyNot($class->id))->exists();
            if ($taken) {
                throw TeachersException::conflict('يوجد فصل بهذا الاسم في السنة الدراسية نفسها.');
            }

            $old = null;
            if ($class) {
                $moves = (int) $class->study_year_id !== $values['study_year_id'] || (int) $class->department_id !== (int) $values['department_id'];
                if ($moves && TeachingAssignment::query()->where('teaching_class_id', $class->id)->exists()) {
                    throw TeachersException::refuse('لا تتغير السنة الدراسية أو الشعبة لفصل أُسندت إليه مقررات. أضف فصلاً جديداً.', 'class_in_use');
                }
                if (! $values['is_active'] && TimetableEntry::query()->where('teaching_class_id', $class->id)->where('active_slot', 1)->exists()) {
                    throw TeachersException::refuse('في الفصل حصص قائمة. أنهِ حصصه قبل إيقافه.', 'class_has_lessons');
                }
                $old = $class->only(array_keys($values));
                $class->update($values);
            } else {
                $class = TeachingClass::create($values + ['branch_id' => $branchId, 'academic_year_id' => $year->id, 'created_by' => $user->id]);
            }
            $this->log($user, 'TEACHING_CLASS_SAVED', 'teaching_class', $class->id, $branchId, $old, $values);

            return $class;
        });
    }

    // ---- assignments --------------------------------------------------------------------------------------------------

    /** Courses of the class's academic year, study year and department (a class without a department takes any). */
    public function courses(TeachingClass $class): Collection
    {
        return Course::query()->forAcademicYear((int) $class->academic_year_id)->where('study_year_id', $class->study_year_id)
            ->when($class->department_id, fn ($q) => $q->where('department_id', $class->department_id))
            ->where('is_active', true)->orderBy('name')->get(['id', 'name', 'code', 'weekly_hours']);
    }

    public function assignments(?int $branchId, int $yearId, ?int $classId = null, ?int $teacherId = null): array
    {
        return TeachingAssignment::query()->where('academic_year_id', $yearId)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($classId, fn ($q) => $q->where('teaching_class_id', $classId))
            ->when($teacherId, fn ($q) => $q->where('teacher_id', $teacherId))
            ->with(['teachingClass', 'course', 'teacher'])->withCount('openEntries')
            ->orderByRaw('case when active_slot is null then 1 else 0 end')->orderBy('teaching_class_id')->orderBy('id')->get()
            ->map(fn (TeachingAssignment $a) => [
                'id' => $a->id, 'class' => $a->teachingClass?->name, 'teaching_class_id' => (int) $a->teaching_class_id,
                'course' => $a->course->only(['id', 'name', 'code', 'weekly_hours']),
                'teacher' => $a->teacher->only(['id', 'full_name']),
                'weekly_periods' => $a->weekly_periods, 'scheduled' => (int) $a->open_entries_count,
                'started_on' => $a->started_on->toDateString(), 'ended_on' => $a->ended_on?->toDateString(), 'active' => $a->active_slot === 1,
            ])->all();
    }

    public function assign(User $user, TeachingClass $class, int $courseId, int $teacherId, int $weekly): TeachingAssignment
    {
        $teacher = $this->workingTeacher($teacherId, (int) $class->branch_id);
        TeacherAccess::writableYear($class->academic_year_id);
        if (! $class->is_active) {
            throw TeachersException::refuse('الفصل موقوف. فعّله قبل إسناد مقرر إليه.', 'class_inactive');
        }
        if (! $this->courses($class)->contains('id', $courseId)) {
            throw TeachersException::refuse('المقرر ليس من مقررات هذا الفصل في هذا العام.', 'course_mismatch');
        }

        return $this->write(function () use ($user, $class, $courseId, $teacher, $weekly) {
            $this->assertNotAssigned($class->id, $courseId, $teacher->id);
            $assignment = TeachingAssignment::create([
                'branch_id' => $class->branch_id, 'academic_year_id' => $class->academic_year_id, 'teacher_id' => $teacher->id,
                'teaching_class_id' => $class->id, 'course_id' => $courseId, 'weekly_periods' => $weekly,
                'started_on' => now()->toDateString(), 'created_by' => $user->id,
            ]);
            $this->log($user, 'TEACHING_ASSIGNMENT_SAVED', 'teaching_assignment', $assignment->id, (int) $class->branch_id, null,
                ['teaching_class_id' => $class->id, 'course_id' => $courseId, 'teacher_id' => $teacher->id, 'weekly_periods' => $weekly]);

            return $assignment;
        });
    }

    public function setWeekly(User $user, TeachingAssignment $assignment, int $weekly): void
    {
        TeacherAccess::writableYear($assignment->academic_year_id);
        $this->write(function () use ($user, $assignment, $weekly) {
            $assignment = $this->openAssignment($assignment);
            $scheduled = $assignment->openEntries()->count();
            if ($weekly < $scheduled) {
                throw TeachersException::refuse("في الجدول {$scheduled} من الحصص لهذا الإسناد. أنهِ الزائد منها قبل تقليل العدد.", 'below_scheduled');
            }
            $old = ['weekly_periods' => $assignment->weekly_periods];
            $assignment->update(['weekly_periods' => $weekly]);
            $this->log($user, 'TEACHING_ASSIGNMENT_SAVED', 'teaching_assignment', $assignment->id, (int) $assignment->branch_id, $old, ['weekly_periods' => $weekly]);
        });
    }

    public function endAssignment(User $user, TeachingAssignment $assignment, string $reason): void
    {
        TeacherAccess::writableYear($assignment->academic_year_id);
        $this->write(function () use ($user, $assignment, $reason) {
            $assignment = $this->openAssignment($assignment);
            $lessons = $this->close($user, $assignment, $reason);
            $this->log($user, 'TEACHING_ASSIGNMENT_ENDED', 'teaching_assignment', $assignment->id, (int) $assignment->branch_id,
                ['teacher_id' => (int) $assignment->teacher_id], ['ended_lessons' => $lessons->count()], $reason);
        });
    }

    /** A new assignment for the new teacher with the same weekly lessons; nothing changes if any of them clashes. */
    public function replace(User $user, TeachingAssignment $assignment, int $teacherId, string $reason): TeachingAssignment
    {
        $teacher = $this->workingTeacher($teacherId, (int) $assignment->branch_id);
        TeacherAccess::writableYear($assignment->academic_year_id);

        return $this->write(function () use ($user, $assignment, $teacher, $reason) {
            $assignment = $this->openAssignment($assignment);
            if ((int) $assignment->teacher_id === (int) $teacher->id) {
                throw TeachersException::refuse('اختر معلماً غير المعلم الحالي.', 'same_teacher');
            }
            $this->assertNotAssigned((int) $assignment->teaching_class_id, (int) $assignment->course_id, $teacher->id);

            $theirs = $this->lessonsOf([$teacher->id], (int) $assignment->academic_year_id);
            $clashes = [];
            foreach ($assignment->openEntries()->with('period')->orderBy('weekday')->get() as $entry) {
                $clash = $this->clash($theirs, $teacher, $entry->weekday, $entry->period, (int) $assignment->branch_id);
                if ($clash !== null) {
                    $clashes[] = config('teachers.weekdays')[$entry->weekday] . '، الحصة ' . $entry->period->period_no . ': ' . $clash;
                }
            }
            if ($clashes) {
                throw TeachersException::refuse('لا يمكن الاستبدال. ' . implode(' ', $clashes), 'schedule_conflict', ['conflicts' => $clashes]);
            }

            $lessons = $this->close($user, $assignment, $reason);
            $new = TeachingAssignment::create([
                'branch_id' => $assignment->branch_id, 'academic_year_id' => $assignment->academic_year_id, 'teacher_id' => $teacher->id,
                'teaching_class_id' => $assignment->teaching_class_id, 'course_id' => $assignment->course_id,
                'weekly_periods' => $assignment->weekly_periods, 'started_on' => now()->toDateString(), 'created_by' => $user->id,
            ]);
            foreach ($lessons as $lesson) {
                $this->open($user, $new, $lesson->weekday, (int) $lesson->teaching_period_id);
            }
            $this->log($user, 'TEACHING_ASSIGNMENT_REPLACED', 'teaching_assignment', $assignment->id, (int) $assignment->branch_id,
                ['teacher_id' => (int) $assignment->teacher_id], ['teacher_id' => $teacher->id, 'assignment_id' => $new->id, 'moved_lessons' => $lessons->count()], $reason);

            return $new;
        });
    }

    // ---- timetable ----------------------------------------------------------------------------------------------------

    public function add(User $user, TeachingAssignment $assignment, int $weekday, int $periodId): TimetableEntry
    {
        $period = $this->activePeriod((int) $assignment->branch_id, $periodId);
        $this->assertTeachingDay($weekday);
        TeacherAccess::writableYear($assignment->academic_year_id);
        if (! $assignment->teachingClass->is_active) {
            throw TeachersException::refuse('الفصل موقوف ولا تُضاف إليه حصص.', 'class_inactive');
        }

        return $this->write(function () use ($user, $assignment, $weekday, $period) {
            $assignment = $this->openAssignment($assignment);
            if ($assignment->openEntries()->count() >= $assignment->weekly_periods) {
                throw TeachersException::refuse('استوفى المقرر حصصه الأسبوعية. زد العدد في الإسناد أو أنهِ حصة أخرى.', 'weekly_limit');
            }
            $teacher = $assignment->teacher;
            $clash = $this->classTaken((int) $assignment->teaching_class_id, $weekday, $period->id)
                ? 'للفصل حصة أخرى في هذا الوقت.'
                : $this->clash($this->lessonsOf([$teacher->id], (int) $assignment->academic_year_id), $teacher, $weekday, $period, (int) $assignment->branch_id);
            if ($clash !== null) {
                throw TeachersException::refuse($clash, 'schedule_conflict');
            }

            $entry = $this->open($user, $assignment, $weekday, $period->id);
            $this->log($user, 'TIMETABLE_CHANGED', 'timetable_entry', $entry->id, (int) $entry->branch_id, null,
                ['assignment_id' => $assignment->id, 'teacher_id' => $teacher->id, 'weekday' => $weekday, 'period_id' => $period->id, 'valid_from' => $entry->valid_from->toDateString()]);

            return $entry;
        });
    }

    public function end(User $user, TimetableEntry $entry): void
    {
        TeacherAccess::writableYear($entry->academic_year_id);
        $this->write(function () use ($user, $entry) {
            $entry = TimetableEntry::query()->lockForUpdate()->findOrFail($entry->id);
            if ($entry->active_slot === null) {
                throw TeachersException::conflict('هذه الحصة منتهية بالفعل.');
            }
            $lastDay = $this->postings->lastLessonDay((int) $entry->teacher_id, (int) $entry->branch_id);
            $entry->update(['active_slot' => null, 'valid_to' => $lastDay, 'ended_by' => $user->id]);
            $this->log($user, 'TIMETABLE_CHANGED', 'timetable_entry', $entry->id, (int) $entry->branch_id,
                ['teacher_id' => (int) $entry->teacher_id, 'weekday' => $entry->weekday, 'period_id' => (int) $entry->teaching_period_id], ['valid_to' => $lastDay]);
        });
    }

    /** The class's assignments for one empty cell: those that can be added first, the others with the reason. */
    public function slotOptions(TeachingClass $class, int $weekday, int $periodId): array
    {
        $period = $this->activePeriod((int) $class->branch_id, $periodId);
        $this->assertTeachingDay($weekday);
        $taken = $this->classTaken((int) $class->id, $weekday, $period->id);
        $assignments = TeachingAssignment::query()->where('teaching_class_id', $class->id)->where('active_slot', 1)
            ->with(['course', 'teacher'])->withCount('openEntries')->orderBy('id')->get();
        $lessons = $this->lessonsOf($assignments->pluck('teacher_id')->all(), (int) $class->academic_year_id);

        return $assignments->map(function (TeachingAssignment $a) use ($taken, $lessons, $weekday, $period, $class) {
            $remaining = max(0, $a->weekly_periods - $a->open_entries_count);
            $why = match (true) {
                $taken => 'للفصل حصة أخرى في هذا الوقت.',
                $remaining === 0 => 'استوفى المقرر حصصه الأسبوعية.',
                default => $this->clash($lessons, $a->teacher, $weekday, $period, (int) $class->branch_id),
            };

            return ['assignment_id' => $a->id, 'course' => $a->course->name, 'teacher' => $a->teacher->full_name, 'remaining' => $remaining, 'free' => $why === null, 'why' => $why];
        })->sortByDesc('free')->values()->all();
    }

    /**
     * The week of one class or one teacher (all branches), for the screen and the print.
     * No date = the running timetable, including a change that starts tomorrow; a date = what was in force that day.
     */
    public function week(User $user, string $view, int $id, mixed $branch, mixed $yearId, ?string $date): array
    {
        if ($view === 'class') {
            $class = TeachingClass::query()->with('academicYear')->findOrFail($id);
            $year = $class->academicYear;
            $branchId = (int) $class->branch_id;
            $entries = $this->lessons((int) $year->id, $date, fn (Builder $q) => $q->where('teaching_class_id', $class->id));
            $assignments = $this->assignments($branchId, (int) $year->id, $class->id);
        } else {
            $teacher = Teacher::query()->findOrFail($id);
            $year = TeacherAccess::year($yearId);
            $branchId = TeacherAccess::branchFilter($user, $branch);
            $entries = $this->lessons((int) $year->id, $date, fn (Builder $q) => $q->where('teacher_id', $teacher->id));
            $assignments = $this->assignments($branchId, (int) $year->id, null, $teacher->id);
        }

        return [
            'weekdays' => $this->weekdaysFor($entries),
            'periods' => $this->columns($branchId, $entries),
            'entries' => $entries->map(fn (TimetableEntry $e) => $this->row($e))->values()->all(),
            'assignments' => collect($assignments)->where('active', true)->map(fn (array $a) => [
                'id' => $a['id'], 'class' => $a['class'], 'course' => $a['course']['name'], 'teacher' => $a['teacher']['full_name'],
                'weekly_periods' => $a['weekly_periods'], 'scheduled' => $a['scheduled'], 'remaining' => max(0, $a['weekly_periods'] - $a['scheduled']),
            ])->values()->all(),
            'can_manage' => $user->hasPermission('teachers.timetable.manage') && ! $year->is_locked,
        ];
    }

    /** Every active class of the branch, for the print of the whole institute. */
    public function branchWeeks(int $branchId, AcademicYear $year, ?string $date): array
    {
        $classes = TeachingClass::query()->where('branch_id', $branchId)->where('academic_year_id', $year->id)->where('is_active', true)
            ->with('studyYear')->orderBy('name')->get()->sortBy(fn (TeachingClass $c) => $c->studyYear?->level_order)->values();
        $all = $this->lessons((int) $year->id, $date, fn (Builder $q) => $q->whereIn('teaching_class_id', $classes->modelKeys()))->groupBy('teaching_class_id');

        return $classes->map(function (TeachingClass $c) use ($all, $branchId) {
            $entries = $all->get($c->id, collect());

            return [
                'class' => $c,
                'weekdays' => $this->weekdaysFor($entries),
                'periods' => $this->columns($branchId, $entries),
                'entries' => $entries->map(fn (TimetableEntry $e) => $this->row($e))->values()->all(),
            ];
        })->all();
    }

    // ---- shared -------------------------------------------------------------------------------------------------------

    private function lessons(int $yearId, ?string $date, Closure $filter): Collection
    {
        $q = TimetableEntry::withoutGlobalScopes()->where('academic_year_id', $yearId);
        $filter($q);
        $date === null
            ? $q->where('active_slot', 1)
            : $q->whereDate('valid_from', '<=', $date)->where(fn (Builder $w) => $w->whereNull('valid_to')->orWhereDate('valid_to', '>=', $date));

        return $q->with([
            'teacher', 'branch',
            'teachingClass' => fn ($r) => $r->withoutGlobalScopes(),
            'assignment' => fn ($r) => $r->withoutGlobalScopes()->with('course'),
        ])->orderBy('weekday')->orderBy('id')->get();
    }

    private function row(TimetableEntry $e): array
    {
        return [
            'id' => $e->id, 'weekday' => $e->weekday, 'period_id' => (int) $e->teaching_period_id, 'assignment_id' => (int) $e->teaching_assignment_id,
            'class' => $e->teachingClass->name, 'course' => $e->assignment->course->name, 'teacher' => $e->teacher->full_name,
            'room' => $e->teachingClass->room, 'branch_id' => (int) $e->branch_id, 'branch_name' => $e->branch->name,
        ];
    }

    /** Teaching days, plus any day that still holds a lesson. */
    private function weekdaysFor(Collection $entries): array
    {
        $days = $this->calendar->weekdays() + array_intersect_key(config('teachers.weekdays'), $entries->pluck('weekday', 'weekday')->all());
        ksort($days);

        return array_map(fn (int $n, string $label) => ['n' => $n, 'label' => $label], array_keys($days), $days);
    }

    /** The branch's active lesson times, plus the times of the shown lessons (another branch's, or one switched off since). */
    private function columns(?int $branchId, Collection $entries): array
    {
        return TeachingPeriod::withoutGlobalScopes()
            ->where(fn (Builder $q) => $q->where(fn (Builder $own) => $own->where('branch_id', $branchId ?? -1)->where('is_active', true))
                ->orWhereIn('id', $entries->pluck('teaching_period_id')->unique()->values()))
            ->with('branch')->orderBy('start_time')->orderBy('period_no')->get()
            ->map(fn (TeachingPeriod $p) => $p->only(['id', 'period_no', 'start_time', 'end_time', 'is_active']) + ['branch_id' => (int) $p->branch_id, 'branch_name' => $p->branch->name])
            ->all();
    }

    /** Open lessons (or reserve duties) of the years still open. */
    private function running(string $model = TimetableEntry::class): Builder
    {
        return $model::withoutGlobalScopes()->where('active_slot', 1)
            ->whereIn('academic_year_id', AcademicYear::query()->where('is_locked', false)->select('id'));
    }

    /** What already takes these teachers' weekly hours in every branch: open lessons and open reserve duties. */
    private function lessonsOf(array $teacherIds, int $yearId): Collection
    {
        $open = fn (Builder $q) => $q->withoutGlobalScopes()->whereIn('teacher_id', $teacherIds)->where('academic_year_id', $yearId)->where('active_slot', 1)
            ->with(['branch', 'period' => fn ($r) => $r->withoutGlobalScopes()]);

        return $open(TimetableEntry::query())->with(['teachingClass' => fn ($q) => $q->withoutGlobalScopes()])->get()->toBase()
            ->concat($open(ReserveDuty::query())->get());
    }

    /** Why the teacher cannot take this time, or null. Another branch is named; its class and course are not. */
    private function clash(Collection $lessons, Teacher $teacher, int $weekday, TeachingPeriod $period, int $branchId): ?string
    {
        $other = $lessons->first(fn (TimetableEntry|ReserveDuty $e) => (int) $e->teacher_id === (int) $teacher->id && $e->weekday === $weekday
            && ((int) $e->teaching_period_id === (int) $period->id || ($period->start_time < $e->period->end_time && $e->period->start_time < $period->end_time)));
        if ($other === null) {
            return null;
        }
        if ($other instanceof ReserveDuty) {
            return (int) $other->branch_id === $branchId
                ? "المعلم {$teacher->full_name} في الاحتياط في هذا الوقت. أنهِ احتياطه أولاً."
                : "المعلم {$teacher->full_name} في الاحتياط في {$other->branch->name} من {$other->period->start_time} إلى {$other->period->end_time}، وهذا يتداخل مع وقت هذه الحصة.";
        }

        return (int) $other->branch_id === $branchId
            ? "المعلم {$teacher->full_name} لديه حصة في هذا الوقت في {$other->teachingClass->name}."
            : "المعلم {$teacher->full_name} لديه حصة في {$other->branch->name} من {$other->period->start_time} إلى {$other->period->end_time}، وهذا يتداخل مع وقت هذه الحصة.";
    }

    private function classTaken(int $classId, int $weekday, int $periodId): bool
    {
        return TimetableEntry::query()->where('teaching_class_id', $classId)->where('weekday', $weekday)
            ->where('teaching_period_id', $periodId)->where('active_slot', 1)->exists();
    }

    private function activePeriod(int $branchId, int $periodId): TeachingPeriod
    {
        return TeachingPeriod::query()->where('branch_id', $branchId)->where('is_active', true)->findOrFail($periodId);
    }

    private function assertTeachingDay(int $weekday): void
    {
        if (! isset($this->calendar->weekdays()[$weekday])) {
            throw TeachersException::refuse('هذا اليوم عطلة أسبوعية.', 'holiday');
        }
    }

    private function workingTeacher(int $teacherId, int $branchId): Teacher
    {
        $teacher = Teacher::query()->findOrFail($teacherId);
        if (! Teacher::query()->workingIn($branchId)->whereKey($teacher->id)->exists()) {
            throw TeachersException::refuse('المعلم لا يعمل في هذا الفرع أو خدمته منتهية.', 'teacher_not_available');
        }

        return $teacher;
    }

    private function assertNotAssigned(int $classId, int $courseId, int $teacherId): void
    {
        if (TeachingAssignment::query()->where('teaching_class_id', $classId)->where('course_id', $courseId)->where('teacher_id', $teacherId)->where('active_slot', 1)->exists()) {
            throw TeachersException::conflict('هذا المقرر مسند إلى المعلم في هذا الفصل بالفعل.');
        }
    }

    /** Re-read under lock so a second click cannot act on an ended assignment. */
    private function openAssignment(TeachingAssignment $assignment): TeachingAssignment
    {
        $assignment = TeachingAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
        if ($assignment->active_slot === null) {
            throw TeachersException::conflict('هذا الإسناد منتهٍ.');
        }

        return $assignment;
    }

    /** Ends the assignment and its lessons; returns the lessons that were running. */
    private function close(User $user, TeachingAssignment $assignment, string $reason): Collection
    {
        $lastDay = $this->postings->lastLessonDay((int) $assignment->teacher_id, (int) $assignment->branch_id);
        $lessons = $assignment->openEntries()->get();
        $lessons->each->update(['active_slot' => null, 'valid_to' => $lastDay, 'ended_by' => $user->id]);
        $assignment->update(['active_slot' => null, 'ended_on' => $lastDay, 'end_reason' => $reason]);

        return $lessons;
    }

    private function open(User $user, TeachingAssignment $assignment, int $weekday, int $periodId): TimetableEntry
    {
        // A row of this class slot closed today still counts today, so the new one starts tomorrow.
        $countsToday = TimetableEntry::query()->where('teaching_class_id', $assignment->teaching_class_id)->where('weekday', $weekday)
            ->where('teaching_period_id', $periodId)->whereNull('active_slot')->whereDate('valid_to', '>=', now()->toDateString())
            ->whereColumn('valid_to', '>=', 'valid_from')->exists()
            || $this->occupiedToday((int) $assignment->teacher_id, $weekday, $periodId);

        return TimetableEntry::create([
            'branch_id' => $assignment->branch_id, 'academic_year_id' => $assignment->academic_year_id, 'teaching_class_id' => $assignment->teaching_class_id,
            'teaching_assignment_id' => $assignment->id, 'teacher_id' => $assignment->teacher_id, 'weekday' => $weekday, 'teaching_period_id' => $periodId,
            'valid_from' => ($countsToday ? now()->addDay() : now())->toDateString(), 'active_slot' => 1, 'created_by' => $user->id,
        ]);
    }

    /** The teacher already had this hour today: in a lesson ended today that still counts, or covering for someone. */
    private function occupiedToday(int $teacherId, int $weekday, int $periodId): bool
    {
        $anyBranch = ['period' => fn ($q) => $q->withoutGlobalScopes()];
        $taken = TimetableEntry::withoutGlobalScopes()->with($anyBranch)->where('teacher_id', $teacherId)->where('weekday', $weekday)
            ->whereNull('active_slot')->whereDate('valid_to', '>=', now()->toDateString())->whereColumn('valid_to', '>=', 'valid_from')->get();
        if ($weekday === now()->dayOfWeek) {
            $taken = $taken->toBase()->concat(TeacherSubstitution::withoutGlobalScopes()->with($anyBranch)->where('substitute_teacher_id', $teacherId)
                ->whereDate('record_date', now()->toDateString())->where('active_slot', 1)->get());
        }
        $period = TeachingPeriod::withoutGlobalScopes()->findOrFail($periodId);

        return $taken->contains(fn ($t) => $period->start_time < $t->period->end_time && $t->period->start_time < $period->end_time);
    }

    private function write(Closure $work): mixed
    {
        try {
            return DB::transaction($work);
        } catch (UniqueConstraintViolationException) {
            throw TeachersException::conflict('سبقت إضافة هذا السجل من نافذة أخرى. حدّث الصفحة وأعد المحاولة.');
        }
    }

    private function log(User $user, string $event, string $entity, int $id, int $branchId, ?array $old, ?array $new, ?string $reason = null): void
    {
        $this->audit->record(new AuditRecord(eventType: $event, entityType: $entity, entityId: $id, old: $old, new: $new, reason: $reason, actorId: (int) $user->id, branchId: $branchId));
    }
}
