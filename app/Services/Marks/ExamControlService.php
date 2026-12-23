<?php

namespace App\Services\Marks;

use App\Contracts\Marks\MarksAuditor;
use App\Models\Marks\ExamCommittee;
use App\Models\Marks\ExamHall;
use App\Models\Marks\ExamSeating;
use App\Models\Marks\SeatNumber;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Models\User;
use App\Services\AbsenceCalculationEngineService;
use App\Services\Academic\RuleSetResolver;
use App\Services\Audit\AuditRecord;
use App\Support\Database\BusyRetry;
use App\Support\Marks\MarkSheetKey;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Exam control (feature 011): halls, the distribution of students over them, and the invigilation and grading committees.
 *
 * A season is one exam sitting of a branch: levels that sit at the same time share its halls. Who sits a season is the roster the
 * mark sheets use (SheetFactory::rosterFor), less the students deprived by absence. Seat numbers are only read here.
 * The distribution never moves a seated student, and never puts male and female students in one hall.
 */
class ExamControlService
{
    /** periods: level_order => the exam the level sits in the season */
    public const SEASONS = [
        'FIRST_TERM' => ['label' => 'امتحانات الفصل الأول والفترة الأولى', 'scope' => SeatNumber::SCOPE_BRANCH, 'round' => 'FIRST', 'periods' => [1 => 'S1_EXAM', 2 => 'S1_EXAM', 3 => 'P1_EXAM']],
        'SECOND_TERM' => ['label' => 'امتحانات الفصل الثاني والفترة الثانية', 'scope' => SeatNumber::SCOPE_BRANCH, 'round' => 'FIRST', 'periods' => [1 => 'S2_EXAM', 2 => 'S2_EXAM', 3 => 'P2_EXAM']],
        'DIPLOMA' => ['label' => 'امتحان الدبلوم', 'scope' => SeatNumber::SCOPE_CENTRAL, 'round' => 'FIRST', 'periods' => [3 => 'DIPLOMA_FINAL']],
        'SECOND_ROUND' => ['label' => 'امتحانات الدور الثاني', 'scope' => SeatNumber::SCOPE_BRANCH, 'round' => 'SECOND', 'periods' => [1 => 'SECOND_ROUND', 2 => 'SECOND_ROUND']],
        'SECOND_ROUND_DIPLOMA' => ['label' => 'الدور الثاني للدبلوم', 'scope' => SeatNumber::SCOPE_CENTRAL, 'round' => 'SECOND', 'periods' => [3 => 'SECOND_ROUND_DIPLOMA']],
    ];

    public const INVIGILATION = 'INVIGILATION';

    public const GRADING = 'GRADING';

    public const KINDS = [self::INVIGILATION => 'لجنة مراقبة', self::GRADING => 'لجنة تصحيح'];

    public const HEAD = 'HEAD';

    public const ROLES = [
        self::INVIGILATION => [self::HEAD => 'رئيس اللجنة', 'MEMBER' => 'عضو', 'OBSERVER' => 'ملاحظ'],
        self::GRADING => [self::HEAD => 'رئيس اللجنة', 'CORRECTOR' => 'مصحح', 'REVIEWER' => 'مراجع'],
    ];

    public function __construct(
        private readonly SheetFactory $sheets,
        private readonly RuleSetResolver $rules,
        private readonly AbsenceCalculationEngineService $absence,
        private readonly MarksAuditor $auditor,
    ) {}

    // ------------------------------------------------------------------ reads

    /** @return Collection<int, array{id:int, name:string, level_id:int, level_name:string, level_order:int, period:string}> */
    public function subjects(int $yearId, string $season): Collection
    {
        $periods = self::SEASONS[$season]['periods'];
        $levels = StudyYear::query()->whereIn('level_order', array_keys($periods))->get()->keyBy('id');
        $version = $this->rules->effectiveVersion($yearId);
        $rules = $version !== null ? $this->rules->snapshotOf($version)->rules : null;

        return Subject::active()->whereIn('study_year_id', $levels->keys())->orderBy('default_name')->get()
            ->filter(fn (Subject $s) => $rules === null || isset($rules[(int) $levels[$s->study_year_id]->level_order][$s->id]))
            ->map(fn (Subject $s) => [
                'id' => (int) $s->id, 'name' => $s->nameIn($yearId), 'level_id' => (int) $s->study_year_id,
                'level_name' => $levels[$s->study_year_id]->name, 'level_order' => (int) $levels[$s->study_year_id]->level_order,
                'period' => $periods[(int) $levels[$s->study_year_id]->level_order],
            ])->sortBy('level_order')->values();
    }

    /**
     * @param  array{id:int, level_id:int, period:string}  $subject a row of subjects()
     * @return Collection<int, StudentEnrollment> the branch's own students who sit this subject
     */
    public function roster(int $branchId, int $yearId, string $season, array $subject): Collection
    {
        return $this->sheets->rosterFor(new MarkSheetKey($branchId, $yearId, $subject['level_id'], $subject['id'], $subject['period'], self::SEASONS[$season]['round']))
            ->where('branch_id', $branchId)->values();
    }

    /**
     * Every student who sits the season, with the seat number and the place in a hall (null while there is none), in seat order.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function students(User $user, int $branchId, int $yearId, string $season): Collection
    {
        $sitting = [];
        $levels = [];
        foreach ($this->subjects($yearId, $season)->groupBy('level_id') as $levelId => $subjects) {
            $levels[$levelId] = $subjects->first();
            $all = StudentEnrollment::query()->active()->where('branch_id', $branchId)->where('academic_year_id', $yearId)->where('study_year_id', $levelId)->count();
            $found = [];
            foreach ($subjects as $subject) {
                foreach ($this->roster($branchId, $yearId, $season, $subject) as $enrollment) {
                    $found[$enrollment->id] = $enrollment;
                }
                if (count($found) >= $all) {
                    break; // the whole level is in; the other subjects add nobody
                }
            }
            $sitting += $found;
        }

        $enrollments = SectionScope::onlyMine(collect($sitting), $user);
        $ids = $enrollments->pluck('id')->all();
        $students = Student::query()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');
        $deprived = $this->absence->evaluateStudents($students->values(), $yearId);
        $scope = self::SEASONS[$season]['scope'];
        $seats = SeatNumber::query()->whereIn('enrollment_id', $ids)->where('scope', $scope)
            ->when($scope === SeatNumber::SCOPE_CENTRAL, fn ($q) => $q->whereNotNull('sent_to_branch_at'))->get()->keyBy('enrollment_id');
        $places = ExamSeating::query()->whereIn('enrollment_id', $ids)->where('season', $season)->where('branch_id', $branchId)->get()->keyBy('enrollment_id');

        return $enrollments
            ->filter(fn ($e) => isset($students[$e->student_id]) && ! ($deprived[$e->student_id]['is_deprived'] ?? false))
            ->map(fn ($e) => [
                'enrollment_id' => (int) $e->id, 'seating_id' => $places->get($e->id)?->id,
                'name' => $students[$e->student_id]->full_name, 'academic_number' => $students[$e->student_id]->academic_number,
                'gender' => $students[$e->student_id]->gender, 'photo_path' => $students[$e->student_id]->profile_photo_path,
                'level_id' => (int) $e->study_year_id, 'level_name' => $levels[$e->study_year_id]['level_name'], 'level_order' => $levels[$e->study_year_id]['level_order'],
                'seat_number' => $seats->get($e->id)?->seat_number, 'sequence' => $seats->get($e->id)?->sequence ?? PHP_INT_MAX,
                'hall_id' => $places->get($e->id)?->exam_hall_id, 'place' => $places->get($e->id)?->place,
            ])->sortBy([['level_order', 'asc'], ['sequence', 'asc'], ['name', 'asc']])->values();
    }

    /** @return Collection<int, ExamHall> in natural name order (قاعة 2 before قاعة 10) */
    public function halls(int $branchId): Collection
    {
        return ExamHall::query()->where('branch_id', $branchId)->get()->sortBy('name', SORT_NATURAL)->values();
    }

    /** @return Collection<int, ExamCommittee> */
    public function committees(int $branchId, int $yearId, string $season): Collection
    {
        return ExamCommittee::query()->where('branch_id', $branchId)->where('academic_year_id', $yearId)->where('season', $season)
            ->orderByDesc('kind')->orderBy('id')->get(); // invigilation first
    }

    /** @return array<string, mixed> everything the screen shows */
    public function overview(User $user, int $branchId, int $yearId, string $season): array
    {
        $students = $this->students($user, $branchId, $yearId, $season);
        $seated = $students->whereNotNull('hall_id')->countBy('hall_id');

        return [
            'halls' => $this->halls($branchId)->map(fn ($h) => $h->only(['id', 'name', 'capacity', 'is_active']) + ['seated' => $seated[$h->id] ?? 0])->values(),
            'levels' => $students->groupBy('level_id')->map(fn ($rows) => [
                'level_id' => $rows[0]['level_id'], 'level_name' => $rows[0]['level_name'], 'total' => $rows->count(),
                'without_number' => $rows->whereNull('seat_number')->count(), 'seated' => $rows->whereNotNull('hall_id')->count(),
            ])->values(),
            'students' => $students->map(fn ($s) => collect($s)->except(['sequence', 'level_order', 'seating_id', 'photo_path']))->values(),
            'mixed' => $students->pluck('gender')->unique()->count() > 1,
            'subjects' => $this->subjects($yearId, $season),
            'committees' => $this->committees($branchId, $yearId, $season)->map(fn ($c) => $c->only(['id', 'kind', 'name', 'subject_id', 'members', 'is_active']))->values(),
        ];
    }

    // ------------------------------------------------------------------ halls

    /** @param  array{name:string, capacity:int, is_active?:bool}  $data */
    public function saveHall(User $actor, int $branchId, array $data, ?int $id = null): ExamHall
    {
        return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $branchId, $data, $id): ExamHall {
            $hall = $id !== null ? ExamHall::query()->where('branch_id', $branchId)->findOrFail($id) : new ExamHall(['branch_id' => $branchId]);
            if (ExamHall::query()->where('branch_id', $branchId)->where('name', $data['name'])->when($id, fn ($q) => $q->whereKeyNot($id))->exists()) {
                throw ValidationException::withMessages(['name' => 'توجد قاعة بهذا الاسم في الفرع.']);
            }
            $old = $id !== null ? $hall->only(['name', 'capacity', 'is_active']) : null;
            $hall->fill($data)->save();
            $this->audit('EXAM_HALL_SAVED', 'exam_hall', $hall->id, $old, $hall->refresh()->only(['name', 'capacity', 'is_active']), $actor, $branchId, 'حفظ قاعة امتحان');

            return $hall;
        }));
    }

    // ------------------------------------------------------------------ distribution

    /**
     * Seats the students who have a number and no hall yet, by level then seat number, in the free places of the chosen halls.
     *
     * @param  int[]  $hallIds
     * @return array{seated:int, left:int, without_number:int}
     */
    public function distribute(User $actor, int $branchId, int $yearId, string $season, array $hallIds, ?int $levelId = null, ?string $gender = null): array
    {
        return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $branchId, $yearId, $season, $hallIds, $levelId, $gender): array {
            $halls = $this->halls($branchId)->where('is_active', true)->whereIn('id', $hallIds);
            if ($halls->isEmpty()) {
                throw ValidationException::withMessages(['halls' => 'اختر قاعة واحدة على الأقل.']);
            }
            $students = $this->students($actor, $branchId, $yearId, $season)->whereNull('hall_id')
                ->when($levelId, fn ($c) => $c->where('level_id', $levelId))->when($gender, fn ($c) => $c->where('gender', $gender));
            $withoutNumber = $students->whereNull('seat_number')->count();
            $waiting = $students->whereNotNull('seat_number')->sortBy([['gender', 'desc'], ['level_order', 'asc'], ['sequence', 'asc']])->values();

            $rows = [];
            $perHall = [];
            foreach ($halls as $hall) {
                if ($waiting->isEmpty()) {
                    break;
                }
                [$hallGender, $free] = $this->room($hall, $yearId, $season);
                $take = $waiting->where('gender', $hallGender ?? $waiting->first()['gender'])->take(count($free))->values();
                foreach ($take as $i => $s) {
                    $rows[] = ['branch_id' => $branchId, 'academic_year_id' => $yearId, 'season' => $season, 'enrollment_id' => $s['enrollment_id'], 'exam_hall_id' => $hall->id, 'place' => $free[$i]];
                }
                $perHall[$hall->name] = $take->count();
                $waiting = $waiting->whereNotIn('enrollment_id', $take->pluck('enrollment_id'))->values();
            }
            if ($rows !== []) {
                ExamSeating::query()->upsert($rows, ['season', 'enrollment_id'], ['branch_id', 'exam_hall_id', 'place']);
                $this->audit('EXAM_SEATING_CHANGED', 'exam_seating', "{$branchId}:{$yearId}:{$season}", null, ['action' => 'distributed', 'halls' => $perHall], $actor, $branchId, 'توزيع الطلبة على القاعات');
            }

            return ['seated' => count($rows), 'left' => $waiting->count(), 'without_number' => $withoutNumber];
        }));
    }

    /** Empties the halls of the season (or of one level) so the distribution can start again. Returns how many places were freed. */
    public function clear(User $actor, int $branchId, int $yearId, string $season, ?int $levelId = null): int
    {
        return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $branchId, $yearId, $season, $levelId): int {
            $sections = $actor->sectionIds();
            $freed = ExamSeating::query()->where('branch_id', $branchId)->where('academic_year_id', $yearId)->where('season', $season)->whereNotNull('exam_hall_id')
                ->whereIn('enrollment_id', DB::table('student_enrollments')->where('academic_year_id', $yearId)
                    ->when($levelId, fn ($q) => $q->where('study_year_id', $levelId))
                    ->when($sections !== [], fn ($q) => $q->whereIn('department_id', $sections))->select('id'))
                ->update(['exam_hall_id' => null, 'place' => null]);
            if ($freed > 0) {
                $this->audit('EXAM_SEATING_CHANGED', 'exam_seating', "{$branchId}:{$yearId}:{$season}", ['seated' => $freed], ['action' => 'cleared', 'level_id' => $levelId], $actor, $branchId, 'إلغاء توزيع الطلبة على القاعات');
            }

            return $freed;
        }));
    }

    /** Moves one student to the first free place of a hall, or out of the halls when $hallId is null. */
    public function move(User $actor, int $branchId, int $yearId, string $season, int $enrollmentId, ?int $hallId): void
    {
        BusyRetry::run(fn () => DB::transaction(function () use ($actor, $branchId, $yearId, $season, $enrollmentId, $hallId): void {
            $student = $this->students($actor, $branchId, $yearId, $season)->firstWhere('enrollment_id', $enrollmentId) ?? abort(404);
            if ($student['hall_id'] === $hallId) {
                return;
            }
            $place = null;
            if ($hallId !== null) {
                $hall = ExamHall::query()->where('branch_id', $branchId)->where('is_active', true)->findOrFail($hallId);
                [$hallGender, $free] = $this->room($hall, $yearId, $season);
                $problem = match (true) {
                    $student['seat_number'] === null => 'الطالب بلا رقم جلوس. ولّد رقمه من شاشة أرقام الجلوس أولاً.',
                    $hallGender !== null && $hallGender !== $student['gender'] => 'لا يجتمع الطلاب والطالبات في قاعة واحدة.',
                    $free === [] => "القاعة «{$hall->name}» ممتلئة.",
                    default => null,
                };
                if ($problem !== null) {
                    throw ValidationException::withMessages(['hall_id' => $problem]);
                }
                $place = $free[0];
            }
            ExamSeating::query()->updateOrCreate(['season' => $season, 'enrollment_id' => $enrollmentId],
                ['branch_id' => $branchId, 'academic_year_id' => $yearId, 'exam_hall_id' => $hallId, 'place' => $place]);
            $this->audit('EXAM_SEATING_CHANGED', 'exam_seating', "enrollment:{$enrollmentId}:{$season}", ['hall_id' => $student['hall_id'], 'place' => $student['place']],
                ['action' => 'moved', 'hall_id' => $hallId, 'place' => $place], $actor, $branchId, 'نقل طالب بين القاعات');
        }));
    }

    /**
     * Every row that holds a place counts, also a student who has since left the branch: the place stays taken until the next clear.
     *
     * @return array{0:?string, 1:list<int>} the gender already seated in the hall, and its free places
     */
    private function room(ExamHall $hall, int $yearId, string $season): array
    {
        $rows = DB::table('exam_seatings as s')->join('student_enrollments as e', 'e.id', '=', 's.enrollment_id')->join('students as st', 'st.id', '=', 'e.student_id')
            ->where('s.exam_hall_id', $hall->id)->where('s.academic_year_id', $yearId)->where('s.season', $season)->get(['s.place', 'st.gender']);

        $free = array_diff(range(1, $hall->capacity), $rows->pluck('place')->all());

        return [$rows->first()?->gender, array_slice($free, 0, max(0, $hall->capacity - $rows->count()))]; // the capacity may have been lowered since
    }

    // ------------------------------------------------------------------ committees

    /** @param  array{kind:string, name:string, subject_id:?int, members:list<array{name:string, role:string, hall_id:?int}>, is_active:bool}  $data */
    public function saveCommittee(User $actor, int $branchId, int $yearId, string $season, array $data, ?int $id = null): ExamCommittee
    {
        $members = collect($data['members']);
        $problem = match (true) {
            $members->contains(fn ($m) => ! isset(self::ROLES[$data['kind']][$m['role']])) => ['members', 'صفة أحد الأعضاء لا تناسب نوع اللجنة.'],
            $members->where('role', self::HEAD)->count() !== 1 => ['members', 'حدّد رئيساً واحداً للجنة.'],
            $members->pluck('name')->duplicates()->isNotEmpty() => ['members', 'تكرر اسم في اللجنة نفسها.'],
            $members->pluck('hall_id')->filter()->diff($this->halls($branchId)->pluck('id'))->isNotEmpty() => ['members', 'إحدى القاعات ليست من قاعات الفرع.'],
            $data['subject_id'] !== null && ! $this->subjects($yearId, $season)->contains('id', $data['subject_id']) => ['subject_id', 'المقرر ليس من مقررات هذا الامتحان.'],
            default => null,
        };
        if ($problem !== null) {
            throw ValidationException::withMessages([$problem[0] => $problem[1]]);
        }

        return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $branchId, $yearId, $season, $data, $id): ExamCommittee {
            $key = ['branch_id' => $branchId, 'academic_year_id' => $yearId, 'season' => $season];
            $committee = $id !== null ? ExamCommittee::query()->where($key)->findOrFail($id) : new ExamCommittee($key);
            $columns = ['kind', 'name', 'subject_id', 'members', 'is_active'];
            $old = $id !== null ? $committee->only($columns) : null;
            $committee->fill($data)->save();
            $this->audit('EXAM_COMMITTEE_SAVED', 'exam_committee', $committee->id, $old, $committee->only($columns), $actor, $branchId, 'حفظ لجنة امتحان');

            return $committee;
        }));
    }

    private function audit(string $event, string $entity, int|string $id, ?array $old, ?array $new, User $actor, int $branchId, string $description): void
    {
        $this->auditor->record(new AuditRecord(eventType: $event, entityType: $entity, entityId: $id, old: $old, new: $new, actorId: $actor->id, branchId: $branchId, description: $description));
    }
}
