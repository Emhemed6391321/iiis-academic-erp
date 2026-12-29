<?php

namespace App\Services\Documents;

use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\DocumentType;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\Marks\SeatNumber;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Models\User;
use App\Services\AdminSettingsService;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Documents\Exceptions\DocumentActionRefused;
use App\Services\Marks\SeatNumberGenerator;
use App\Services\Marks\SectionScope;
use App\Services\Marks\SheetReviewPrintBuilder;
use App\Support\InstituteClock;

/**
 * Decision K-1: the seat-numbers list and the printed mark sheet are OPERATIONAL sheets. They are printed straight from live data
 * (the stored seat numbers, the real marks of the sheet) and are never archived: no issued_documents row, no serial, no QR. The
 * only trace of a print is ONE audit entry (who / when / what) written before the page is returned, so a print without its audit
 * entry cannot happen. Branch users only reach their own branch (a foreign sheet is a plain 404 through the branch scope).
 * Rows voided by an import rollback never reach a sheet (the model scopes stay on; no withoutGlobalScopes here).
 */
class OperationalSheetService
{
    public const EVENT = 'DOCUMENT_SHEET_PRINTED';

    public function __construct(private readonly AuditLedger $audit) {}

    /**
     * @return array<string, mixed> the view payload of the seat-numbers list
     *
     * @throws DocumentActionRefused
     */
    public function seatNumbers(User $user, int $yearId, int $levelId, ?int $branchId, string $scope = SeatNumber::SCOPE_BRANCH): array
    {
        $type = DocumentType::query()->where('code', 'SEAT_NUMBERS_LIST')->firstOrFail();
        if (! $user->hasPermission($type->issuePermission()) && ! $user->hasPermission('documents.issue_central')) {
            throw new DocumentActionRefused('SCOPE_FORBIDDEN', 'لا تملك صلاحية طباعة قائمة أرقام الجلوس.', 403);
        }
        if ($scope === SeatNumber::SCOPE_CENTRAL && ! $user->hasPermission('documents.issue_central')) {
            throw new DocumentActionRefused('SCOPE_FORBIDDEN', 'قائمة أرقام الدبلوم المركزية تقتصر على أصحاب الصلاحية المركزية.', 403);
        }

        $branchId = $scope === SeatNumber::SCOPE_BRANCH ? $this->resolveBranch($user, $branchId) : null;

        $seats = SeatNumber::query()->where('academic_year_id', $yearId)->where('study_level_id', $levelId)->where('scope', $scope)
            ->when($scope === SeatNumber::SCOPE_BRANCH, fn ($q) => $q->where('branch_id', $branchId))
            ->whereHas('enrollment') // StudentEnrollment keeps its branch + NotVoided scopes: a voided enrollment drops out
            ->with('enrollment')->orderBy('sequence')->get();
        $seats = $this->onlyMySeats($seats, $user); // a section user prints only their students
        $students = Student::query()->whereIn('id', $seats->pluck('enrollment.student_id'))->get()->keyBy('id');

        $rows = [];
        foreach ($seats as $i => $seat) {
            $student = $students[$seat->enrollment->student_id] ?? null;
            $rows[] = ['index' => $i + 1, 'seat_number' => $seat->seat_number, 'name' => $student?->full_name, 'academic_number' => $student?->academic_number];
        }

        $branch = $branchId ? Branch::withoutGlobalScopes()->find($branchId) : null;
        $payload = [
            'title' => 'قائمة أرقام الجلوس',
            'header' => $this->header($type, $branch?->name),
            'context' => [
                'level' => StudyYear::find($levelId)?->name, 'year' => AcademicYear::find($yearId)?->name,
                'branch' => $branch?->name, 'scope' => $scope === SeatNumber::SCOPE_CENTRAL ? 'مركزي (الدبلوم)' : 'الفرع',
            ],
            'rows' => $rows,
            'signatories' => $this->signatories('seat_numbers_list', $branchId),
            'printed_at' => InstituteClock::show(now(), 'Y/m/d H:i'), 'printed_by' => $user->name,
        ];

        $this->audit($user, $branchId, "seat_list:{$yearId}:{$levelId}:" . ($branchId ?? 0), 'طباعة قائمة أرقام الجلوس', [
            'sheet' => 'SEAT_NUMBERS_LIST', 'academic_year_id' => $yearId, 'study_level_id' => $levelId, 'scope' => $scope, 'rows' => count($rows),
        ]);

        return $payload;
    }

    /**
     * The candidates list: students holding a seat number for the year / level (the spec defines no other candidate rule), in seat order.
     *
     * @return array<string, mixed>
     *
     * @throws DocumentActionRefused
     */
    public function candidates(User $user, int $yearId, int $levelId, ?int $branchId, string $scope = SeatNumber::SCOPE_BRANCH): array
    {
        if (! $user->hasPermission('marks.seats_branch') && ! $user->hasPermission('marks.seats_central')) {
            throw new DocumentActionRefused('SCOPE_FORBIDDEN', 'ليست لديك صلاحية أرقام الجلوس.', 403);
        }
        if ($scope === SeatNumber::SCOPE_CENTRAL && ! ($user->hasPermission('marks.seats_central') && $user->hasGlobalAccessScope())) {
            throw new DocumentActionRefused('SCOPE_FORBIDDEN', 'أرقام الدبلوم المركزية للإدارة العامة فقط.', 403);
        }
        $type = DocumentType::query()->where('code', 'SEAT_NUMBERS_LIST')->firstOrFail();
        $branchId = $scope === SeatNumber::SCOPE_BRANCH ? $this->resolveBranch($user, $branchId) : null;

        $seats = SeatNumber::query()->where('academic_year_id', $yearId)->where('study_level_id', $levelId)->where('scope', $scope)
            ->when($scope === SeatNumber::SCOPE_BRANCH, fn ($q) => $q->where('branch_id', $branchId))
            ->whereHas('enrollment')
            ->with('enrollment')->orderBy('sequence')->get();
        $seats = $this->onlyMySeats($seats, $user);
        $students = Student::query()->whereIn('id', $seats->pluck('enrollment.student_id'))->get()->keyBy('id');

        // Not sitting: the enrollment is not active (suspended, discontinued, provisional or voided: the same rule as the secret-number
        // roster) or the student is deprived by absence (AbsenceCalculationEngineService, 20% unexcused).
        $deprived = app(\App\Services\AbsenceCalculationEngineService::class)->evaluateStudents($students->values(), $yearId);
        $excluded = 0;
        $rows = [];
        foreach ($seats as $seat) {
            $student = $students[$seat->enrollment->student_id] ?? null;
            if ($seat->enrollment->annual_status !== 'ENROLLED' || $seat->enrollment->voided_at !== null
                || ($student && ($deprived[$student->id]['is_deprived'] ?? false))) {
                $excluded++;

                continue;
            }
            $rows[] = [
                'index' => count($rows) + 1, 'seat_number' => $seat->seat_number, 'name' => $student?->full_name, 'academic_number' => $student?->academic_number,
                'enrollment_type' => \App\Services\Results\ResultLabels::enrollmentType($seat->enrollment->enrollment_type),
            ];
        }

        $branch = $branchId ? Branch::withoutGlobalScopes()->find($branchId) : null;
        $payload = [
            'title' => 'قائمة المرشحين',
            'header' => $this->header($type, $branch?->name),
            'context' => [
                'level' => StudyYear::find($levelId)?->name, 'year' => AcademicYear::find($yearId)?->name,
                'branch' => $branch?->name, 'scope' => $scope === SeatNumber::SCOPE_CENTRAL ? 'مركزي (الدبلوم)' : 'الفرع',
            ],
            'rows' => $rows, 'excluded' => $excluded,
            'signatories' => $this->signatories('seat_numbers_list', $branchId),
            'printed_at' => InstituteClock::show(now(), 'Y/m/d H:i'), 'printed_by' => $user->name,
        ];
        $this->audit($user, $branchId, "candidates:{$yearId}:{$levelId}:" . ($branchId ?? 0), 'طباعة قائمة المرشحين', [
            'sheet' => 'CANDIDATES_LIST', 'academic_year_id' => $yearId, 'study_level_id' => $levelId, 'scope' => $scope, 'rows' => count($rows), 'excluded' => $excluded,
        ]);

        return $payload;
    }

    /**
     * Seat number against secret number for the diploma. Committee only (HQ + marks.confidential_manage). The audit entry records
     * THAT the list was opened, never a secret value.
     *
     * @return array<string, mixed>
     *
     * @throws DocumentActionRefused
     */
    public function secretNumbers(User $user, int $yearId, ?int $branchId): array
    {
        if (! $user->hasGlobalAccessScope() || ! $user->hasPermission('marks.confidential_manage')) {
            throw new DocumentActionRefused('SCOPE_FORBIDDEN', 'الأرقام السرية للجنة المركزية فقط.', 403);
        }
        $type = DocumentType::query()->where('code', 'SEAT_NUMBERS_LIST')->firstOrFail();
        $level = StudyYear::query()->where('level_order', \App\Services\Marks\SeatNumberGenerator::DIPLOMA_LEVEL_ORDER)->first();

        $query = \Illuminate\Support\Facades\DB::table('seat_numbers as sn')
            ->join('student_enrollments as e', 'e.id', '=', 'sn.enrollment_id')
            ->join('students as s', 's.id', '=', 'e.student_id')
            ->leftJoin('confidential_numbers as c', function ($j) use ($yearId) {
                $j->on('c.enrollment_id', '=', 'e.id')->where('c.academic_year_id', '=', $yearId);
            })
            ->where('sn.academic_year_id', $yearId)->where('sn.scope', SeatNumber::SCOPE_CENTRAL)
            ->whereNull('e.voided_at')->whereNull('e.import_voided_at')->whereNull('s.import_voided_at')
            ->when($level, fn ($q) => $q->where('e.study_year_id', $level->id))
            ->when($branchId, fn ($q) => $q->where('e.branch_id', $branchId))
            ->orderBy('sn.sequence');

        $rows = [];
        foreach ($query->get(['sn.seat_number', 'c.code']) as $i => $r) {
            $rows[] = ['index' => $i + 1, 'seat_number' => $r->seat_number, 'secret_number' => $r->code];
        }

        $branch = $branchId ? Branch::withoutGlobalScopes()->find($branchId) : null;
        $payload = [
            'title' => 'قائمة الأرقام السرية',
            'header' => $this->header($type, $branch?->name),
            'context' => ['level' => $level?->name, 'year' => AcademicYear::find($yearId)?->name, 'branch' => $branch?->name, 'total' => count($rows), 'scope' => 'مركزي (الدبلوم)'],
            'rows' => $rows,
            'signatories' => $this->signatories('seat_numbers_list', null),
            'printed_at' => InstituteClock::show(now(), 'Y/m/d H:i'), 'printed_by' => $user->name,
        ];
        $this->audit($user, $branchId, "secret_list:{$yearId}:" . ($branchId ?? 0), 'طباعة قائمة الأرقام السرية', [
            'sheet' => 'SECRET_NUMBERS_LIST', 'academic_year_id' => $yearId, 'rows' => count($rows),
        ]);

        return $payload;
    }

    /**
     * @return array<string, mixed> the view payload of the mark sheet (raw entered values only: nothing computed, no final result)
     *
     * @throws DocumentActionRefused
     */
    public function markSheet(User $user, int $sheetId): array
    {
        $type = DocumentType::query()->where('code', 'MARK_SHEET')->firstOrFail();
        if (! $user->hasPermission($type->issuePermission()) && ! $user->hasPermission('documents.issue_central')) {
            throw new DocumentActionRefused('SCOPE_FORBIDDEN', 'لا تملك صلاحية طباعة كشف رصد الدرجات.', 403);
        }
        $sheet = MarkSheet::query()->findOrFail($sheetId); // BranchScope + NotVoided: a foreign or voided sheet is a 404

        $marks = Mark::query()->where('mark_sheet_id', $sheet->id)->where('roster_state', Mark::ROSTER_ACTIVE)->orderBy('id')->get();
        $enrollments = SectionScope::onlyMine(StudentEnrollment::query()->whereIn('id', $marks->pluck('enrollment_id'))->get(), $user)->keyBy('id'); // a section user prints only their students
        $students = Student::query()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');

        $seats = SeatNumber::numbersOf($enrollments->keys(), SeatNumber::scopeForComponent($sheet->component), $user->hasGlobalAccessScope());
        $rows = [];
        foreach ($marks as $m) {
            $enrollment = $enrollments[$m->enrollment_id] ?? null;
            if ($enrollment === null) {
                continue; // an enrollment hidden by a scope (voided) never reaches a printed sheet
            }
            $student = $students[$enrollment->student_id] ?? null;
            $rows[] = [
                'name' => $student?->full_name, 'academic_number' => $student?->academic_number,
                'seat_number' => $seats[$enrollment->id] ?? null,
                'mark' => SheetReviewPrintBuilder::markText($m),
                'note' => SheetReviewPrintBuilder::NOTES[$m->entry_status] ?? '',
            ];
        }
        usort($rows, fn ($a, $b) => SeatNumberGenerator::compareNames($a['name'], $b['name'])); // the order of the entry screen
        foreach ($rows as $i => &$row) {
            $row = ['index' => $i + 1] + $row;
        }
        unset($row);

        $branch = Branch::withoutGlobalScopes()->find($sheet->branch_id);
        $payload = [
            'title' => 'كشف رصد الدرجات',
            'header' => $this->header($type, $branch?->name),
            'context' => [
                'subject' => Subject::find($sheet->subject_id)?->nameIn($sheet->academic_year_id),
                'level' => StudyYear::find($sheet->study_level_id)?->name,
                'year' => AcademicYear::find($sheet->academic_year_id)?->name,
                'branch' => $branch?->name,
                'period' => SheetReviewPrintBuilder::PERIODS[$sheet->period_key] ?? '',
                'component' => SheetReviewPrintBuilder::COMPONENTS[$sheet->component] ?? '',
                'round' => SheetReviewPrintBuilder::ROUNDS[$sheet->round] ?? '',
                'status' => SheetReviewPrintBuilder::STATUSES[$sheet->status] ?? '',
                'teacher' => $sheet->teacher_name,
                'max' => $this->maxima($marks)->implode(' / '), // two values when the regular and external students of the sheet differ
            ],
            'rows' => $rows,
            'signatories' => $this->signatories('mark_sheet', (int) $sheet->branch_id),
            'printed_at' => InstituteClock::show(now(), 'Y/m/d H:i'), 'printed_by' => $user->name,
        ];

        $this->audit($user, (int) $sheet->branch_id, 'mark_sheet:' . $sheet->id, 'طباعة كشف رصد الدرجات', [
            'sheet' => 'MARK_SHEET', 'mark_sheet_id' => $sheet->id, 'status' => $sheet->status, 'rows' => count($rows),
        ]);

        return $payload;
    }

    /**
     * The student names list (letter of 8 Nov): every ENROLLED student of the year / level / branch, by name. Director signature only.
     *
     * @return array<string, mixed>
     *
     * @throws DocumentActionRefused
     */
    public function studentNames(User $user, int $yearId, int $levelId, ?int $branchId): array
    {
        $type = DocumentType::query()->where('code', 'SEAT_NUMBERS_LIST')->firstOrFail();
        if (! $user->hasPermission($type->issuePermission()) && ! $user->hasPermission('documents.issue_central')) {
            throw new DocumentActionRefused('SCOPE_FORBIDDEN', 'لا تملك صلاحية طباعة كشف أسماء الطلبة.', 403);
        }
        $branchId = $this->resolveBranch($user, $branchId);

        $enrollments = StudentEnrollment::query()->where('academic_year_id', $yearId)->where('study_year_id', $levelId)
            ->where('branch_id', $branchId)->active()->get();
        $enrollments = SectionScope::onlyMine($enrollments, $user);
        $students = Student::query()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');

        $rows = [];
        foreach ($enrollments as $e) {
            $student = $students[$e->student_id] ?? null;
            if ($student !== null) {
                $rows[] = ['name' => $student->full_name, 'academic_number' => $student->academic_number, 'enrollment_type' => \App\Services\Results\ResultLabels::enrollmentType($e->enrollment_type)];
            }
        }
        usort($rows, fn ($a, $b) => SeatNumberGenerator::compareNames($a['name'], $b['name']));
        foreach ($rows as $i => &$row) {
            $row = ['index' => $i + 1] + $row;
        }
        unset($row);

        $branch = Branch::withoutGlobalScopes()->find($branchId);
        $payload = [
            'title' => 'كشف أسماء الطلبة',
            'header' => $this->header($type, $branch?->name),
            'context' => ['level' => StudyYear::find($levelId)?->name, 'year' => AcademicYear::find($yearId)?->name, 'branch' => $branch?->name],
            'rows' => $rows, 'total' => count($rows),
            'signatories' => $this->signatories('seat_numbers_list', $branchId),
            'printed_at' => InstituteClock::show(now(), 'Y/m/d H:i'), 'printed_by' => $user->name,
        ];
        $this->audit($user, $branchId, "student_names:{$yearId}:{$levelId}:{$branchId}", 'طباعة كشف أسماء الطلبة', [
            'sheet' => 'STUDENT_NAMES_LIST', 'academic_year_id' => $yearId, 'study_level_id' => $levelId, 'rows' => count($rows),
        ]);

        return $payload;
    }

    /** sheet => [terms it prints, levels it applies to, title] */
    public const TERM_SHEETS = [
        'S1' => [['S1'], [1, 2], 'كشف درجات الفصل الدراسي الأول'],
        'P1' => [['P1'], [3], 'كشف درجات الفترة الأولى'],
        'P1P2' => [['P1', 'P2'], [3], 'كشف درجات الفترة الأولى والثانية'],
        // from the stored results of the round (YearResultsSheet)
        'YEAR' => [[], [1, 2, 3], 'الكشف النهائي للعام الدراسي - الدور الأول'],
        'YEAR2' => [[], [1, 2, 3], 'الكشف النهائي للعام الدراسي - الدور الثاني'],
    ];

    public const YEAR_SHEETS = ['YEAR' => 'FIRST', 'YEAR2' => 'SECOND'];

    /**
     * Owner request 2026-12-21: the term marks of a whole branch level, students in alphabetical order; under each subject its
     * coursework, exam and total (2026-12-23). P1P2 has a line for each period and one for their sum. Same numbers as the term report card (TermReportCard: approved first-round cells only).
     *
     * @return array<string, mixed>
     *
     * @throws DocumentActionRefused
     */
    public function termMarks(User $user, int $yearId, int $levelId, ?int $branchId, string $sheet): array
    {
        $type = DocumentType::query()->where('code', 'SEAT_NUMBERS_LIST')->firstOrFail();
        if (! $user->hasPermission($type->issuePermission()) && ! $user->hasPermission('documents.issue_central')) {
            throw new DocumentActionRefused('SCOPE_FORBIDDEN', 'لا تملك صلاحية طباعة كشوف الدرجات.', 403);
        }
        [$terms, $levels, $title] = self::TERM_SHEETS[$sheet];
        $level = StudyYear::find($levelId);
        if (! in_array((int) $level?->level_order, $levels, true)) {
            throw new DocumentActionRefused('WRONG_LEVEL', $sheet === 'S1' ? 'كشف الفصل الأول للسنتين الأولى والثانية فقط.' : 'كشف الفترات للسنة الثالثة فقط.', 422);
        }
        $branchId = $this->resolveBranch($user, $branchId);
        if (isset(self::YEAR_SHEETS[$sheet])) {
            return $this->yearResults($user, $type, $yearId, $level, $branchId, $sheet, $title);
        }

        $enrollments = SectionScope::onlyMine(StudentEnrollment::query()->where('academic_year_id', $yearId)->where('study_year_id', $levelId)
            ->where('branch_id', $branchId)->active()->get(), $user);
        $students = Student::query()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');
        $cards = app(\App\Services\Documents\Payloads\TermReportCard::class);

        $subjects = []; // subject name => term => max, in rule order
        $rows = [];
        $intisab = 0; // they sit the year-end exam only: no term mark, so they are counted under the table and not listed with a zero
        foreach ($enrollments as $e) {
            $student = $students[$e->student_id] ?? null;
            if ($student === null) {
                continue;
            }
            if ($e->enrollment_type === 'INTISAB') {
                $intisab++;
                continue;
            }
            $row = ['name' => $student->full_name, 'number' => $student->academic_number, 'terms' => []];
            foreach ($terms as $term) {
                $part = $cards->compute($e, $term);
                $row['terms'][$term] = ['cells' => array_column($part['rows'], null, 'subject'), 'mark' => (float) ($part['totals']['mark'] ?? 0), 'max' => (float) ($part['totals']['max'] ?? 0)];
                foreach ($part['rows'] as $r) {
                    $subjects[$r['subject']][$term] ??= $r['max'];
                }
                foreach ($part['missing'] as $name) {
                    $subjects[$name][$term] ??= '';
                }
            }
            $rows[] = $row;
        }
        usort($rows, fn ($a, $b) => SeatNumberGenerator::compareNames($a['name'], $b['name']));
        $fmt = fn (float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        $sums = fn (float $mark, float $max): array => [
            'mark' => $fmt($mark), 'percentage' => $max > 0 ? (int) round($mark * 100 / $max) . '%' : '', 'grade' => $cards->overallGrade($yearId, $mark, $max),
        ];
        $short = ['غائب بعذر' => 'غ ع', 'غائب' => 'غ'];
        $split = count($terms) > 1; // P1P2: a line for each period, then the sum of the two
        foreach ($rows as $i => &$row) {
            $lines = [];
            foreach ($row['terms'] as $term => $t) {
                $cells = [];
                foreach (array_keys($subjects) as $subject) {
                    $c = $t['cells'][$subject] ?? ['coursework' => '—', 'exam' => '—', 'total' => '—', 'follow_up' => false]; // no approved cell yet
                    // narrow columns: the reason of an empty mark is one or two letters, explained under the table
                    array_push($cells, ['value' => strtr($c['coursework'], $short), 'class' => 'edge'], ['value' => strtr($c['exam'], $short), 'class' => ''], ['value' => $c['total'], 'class' => $c['follow_up'] ? 'tot follow' : 'tot']);
                }
                $lines[] = ['label' => ['P1' => 'ف1', 'P2' => 'ف2'][$term] ?? '', 'cells' => $cells, 'class' => ''] + $sums($t['mark'], $t['max']);
            }
            if ($split) {
                $cells = [];
                foreach (array_keys($subjects) as $subject) {
                    $got = array_filter(array_map(fn ($t) => $t['cells'][$subject] ?? null, $row['terms']));
                    foreach (['coursework' => 'edge', 'exam' => '', 'total' => 'tot'] as $key => $class) {
                        $cells[] = ['value' => $got === [] ? '—' : $fmt(array_sum(array_map(fn ($c) => (float) $c[$key], $got))), 'class' => $class];
                    }
                }
                $lines[] = ['label' => 'المجموع', 'cells' => $cells, 'class' => 'sum'] + $sums(array_sum(array_column($row['terms'], 'mark')), array_sum(array_column($row['terms'], 'max')));
            }
            $row = ['index' => $i + 1, 'name' => $row['name'], 'number' => $row['number'], 'lines' => $lines, 'line_count' => count($lines)];
        }
        unset($row);
        $heads = [];
        foreach ($subjects as $subject => $maxes) {
            $heads[] = ['name' => $subject, 'max' => implode(' / ', array_unique(array_filter($maxes, fn ($v) => (string) $v !== '')))];
        }

        $branch = Branch::withoutGlobalScopes()->find($branchId);
        $payload = [
            'title' => $title,
            'header' => $this->header($type, $branch?->name),
            'context' => ['level' => $level?->name, 'year' => AcademicYear::find($yearId)?->name, 'branch' => $branch?->name],
            'heads' => $heads, 'split' => $split, 'columns' => 6 + ($split ? 1 : 0) + 3 * count($heads),
            'rows' => $rows, 'total' => count($rows), 'intisab' => $intisab,
            'signatories' => $this->signatories('term_marks_sheet', $branchId, ['prepared_by', 'approved_by', 'central_approved_by', 'general_manager']),
            'printed_at' => InstituteClock::show(now(), 'Y/m/d H:i'), 'printed_by' => $user->name,
        ];
        $this->audit($user, $branchId, "term_marks:{$sheet}:{$yearId}:{$levelId}:{$branchId}", 'طباعة ' . $title, [
            'sheet' => 'TERM_MARKS_' . $sheet, 'academic_year_id' => $yearId, 'study_level_id' => $levelId, 'rows' => count($rows),
        ]);

        return $payload;
    }

    /**
     * The year-end results sheet of a round (owner sample 2026-12-22), built by YearResultsSheet. Every enrollment of the year that
     * still carries a result, not only the ENROLLED ones: after the year closes the students are PROMOTED, FAILED or GRADUATED.
     *
     * @return array<string, mixed>
     */
    private function yearResults(User $user, DocumentType $type, int $yearId, ?StudyYear $level, int $branchId, string $sheet, string $title): array
    {
        $enrollments = SectionScope::onlyMine(StudentEnrollment::query()->where('academic_year_id', $yearId)->where('study_year_id', $level->id)
            ->where('branch_id', $branchId)->whereNull('voided_at')->whereIn('annual_status', \App\Services\Results\ResultComputationService::COMPUTABLE_STATUSES)
            ->orderBy('id')->get(), $user);
        $students = Student::query()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');
        $parts = app(\App\Services\Documents\Payloads\YearResultsSheet::class)
            ->parts($enrollments, $students, $yearId, (int) $level->level_order, self::YEAR_SHEETS[$sheet]);

        $branch = Branch::withoutGlobalScopes()->find($branchId);
        $payload = [
            'title' => $title,
            'header' => $this->header($type, $branch?->name),
            'context' => ['level' => $level->name, 'year' => AcademicYear::find($yearId)?->name, 'branch' => $branch?->name],
            'round' => self::YEAR_SHEETS[$sheet],
            'parts' => $parts,
            'total' => array_sum(array_map(fn ($p) => array_sum(array_map(fn ($g) => count($g['rows']), $p['groups'])), $parts)),
            'signatories' => $this->signatories('year_results_sheet', $branchId, ['prepared_by', 'approved_by', 'central_approved_by', 'general_manager']),
            'printed_at' => InstituteClock::show(now(), 'Y/m/d H:i'), 'printed_by' => $user->name,
        ];
        $this->audit($user, $branchId, "term_marks:{$sheet}:{$yearId}:{$level->id}:{$branchId}", 'طباعة ' . $title, [
            'sheet' => 'TERM_MARKS_' . $sheet, 'academic_year_id' => $yearId, 'study_level_id' => $level->id, 'rows' => $payload['total'],
        ]);

        return $payload;
    }

    /**
     * The roll-call sheet of one exam sheet: its students with a signature column, no marks. A second-round sheet holds only the
     * students sent to that round in that subject (its roster), so the same print serves as the second-round failure list.
     *
     * @return array<string, mixed>
     *
     * @throws DocumentActionRefused
     */
    public function rollCall(User $user, int $sheetId): array
    {
        return $this->rosterSheet($user, $sheetId, 'roll_call', [MarkSheet::COMPONENT_EXAM, MarkSheet::COMPONENT_PERIOD_EXAM, MarkSheet::COMPONENT_DIPLOMA_EXAM],
            'كشف المناداة', 'كشف المناداة لكشوف الامتحانات فقط.');
    }

    /**
     * The coursework detail sheet the institute hands to the teacher (letter of 8 Nov): blank columns for notebooks, homework and
     * the partial exam; only the total is entered in the system afterwards.
     *
     * @return array<string, mixed>
     *
     * @throws DocumentActionRefused
     */
    public function courseworkDetail(User $user, int $sheetId): array
    {
        return $this->rosterSheet($user, $sheetId, 'coursework_detail', [MarkSheet::COMPONENT_COURSEWORK, MarkSheet::COMPONENT_PERIOD],
            'كشف تفاصيل درجة الأعمال', 'كشف تفاصيل الأعمال لكشوف الأعمال فقط.');
    }

    /**
     * @param  list<string>  $components
     * @return array<string, mixed>
     *
     * @throws DocumentActionRefused
     */
    private function rosterSheet(User $user, int $sheetId, string $kind, array $components, string $title, string $wrongKind): array
    {
        $type = DocumentType::query()->where('code', 'MARK_SHEET')->firstOrFail();
        if (! $user->hasPermission($type->issuePermission()) && ! $user->hasPermission('documents.issue_central')) {
            throw new DocumentActionRefused('SCOPE_FORBIDDEN', 'لا تملك صلاحية طباعة كشوف الرصد.', 403);
        }
        $sheet = MarkSheet::query()->findOrFail($sheetId); // BranchScope + NotVoided: a foreign or voided sheet is a 404
        if (! in_array($sheet->component, $components, true)) {
            throw new DocumentActionRefused('WRONG_SHEET', $wrongKind, 422);
        }

        $marks = Mark::query()->where('mark_sheet_id', $sheet->id)->where('roster_state', Mark::ROSTER_ACTIVE)->get();
        $enrollments = SectionScope::onlyMine(StudentEnrollment::query()->whereIn('id', $marks->pluck('enrollment_id'))->get(), $user);
        $students = Student::query()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');

        $seats = SeatNumber::numbersOf($enrollments->pluck('id'), SeatNumber::scopeForComponent($sheet->component), $user->hasGlobalAccessScope());
        $rows = [];
        foreach ($enrollments as $e) {
            $student = $students[$e->student_id] ?? null;
            if ($student !== null) {
                $rows[] = ['name' => $student->full_name, 'academic_number' => $student->academic_number, 'seat_number' => $seats[$e->id] ?? null];
            }
        }
        // roll call goes by seat number; the teacher's sheet by name
        usort($rows, $kind === 'roll_call'
            ? fn ($a, $b) => [(string) $a['seat_number'], (string) $a['name']] <=> [(string) $b['seat_number'], (string) $b['name']]
            : fn ($a, $b) => SeatNumberGenerator::compareNames($a['name'], $b['name']));
        foreach ($rows as $i => &$row) {
            $row = ['index' => $i + 1] + $row;
        }
        unset($row);

        $branch = Branch::withoutGlobalScopes()->find($sheet->branch_id);
        $context = [
            'subject' => Subject::find($sheet->subject_id)?->nameIn($sheet->academic_year_id),
            'level' => StudyYear::find($sheet->study_level_id)?->name,
            'year' => AcademicYear::find($sheet->academic_year_id)?->name,
            'branch' => $branch?->name,
            'period' => SheetReviewPrintBuilder::PERIODS[$sheet->period_key] ?? '',
            'round' => SheetReviewPrintBuilder::ROUNDS[$sheet->round] ?? '',
        ];
        if ($kind === 'coursework_detail') {
            $context['teacher'] = $sheet->teacher_name; // the layout adds the teacher's signature when this key is present
            // Institute sheet (14 Dec): daily activities and written tests, half of the coursework each (2.5 + 2.5 of 5, 5 + 5 of 10).
            $maxes = $this->maxima($marks);
            $max = $maxes->count() === 1 ? $maxes->first() : null; // no single maximum on the sheet: headers without numbers
            $fmt = fn (float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
            $context['work_label'] = $sheet->component === MarkSheet::COMPONENT_PERIOD ? 'مجموع أعمال الفترة' : 'مجموع الأعمال';
            $context['work_max'] = $max === null ? '' : '(من ' . $fmt($max) . ')';
            $context['part_max'] = $max === null ? '' : '(من ' . $fmt($max / 2) . ')';
        }
        $payload = [
            'title' => $title,
            'header' => $this->header($type, $branch?->name),
            'context' => $context,
            'rows' => $rows, 'total' => count($rows),
            'blank_signatures' => $kind === 'roll_call' ? ['المراقب'] : [],
            'signatories' => $this->signatories('mark_sheet', (int) $sheet->branch_id),
            'printed_at' => InstituteClock::show(now(), 'Y/m/d H:i'), 'printed_by' => $user->name,
        ];

        $this->audit($user, (int) $sheet->branch_id, $kind . ':' . $sheet->id, 'طباعة ' . $title, [
            'sheet' => strtoupper($kind), 'mark_sheet_id' => $sheet->id, 'rows' => count($rows),
        ]);

        return $payload;
    }

    /**
     * Exam-control prints (feature 011). ExamControlSheets builds the pages; the header, the director's signature and the audit
     * entry are the same as every operational sheet.
     *
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $pages
     * @return array<string, mixed>
     */
    public function examControl(User $user, int $branchId, string $doc, string $title, array $context, array $pages, string $entityId): array
    {
        $type = DocumentType::query()->where('code', 'SEAT_NUMBERS_LIST')->firstOrFail();
        $branch = Branch::withoutGlobalScopes()->find($branchId);
        $payload = [
            'doc' => $doc, 'title' => $title, 'header' => $this->header($type, $branch?->name),
            'context' => $context + ['branch' => $branch?->name], 'pages' => $pages,
            'signatories' => $this->signatories('seat_numbers_list', $branchId),
            'printed_at' => InstituteClock::show(now(), 'Y/m/d H:i'), 'printed_by' => $user->name,
        ];
        $this->audit($user, $branchId, $entityId, 'طباعة ' . $title, ['sheet' => 'EXAM_' . strtoupper($doc), 'pages' => count($pages)]);

        return $payload;
    }

    /** @return \Illuminate\Support\Collection<int, float> the different maximum marks of a sheet's cells */
    private function maxima($marks)
    {
        return $marks->pluck('max_value')->filter(fn ($v) => $v !== null)->map(fn ($v) => (float) $v)->unique()->sort()->values();
    }

    /** @param  \Illuminate\Support\Collection  $seats seat rows with their enrollment loaded */
    private function onlyMySeats($seats, User $user)
    {
        if (! $user->isSectionRestricted()) {
            return $seats;
        }

        return $seats->filter(fn ($seat) => $user->canSeeEnrollmentSection($seat->enrollment->department_id !== null ? (int) $seat->enrollment->department_id : null))->values();
    }

    /** A branch user prints only their own branch; a central user must name the branch. */
    private function resolveBranch(User $user, ?int $branchId): int
    {
        if (! $user->hasGlobalAccessScope()) {
            if ($branchId !== null && $branchId !== (int) $user->branch_id) {
                throw new DocumentActionRefused('WRONG_BRANCH', 'لا يمكنك طباعة قائمة فرع آخر.', 403);
            }

            return (int) $user->branch_id;
        }
        if ($branchId === null) {
            throw new DocumentActionRefused('BRANCH_REQUIRED', 'حدّد الفرع المطلوب طباعة قائمته.', 422);
        }

        return $branchId;
    }

    /** @return array{gov:string,ministry:string,department:string,institute:string} */
    private function header(DocumentType $type, ?string $branchName): array
    {
        $header = (array) ($type->publishedTemplate(null)?->config['header'] ?? []);

        return [
            'gov' => (string) ($header['gov_line'] ?? ''), 'ministry' => (string) ($header['ministry_line'] ?? ''),
            'department' => (string) ($header['department_line'] ?? ''),
            'institute' => trim(strtr((string) ($header['institute_line_template'] ?? ''), ['{branch_name}' => (string) $branchName]), ' -'),
        ];
    }

    /** @return array<int, array{title:string,name:string}> titles and names come from the server directory; an unset slot prints as a blank line */
    private function signatories(string $documentCode, ?int $branchId, array $slots = ['approved_by']): array
    {
        $directory = AdminSettingsService::getSignatoriesFor($documentCode, $branchId);
        $out = [];
        // by default the institute director is the only signature of these sheets
        foreach ($slots as $slot) {
            if (isset($directory[$slot])) {
                $out[] = ['title' => (string) $directory[$slot]['title'], 'name' => (string) $directory[$slot]['name']];
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $new */
    private function audit(User $user, ?int $branchId, string $entityId, string $description, array $new): void
    {
        $this->audit->record(new AuditRecord(
            eventType: self::EVENT, entityType: 'operational_sheet', entityId: $entityId, new: $new,
            actorId: $user->id, branchId: $branchId, description: $description,
        ));
    }
}
