<?php

namespace App\Services\Marks;

use App\Contracts\Marks\MarksAuditor;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Marks\SeatNumber;
use App\Models\Marks\SeatNumberPattern;
use App\Models\StudyYear;
use App\Models\User;
use App\Services\Audit\AuditRecord;
use App\Services\Safety\SerialNumberAllocator;
use App\Support\Database\BusyRetry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Seat number issuing (US6, research R8, INTEGRATION 4.10). seat_numbers is authoritative; student_enrollments.seat_number
 * is a mirror written ONLY here (latest issued number).
 *
 * Pattern tokens: {branch_code} = branches.exam_center_code (BRANCH scope only; a branch without a code is refused with
 * a clear message, a code is never invented), {level} = study level order, {year} = last two digits of the academic
 * year's start year, {seq:N} = zero padded sequence, {section} = department code.
 *
 * Idempotent: only active enrollments that hold no number of that scope are numbered, in normalised-Arabic-name order
 * (so the alphabetical order is real only on the first run; later arrivals take the next numbers). Each (branch, level)
 * runs as one short IMMEDIATE transaction; every number goes through SerialNumberAllocator::issueInt (unique index + retry,
 * no row locks) and the SEAT_ISSUED audit entries are written in the same transaction (a failing audit rolls it back).
 */
class SeatNumberGenerator
{
    public const DEFAULT_PATTERNS = [
        SeatNumber::SCOPE_BRANCH => '{branch_code}{level}{seq:3}',
        SeatNumber::SCOPE_CENTRAL => '{level}{seq:5}',
    ];

    /** The diploma level (level_order) that the central numbering covers. */
    public const DIPLOMA_LEVEL_ORDER = 3;

    private const TOKENS = ['branch_code', 'level', 'year', 'section'];

    private const MAX_LENGTH = 30;

    public function __construct(
        private readonly MarksAuditor $auditor,
        private readonly SerialNumberAllocator $allocator,
    ) {}

    // ------------------------------------------------------------------ patterns

    /** Stored pattern, or the default when the year has none yet (never writes). */
    public function patternView(int $yearId, string $scope): array
    {
        $row = SeatNumberPattern::where('academic_year_id', $yearId)->where('scope', $scope)->first();

        return [
            'academic_year_id' => $yearId,
            'scope' => $scope,
            'pattern' => $row?->pattern ?? self::DEFAULT_PATTERNS[$scope],
            'sort_mode' => $row?->sort_mode ?? SeatNumberPattern::SORT_NAME_ALPHA,
            'is_default' => $row === null,
            'locked' => (bool) $row?->isLocked(),
            'locked_at' => $row?->locked_at?->toIso8601String(),
        ];
    }

    /** @return string|null the Arabic reason the pattern is invalid, or null when it is acceptable */
    public function patternError(string $pattern, string $scope): ?string
    {
        if (preg_match_all('/\{seq:(\d+)\}/', $pattern, $m) !== 1 || (int) $m[1][0] < 1 || (int) $m[1][0] > 10) {
            return 'يجب أن يحتوي النمط على {seq:N} مرة واحدة فقط (N بين 1 و10) لتسلسل الرقم.';
        }
        $rest = preg_replace('/\{seq:\d+\}/', '', $pattern);
        preg_match_all('/\{([^{}]*)\}/', $rest, $tokens);
        foreach ($tokens[1] as $token) {
            if (! in_array($token, self::TOKENS, true)) {
                return "الرمز {{$token}} غير معروف. الرموز المتاحة: {branch_code} {level} {year} {seq:N} {section}.";
            }
        }
        if (preg_match('/[{}]/', preg_replace('/\{[^{}]*\}/', '', $pattern))) {
            return 'أقواس النمط غير متوازنة.';
        }
        if (preg_match('/[^\p{L}\p{N}{}:\-_\/]/u', $pattern)) {
            return 'النمط يقبل الحروف والأرقام والرموز - _ / فقط.';
        }
        if ($scope === SeatNumber::SCOPE_BRANCH && ! str_contains($pattern, '{branch_code}')) {
            return 'نمط أرقام الفروع يجب أن يتضمن {branch_code} (رمز مركز الامتحان) كي لا يتكرر الرقم بين فرعين.';
        }
        if ($scope === SeatNumber::SCOPE_CENTRAL && str_contains($pattern, '{branch_code}')) {
            return 'نمط الأرقام المركزية للدبلوم لا يتضمن {branch_code} لأن الترقيم واحد على مستوى العام.';
        }
        if (mb_strlen($pattern) > 80) {
            return 'النمط أطول من 80 حرفاً.';
        }

        return null;
    }

    public function savePattern(User $actor, int $yearId, string $scope, string $pattern, ?string $sortMode = null): SeatNumberPattern
    {
        $error = $this->patternError($pattern, $scope);
        if ($error !== null) {
            throw ValidationException::withMessages(['pattern' => $error]);
        }

        return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $yearId, $scope, $pattern, $sortMode): SeatNumberPattern {
            $row = SeatNumberPattern::where('academic_year_id', $yearId)->where('scope', $scope)->first();
            if ($row?->isLocked()) {
                throw ValidationException::withMessages(['pattern' => 'النمط مقفل لأن أرقام جلوس صدرت بهذا العام. الأرقام الصادرة لا تتغير.']);
            }
            $old = $row?->pattern;
            $row ??= new SeatNumberPattern(['academic_year_id' => $yearId, 'scope' => $scope, 'sort_mode' => SeatNumberPattern::SORT_NAME_ALPHA]);
            $row->fill(['pattern' => $pattern, 'updated_by' => $actor->id]);
            if ($sortMode !== null) {
                $row->sort_mode = $sortMode;
            }
            $row->save();

            $this->auditor->record(new AuditRecord(
                eventType: 'SEAT_ISSUED',
                entityType: 'seat_number_pattern',
                entityId: $row->id,
                old: ['pattern' => $old],
                new: ['pattern' => $pattern],
                actorId: $actor->id,
                description: 'تعديل نمط أرقام الجلوس (' . ($scope === SeatNumber::SCOPE_CENTRAL ? 'مركزي' : 'الفروع') . ')',
                payload: ['action' => 'pattern_changed', 'scope' => $scope, 'academic_year_id' => $yearId],
            ));

            return $row;
        }));
    }

    // ------------------------------------------------------------------ issuing

    /** @return array{issued:int, already_numbered:int, total:int, pattern:string} */
    public function generateForBranch(User $actor, int $branchId, int $yearId, int $levelId): array
    {
        $branch = Branch::withoutGlobalScopes()->findOrFail($branchId);
        $level = StudyYear::findOrFail($levelId);
        $year = AcademicYear::findOrFail($yearId);
        $pattern = $this->ensurePattern($actor, $yearId, SeatNumber::SCOPE_BRANCH);

        if (str_contains($pattern->pattern, '{branch_code}') && $branch->exam_center_code === null) {
            throw ValidationException::withMessages(['branch' => "لا يوجد رمز مركز امتحان للفرع «{$branch->name}». أدخل الرمز يدوياً من شاشة «دليل الفروع» (تعديل بيانات الفرع › رمز مركز الامتحان) ثم أعد توليد أرقام الجلوس."]);
        }

        return $this->issueBatch($actor, $year, $pattern, SeatNumber::SCOPE_BRANCH, $branch, $level);
    }

    /** @return array{issued:int, already_numbered:int, total:int, pattern:string} */
    public function generateCentral(User $actor, int $yearId, ?int $levelId = null): array
    {
        $year = AcademicYear::findOrFail($yearId);
        $level = $levelId !== null ? StudyYear::findOrFail($levelId) : StudyYear::where('level_order', self::DIPLOMA_LEVEL_ORDER)->first();
        if ($level === null || (int) $level->level_order !== self::DIPLOMA_LEVEL_ORDER) {
            throw ValidationException::withMessages(['level' => 'الترقيم المركزي خاص بمرحلة الدبلوم فقط.']);
        }
        $pattern = $this->ensurePattern($actor, $yearId, SeatNumber::SCOPE_CENTRAL);

        return $this->issueBatch($actor, $year, $pattern, SeatNumber::SCOPE_CENTRAL, null, $level);
    }

    /** Marks the central numbers as sent to the branches (FR-027); returns how many were newly sent. */
    public function sendCentral(User $actor, int $yearId): int
    {
        return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $yearId): int {
            $query = SeatNumber::withoutGlobalScopes()->where('academic_year_id', $yearId)
                ->where('scope', SeatNumber::SCOPE_CENTRAL)->whereNull('sent_to_branch_at');
            $count = (clone $query)->count();
            if ($count === 0) {
                return 0;
            }
            $query->update(['sent_to_branch_at' => now()]);
            $this->auditor->record(new AuditRecord(
                eventType: 'SEAT_ISSUED',
                entityType: 'seat_batch',
                entityId: "central:{$yearId}",
                new: ['sent_to_branches' => $count],
                actorId: $actor->id,
                description: 'إرسال أرقام جلوس الدبلوم المركزية إلى الفروع',
                payload: ['action' => 'sent_to_branches', 'academic_year_id' => $yearId],
            ));

            return $count;
        }));
    }

    private function ensurePattern(User $actor, int $yearId, string $scope): SeatNumberPattern
    {
        $row = SeatNumberPattern::where('academic_year_id', $yearId)->where('scope', $scope)->first();
        if ($row !== null) {
            return $row;
        }

        // A year created after the default-pattern migration has none: create the default lazily and say so.
        // US8 (T087): not persisted here. The default is saved by issueBatch inside the same transaction as the audited numbers,
        // so a failed audit (or a failed batch) leaves no unaudited pattern row behind.
        return new SeatNumberPattern([
            'academic_year_id' => $yearId, 'scope' => $scope, 'pattern' => self::DEFAULT_PATTERNS[$scope],
            'sort_mode' => SeatNumberPattern::SORT_NAME_ALPHA, 'updated_by' => $actor->id,
        ]);
    }

    private function issueBatch(User $actor, AcademicYear $year, SeatNumberPattern $pattern, string $scope, ?Branch $branch, StudyYear $level): array
    {
        $branchKey = $branch?->id ?? 0;
        $perLevelSequence = str_contains($pattern->pattern, '{level}');

        return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $year, $pattern, $scope, $branch, $level, $branchKey, $perLevelSequence): array {
            $base = DB::table('student_enrollments as e')
                ->join('students as s', 's.id', '=', 'e.student_id')
                ->leftJoin('departments as d', 'd.id', '=', 'e.department_id')
                ->where('e.academic_year_id', $year->id)->where('e.study_year_id', $level->id)
                ->where('e.annual_status', 'ENROLLED')->whereNull('e.voided_at')->whereNull('e.import_voided_at')->whereNull('s.import_voided_at');
            if ($branch !== null) {
                $base->where('e.branch_id', $branch->id);
            } else {
                $base->whereNotIn('e.branch_id', Branch::trialIds()); // a central number is never reused, so trial students must not take one
            }
            $total = (clone $base)->count();

            $rows = (clone $base)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('seat_numbers as sn')->whereColumn('sn.enrollment_id', 'e.id')->where('sn.scope', $scope))
                ->get(['e.id', 'e.branch_id', 'e.department_id', 's.first_name', 's.father_name', 's.grandfather_name', 's.family_name', 'd.code as section_code'])
                ->all();
            $rows = $this->sortByArabicName($rows);

            $exam = $branch?->exam_center_code;
            $records = [];
            foreach ($rows as $row) {
                $this->allocator->issueInt(
                    fn () => DB::table('seat_numbers')->where('academic_year_id', $year->id)->where('branch_key', $branchKey)
                        ->where(fn ($q) => $q->where('scope', $scope)->orWhere('scope', 'like', SeatNumber::RETIRED_PREFIX . '%')) // a moved student's number is not reused
                        ->when($perLevelSequence, fn ($q) => $q->where('study_level_id', $level->id)),
                    'sequence',
                    function (int $sequence) use ($row, $year, $level, $scope, $branchKey, $pattern, $exam, $actor, &$records): void {
                        $number = $this->render($pattern->pattern, $sequence, $exam, (int) $level->level_order, $year, (string) ($row->section_code ?? ''));
                        $now = now();
                        $id = DB::table('seat_numbers')->insertGetId([
                            'academic_year_id' => $year->id, 'scope' => $scope, 'branch_id' => $row->branch_id, 'branch_key' => $branchKey,
                            'study_level_id' => $level->id, 'enrollment_id' => $row->id, 'sequence' => $sequence, 'seat_number' => $number,
                            'issued_by' => $actor->id, 'issued_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                        ]);
                        DB::table('student_enrollments')->where('id', $row->id)->update(['seat_number' => $number]);
                        $records[$row->id] = new AuditRecord(
                            eventType: 'SEAT_ISSUED',
                            entityType: 'seat_number',
                            entityId: "enrollment:{$row->id}/seat:{$id}",
                            new: ['seat_number' => $number, 'sequence' => $sequence, 'scope' => $scope],
                            actorId: $actor->id,
                            branchId: (int) $row->branch_id,
                        );
                    },
                );
            }

            foreach (array_chunk(array_values($records), 500) as $chunk) {
                $this->auditor->recordMany($chunk);
            }
            if ($records !== []) {
                if (! $pattern->exists) {
                    $pattern->save(); // the lazy default, persisted together with the numbers it produced
                }
                SeatNumberPattern::whereKey($pattern->id)->whereNull('locked_at')->update(['locked_at' => now()]);
            }

            return ['issued' => count($records), 'already_numbered' => $total - count($records), 'total' => $total, 'pattern' => $pattern->pattern];
        }));
    }

    private function render(string $pattern, int $sequence, ?int $examCode, int $levelOrder, AcademicYear $year, string $section): string
    {
        $number = preg_replace_callback('/\{seq:(\d+)\}/', fn ($m) => str_pad((string) $sequence, (int) $m[1], '0', STR_PAD_LEFT), $pattern);
        $number = strtr($number, [
            '{branch_code}' => (string) $examCode,
            '{level}' => (string) $levelOrder,
            '{year}' => substr((string) ($year->start_date?->format('Y') ?? ''), -2),
            '{section}' => $section,
        ]);
        if (mb_strlen($number) > self::MAX_LENGTH) {
            throw ValidationException::withMessages(['pattern' => 'رقم الجلوس الناتج أطول من ' . self::MAX_LENGTH . ' حرفاً. اختصر النمط.']);
        }

        return $number;
    }

    // ------------------------------------------------------------------ Arabic ordering

    /** @param array<int, object> $rows */
    private function sortByArabicName(array $rows): array
    {
        $keyed = array_map(fn ($r) => [implode(' ', array_filter([$r->first_name, $r->father_name, $r->grandfather_name, $r->family_name])), $r], $rows);
        usort($keyed, fn (array $a, array $b): int => self::compareNames($a[0], $b[0]) ?: $a[1]->id <=> $b[1]->id);

        return array_map(fn ($k) => $k[1], $keyed);
    }

    /** Arabic alphabetical order of two full names with the spelling variants folded; the mark sheets use it too. */
    public static function compareNames(?string $a, ?string $b): int
    {
        static $collator = false;
        if ($collator === false) {
            $collator = class_exists(\Collator::class) ? new \Collator('ar') : null;
        }
        [$a, $b] = [self::normaliseName((string) $a), self::normaliseName((string) $b)];

        return $collator ? $collator->compare($a, $b) : strcmp($a, $b);
    }

    /** Folds diacritics, tatweel and the hamza / ta marbuta / alef maqsura variants so that spelling does not change the order. */
    public static function normaliseName(string $name): string
    {
        $name = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $name);
        $name = strtr($name, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي']);

        return trim(preg_replace('/\s+/u', ' ', $name));
    }
}
