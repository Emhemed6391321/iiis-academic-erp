<?php

namespace App\Services\Academic;

use App\Exceptions\Academic\RuleSetException;
use App\Models\Course;
use App\Models\RuleSetVersion;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Support\Facades\DB;
use Shuchkin\SimpleXLSX;
use Shuchkin\SimpleXLSXGen;

/**
 * The yearly courses and rules form (one Excel file per academic year). The template is filled from the rules of a
 * version; the import checks every row first and writes nothing unless all rows are valid. It adds the year's missing
 * courses and writes the rules into the DRAFT through RuleSetVersionService::saveRules. Nothing is published here.
 */
final class RulesFormImporter
{
    public const SHEET = 'المقررات';

    public const HELP_SHEET = 'تعليمات';

    public const HEADERS = [
        'المرحلة', 'رقم المقرر الرسمي', 'رمز المقرر', 'اسم المقرر', 'الشعبة', 'الساعات الأسبوعية', 'صفة القيد',
        'الدرجة العظمى', 'أعمال السنة', 'الامتحان', 'حد النجاح', 'الحد الأدنى للامتحان %',
        'الدرجة العظمى لامتحان الدور الثاني', 'حد الفترة الدورية', 'قابل للإعفاء',
    ];

    private const TYPE_LABELS = ['REGULAR' => 'منتظم', 'INTISAB' => 'انتساب'];

    private const MAX_ROWS = 2000;

    private const CEILING = 99999.99;

    /** Rule columns copied from a reference rule of the same level and enrollment type when the rule is new. */
    private const REFERENCE_FIELDS = [
        'term_scheme', 'combine_method', 'raise_points', 'raise_scope', 'raise_in_second_round',
        'exam_min_mode', 'exam_min_percent_bp', 'exam_min_rounding', 'exam_min_value', 'require_total_min', 'require_exam_min',
    ];

    /** Rule columns compared with the stored rule so only real changes are sent. */
    private const COMPARED_FIELDS = [
        'max_mark', 'min_mark', 'max_coursework', 'max_exam', 'max_period', 'exam_min_mode', 'exam_min_percent_bp', 'exam_min_rounding',
        'exam_min_value', 'require_exam_min', 'second_round_max_exam', 'is_exemptible', 'terms',
    ];

    public function __construct(
        private readonly RuleSetVersionService $versions,
        private readonly CourseCreator $courses,
        private readonly CourseSubjectLinker $linker,
        private readonly AuditLedger $ledger,
    ) {}

    public function fileName(RuleSetVersion $version): string
    {
        return 'نموذج-المقررات-' . $this->yearCode($version) . '.xlsx';
    }

    /** The template, filled with the current rules of the version joined with the year's courses. */
    public function template(RuleSetVersion $version): string
    {
        $yearId = $this->yearId($version);

        $rules = DB::table('subject_rules as r')
            ->join('study_years as y', 'y.id', '=', 'r.study_year_id')
            ->join('subjects as s', 's.id', '=', 'r.subject_id')
            ->where('r.rule_set_version_id', $version->id)
            ->orderBy('y.level_order')->orderBy('s.official_code')->orderBy('r.subject_id')->orderBy('r.enrollment_type')
            ->get(['r.*', 'y.level_order', 's.official_code', 's.default_name']);

        $courses = [];
        $departments = DB::table('departments')->pluck('name', 'id');
        foreach (Course::query()->forAcademicYear($yearId)->whereNotNull('subject_id')->orderBy('id')->get() as $course) {
            $courses[(int) $course->subject_id] ??= $course;
        }
        $yearNames = DB::table('subject_year_names')->where('academic_year_id', $yearId)->pluck('name', 'subject_id')->all();

        $rows = [array_map(static fn (string $h) => '<b><style bgcolor="#DCE6F5">' . $h . '</style></b>', self::HEADERS)];
        foreach ($rules as $rule) {
            $course = $courses[(int) $rule->subject_id] ?? null;
            $rows[] = [
                (int) $rule->level_order,
                $rule->official_code !== null ? (int) $rule->official_code : '',
                $course?->code ?? '',
                $course?->name ?? ($yearNames[$rule->subject_id] ?? $rule->default_name),
                $course ? ($departments[$course->department_id] ?? '') : '',
                $course ? (int) $course->weekly_hours : '',
                self::TYPE_LABELS[$rule->enrollment_type] ?? $rule->enrollment_type,
                $this->plain($rule->max_mark),
                $this->plain($rule->max_coursework),
                $this->plain($rule->max_exam),
                $this->plain($rule->min_mark),
                $rule->exam_min_mode === 'PERCENT' ? $this->plain($rule->exam_min_percent_bp / 100) : ($rule->exam_min_mode === 'NONE' ? 0 : ''),
                $this->plain($rule->second_round_max_exam),
                $this->plain($rule->max_period),
                $rule->is_exemptible ? 'نعم' : 'لا',
            ];
        }

        $xlsx = SimpleXLSXGen::fromArray($rows, self::SHEET)->rightToLeft()->setTitle('نموذج المقررات ' . $this->yearCode($version));
        $xlsx->freezePanes('A2');
        foreach ([8, 12, 12, 36, 24, 12, 10, 12, 12, 12, 12, 16, 20, 14, 12] as $i => $width) {
            $xlsx->setColWidth($i + 1, $width);
        }
        $xlsx->addSheet($this->helpRows(), self::HELP_SHEET)->rightToLeft();
        $xlsx->setColWidth(1, 28);
        $xlsx->setColWidth(2, 90);

        return (string) $xlsx;
    }

    /**
     * Checks the whole file, then writes it in one transaction.
     *
     * @return array{courses_added: int, rules_saved: int}
     *
     * @throws RuleSetException FORM_INVALID with [{row, message}] when any row is wrong (nothing is written)
     */
    public function import(RuleSetVersion $version, string $path, string $originalName): array
    {
        $version = RuleSetVersion::findOrFail($version->id);
        $yearId = $this->yearId($version);
        $this->assertEditable($version, $yearId);

        $sheet = $this->readSheet($path);
        $plan = $this->plan($version, $yearId, $sheet);
        if ($plan['errors'] !== []) {
            usort($plan['errors'], static fn (array $a, array $b) => $a['row'] <=> $b['row']);

            throw new RuleSetException('FORM_INVALID', 'لم يُحفظ شيء. صحّح الأخطاء ثم أعد الرفع.', $plan['errors']);
        }

        $hash = hash_file('sha256', $path);

        return DB::transaction(function () use ($version, $yearId, $plan, $originalName, $hash): array {
            $added = [];
            foreach ($plan['newCourses'] as $code => $course) {
                $created = $this->courses->create($yearId, $course['data'], $course['subject_id']);
                $added[] = $created->code;
            }

            $saved = 0;
            $payloads = $plan['rules'];
            foreach (array_chunk($payloads, RuleSetVersionService::MAX_BATCH, true) as $chunk) {
                $offsets = array_keys($chunk);
                try {
                    $result = $this->versions->saveRules($version, array_map(fn (array $p) => $p['attributes'], array_values($chunk)));
                } catch (RuleSetException $e) {
                    if ($e->codeName !== 'RULES_INVALID') {
                        throw $e;
                    }
                    throw new RuleSetException('FORM_INVALID', 'لم يُحفظ شيء. صحّح الأخطاء ثم أعد الرفع.', $this->mapBatchErrors($e->errors, $chunk, $offsets));
                }
                $saved += count($result);
            }

            $this->ledger->record(new AuditRecord(
                eventType: 'RULES_FORM_IMPORTED',
                entityType: 'rule_set_version',
                entityId: $version->id,
                description: 'استيراد نموذج المقررات والقواعد',
                payload: [
                    'file_name' => $originalName, 'sha256' => $hash, 'rows' => $plan['rowCount'],
                    'courses_added' => count($added), 'course_codes' => $added, 'rules_saved' => $saved,
                ],
            ));

            return ['courses_added' => count($added), 'rules_saved' => $saved];
        });
    }

    // ---------------------------------------------------------------------------------------------------------
    // reading

    /** @return array<int, array<int, string>> Excel row number => 15 cells (data rows only, blank rows skipped) */
    private function readSheet(string $path): array
    {
        $xlsx = SimpleXLSX::parse($path);
        if (! $xlsx) {
            throw new RuleSetException('FORM_UNREADABLE', 'تعذّر قراءة الملف. ارفع نموذج المقررات بصيغة xlsx.');
        }
        $index = 0;
        foreach ($xlsx->sheetNames() as $i => $name) {
            if (trim((string) $name) === self::SHEET) {
                $index = $i;
            }
        }
        $all = $xlsx->rows($index);
        $header = array_map(static fn ($c) => trim((string) $c), $all[0] ?? []);
        if (($header[0] ?? '') !== self::HEADERS[0] || ($header[2] ?? '') !== self::HEADERS[2]) {
            throw new RuleSetException('FORM_UNREADABLE', 'الملف ليس نموذج المقررات. نزّل النموذج من محرر القواعد واستعمله.');
        }

        $rows = [];
        foreach ($all as $i => $cells) {
            if ($i === 0) {
                continue;
            }
            $cells = array_map(static fn ($c) => trim((string) $c), array_pad(array_slice(array_values($cells), 0, count(self::HEADERS)), count(self::HEADERS), ''));
            if (implode('', $cells) === '') {
                continue;
            }
            $rows[$i + 1] = $cells;
        }
        if ($rows === []) {
            throw new RuleSetException('FORM_EMPTY', 'الملف لا يحتوي صفوف بيانات.');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new RuleSetException('FORM_TOO_LARGE', 'عدد الصفوف أكبر من المسموح (' . self::MAX_ROWS . ' صف).');
        }

        return $rows;
    }

    // ---------------------------------------------------------------------------------------------------------
    // checking (no writes)

    /**
     * @param  array<int, array<int, string>>  $sheet
     * @return array{errors: array<int, array{row: int, message: string}>, rules: array<int, array{row: int, attributes: array<string, mixed>}>, newCourses: array<string, array{data: array<string, mixed>, subject_id: int}>, rowCount: int}
     */
    private function plan(RuleSetVersion $version, int $yearId, array $sheet): array
    {
        $errors = [];
        $fail = static function (int $row, string $message) use (&$errors): void {
            $errors[] = ['row' => $row, 'message' => $message];
        };

        $levelIds = DB::table('study_years')->pluck('id', 'level_order')->map(fn ($v) => (int) $v)->all();
        $levelOfStudyYear = array_flip($levelIds);
        $departments = DB::table('departments')->pluck('id', 'name')->map(fn ($v) => (int) $v)->all();

        $subjectsByCode = [];
        $subjectLevel = [];
        foreach (DB::table('subjects')->get(['id', 'official_code', 'study_year_id']) as $s) {
            $subjectLevel[(int) $s->id] = (int) ($levelOfStudyYear[$s->study_year_id] ?? 0);
            if ($s->official_code !== null) {
                $subjectsByCode[(int) $s->official_code] = (int) $s->id;
            }
        }

        $codes = [];
        foreach ($sheet as $cells) {
            $codes[] = strtoupper($cells[2]);
        }
        // a course of the year, or one with no year (the store rule): its code cannot be created again
        $existing = [];
        foreach (Course::query()->where(fn ($q) => $q->where('academic_year_id', $yearId)->orWhereNull('academic_year_id'))
            ->whereIn(DB::raw('upper(code)'), array_values(array_unique(array_filter($codes))))->orderBy('id')->get() as $course) {
            $existing[strtoupper($course->code)] ??= $course;
        }

        $current = [];
        $byLevelType = [];
        foreach (DB::table('subject_rules as r')->join('study_years as y', 'y.id', '=', 'r.study_year_id')
            ->where('r.rule_set_version_id', $version->id)->orderBy('r.id')->get(['r.*', 'y.level_order']) as $rule) {
            $current[$rule->level_order . '.' . $rule->subject_id . '.' . $rule->enrollment_type] = $rule;
            $byLevelType[$rule->level_order . '.' . $rule->enrollment_type] ??= $rule;
        }

        $resolve = $this->linker->resolver();
        $seen = [];
        $codeSubject = [];
        $newCourses = [];
        $rules = [];

        foreach ($sheet as $row => $c) {
            $before = count($errors);
            $level = $this->int($c[0]);
            if ($level === null || $level < 1 || $level > 4) {
                $fail($row, 'المرحلة يجب أن تكون رقماً من 1 إلى 4.');
            } elseif (! isset($levelIds[$level])) {
                $fail($row, 'المرحلة غير معرّفة في النظام.');
            }

            $officialCode = null;
            if ($c[1] !== '') {
                $officialCode = $this->int($c[1]);
                if ($officialCode === null || $officialCode < 1) {
                    $fail($row, 'رقم المقرر الرسمي يجب أن يكون رقماً صحيحاً أو يُترك فارغاً.');
                }
            }

            $code = strtoupper($c[2]);
            if ($code === '') {
                $fail($row, 'رمز المقرر مطلوب.');
            } elseif (mb_strlen($code) > 20) {
                $fail($row, 'رمز المقرر أطول من 20 حرفاً.');
            }

            $name = $c[3];
            if ($name === '') {
                $fail($row, 'اسم المقرر مطلوب.');
            } elseif (mb_strlen($name) > 150) {
                $fail($row, 'اسم المقرر أطول من 150 حرفاً.');
            }

            $departmentId = $departments[$c[4]] ?? null;
            if ($c[4] === '') {
                $fail($row, 'الشعبة مطلوبة.');
            } elseif ($departmentId === null) {
                $fail($row, 'الشعبة غير موجودة؛ اكتب اسمها كما هو في النظام.');
            }

            $hours = $this->int($c[5]);
            if ($hours === null || $hours < 1 || $hours > 4) {
                $fail($row, 'الساعات الأسبوعية يجب أن تكون من 1 إلى 4.');
            }

            $type = array_search($c[6], self::TYPE_LABELS, true);
            if ($type === false) {
                $fail($row, 'صفة القيد يجب أن تكون «منتظم» أو «انتساب».');
                $type = null;
            }

            $max = $this->int($c[7]);
            if ($max === null || $max <= 0 || $max > self::CEILING) {
                $fail($row, 'الدرجة العظمى يجب أن تكون رقماً صحيحاً أكبر من صفر.');
            }
            $coursework = $this->int($c[8]);
            if ($coursework === null || $coursework < 0 || $coursework > self::CEILING) {
                $fail($row, 'أعمال السنة يجب أن تكون رقماً صحيحاً لا يقل عن صفر.');
            }
            $exam = $this->int($c[9]);
            if ($exam === null || $exam < 0 || $exam > self::CEILING) {
                $fail($row, 'الامتحان يجب أن يكون رقماً صحيحاً لا يقل عن صفر.');
            }
            if ($max !== null && $coursework !== null && $exam !== null && $coursework + $exam !== $max) {
                $fail($row, 'أعمال السنة مع الامتحان يجب أن تساوي الدرجة العظمى.');
            }
            if ($type === 'INTISAB' && $coursework !== null && $coursework > 0) {
                $fail($row, 'مقرر الانتساب لا أعمال سنة له؛ اكتب صفراً في أعمال السنة.');
            }

            $pass = $this->num($c[10]);
            if ($pass === null || $pass <= 0 || ($max !== null && $pass > $max)) {
                $fail($row, 'حد النجاح يجب أن يكون أكبر من صفر ولا يزيد على الدرجة العظمى.');
            }

            $examMin = null;
            if ($c[11] !== '') {
                $examMin = $this->num($c[11]);
                if ($examMin === null || $examMin < 0 || $examMin > 100) {
                    $fail($row, 'الحد الأدنى للامتحان % يجب أن يكون من 0 إلى 100 أو يُترك فارغاً.');
                    $examMin = null;
                }
            }

            $secondRound = null;
            if ($c[12] !== '') {
                $secondRound = $this->num($c[12]);
                if ($secondRound === null || $secondRound < 0 || $secondRound > self::CEILING) {
                    $fail($row, 'الدرجة العظمى لامتحان الدور الثاني يجب أن تكون رقماً لا يقل عن صفر أو تُترك فارغة.');
                    $secondRound = null;
                }
            }

            $period = null;
            if ($c[13] !== '') {
                $period = $this->num($c[13]);
                if ($period === null || $period < 0 || $period > self::CEILING) {
                    $fail($row, 'حد الفترة الدورية يجب أن يكون رقماً لا يقل عن صفر أو يُترك فارغاً.');
                    $period = null;
                }
            }

            $exemptible = false;
            if ($c[14] === 'نعم') {
                $exemptible = true;
            } elseif ($c[14] !== '' && $c[14] !== 'لا') {
                $fail($row, 'قابل للإعفاء يجب أن يكون «نعم» أو «لا» أو فارغاً.');
            }

            if (count($errors) > $before) {
                continue;
            }

            // subject: official number, else the year's course with this code, else the catalogue matcher
            $subjectId = null;
            if ($officialCode !== null) {
                $found = $subjectsByCode[$officialCode] ?? null;
                if ($found === null || $subjectLevel[$found] !== $level) {
                    $fail($row, 'رقم المقرر الرسمي غير صحيح أو لا يخص هذه المرحلة.');

                    continue;
                }
                $subjectId = $found;
            } else {
                $course = $existing[$code] ?? null;
                if ($course !== null && $course->subject_id !== null && ($subjectLevel[(int) $course->subject_id] ?? 0) === $level) {
                    $subjectId = (int) $course->subject_id;
                } else {
                    $match = $resolve($code, $level, $name);
                    if ($match['status'] === 'MATCHED') {
                        $subjectId = (int) $match['subject_id'];
                    }
                }
            }
            if ($subjectId === null) {
                $fail($row, 'لم يُعرف المقرر في دليل المقررات؛ اكتب رقمه الرسمي.');

                continue;
            }

            $key = $level . '.' . $subjectId . '.' . $type;
            if (isset($seen[$key])) {
                $fail($row, 'المقرر وصفة القيد مكرران؛ سبق ذكرهما في الصف ' . $seen[$key] . '.');

                continue;
            }
            $seen[$key] = $row;

            $existingCourse = $existing[$code] ?? null;
            if ($existingCourse !== null && $existingCourse->subject_id !== null && (int) $existingCourse->subject_id !== $subjectId) {
                $fail($row, 'رمز المقرر مستخدم لمقرر آخر في هذا العام.');

                continue;
            }
            if (isset($codeSubject[$code]) && $codeSubject[$code] !== $subjectId) {
                $fail($row, 'رمز المقرر مستخدم لمقرر آخر في هذا النموذج.');

                continue;
            }
            $codeSubject[$code] = $subjectId;

            // the rule: the stored one, else a reference rule of the same level and enrollment type
            $stored = $current[$key] ?? null;
            $reference = $stored ?? ($byLevelType[$level . '.' . $type] ?? null);
            if ($reference === null) {
                $fail($row, 'لا توجد قاعدة مرجعية لهذه المرحلة؛ نزّل القواعد الافتراضية أولاً.');

                continue;
            }

            $scheme = (string) $reference->term_scheme;
            if ($period !== null && $scheme !== 'PERIODS') {
                $fail($row, 'حد الفترة الدورية خاص بمقررات الفترات؛ اتركه فارغاً لهذا المقرر.');

                continue;
            }
            if ($scheme === 'SEMESTRAL' && $type !== 'INTISAB' && ($coursework % 2 !== 0 || $exam % 2 !== 0)) {
                $fail($row, 'مقرر بفصلين: أعمال السنة والامتحان يجب أن يقبلا القسمة على 2، أو عدّل التوزيع في المحرر.');

                continue;
            }

            $values = [
                'max_mark' => $max, 'min_mark' => $pass, 'max_coursework' => $coursework, 'max_exam' => $exam,
                'max_period' => $period, 'second_round_max_exam' => $secondRound, 'is_exemptible' => $exemptible,
                'terms' => $this->terms($scheme, $this->decodeTerms($reference->terms), $coursework, $exam, (string) $type),
            ];
            if ($examMin === null) {
                $values += [
                    'exam_min_mode' => $reference->exam_min_mode, 'exam_min_percent_bp' => $reference->exam_min_percent_bp,
                    'exam_min_rounding' => $reference->exam_min_rounding, 'exam_min_value' => $reference->exam_min_value,
                    'require_exam_min' => (bool) $reference->require_exam_min,
                ];
            } elseif ($examMin > 0) {
                $values += [
                    'exam_min_mode' => 'PERCENT', 'exam_min_percent_bp' => (int) round($examMin * 100),
                    'exam_min_rounding' => $reference->exam_min_rounding ?: 'NEAREST', 'exam_min_value' => null, 'require_exam_min' => true,
                ];
            } else {
                $values += [
                    'exam_min_mode' => 'NONE', 'exam_min_percent_bp' => null, 'exam_min_rounding' => null,
                    'exam_min_value' => null, 'require_exam_min' => false,
                ];
            }

            if ($stored !== null) {
                $changed = [];
                foreach (self::COMPARED_FIELDS as $field) {
                    if ($this->differs($field, $stored->{$field}, $values[$field])) {
                        $changed[$field] = $values[$field];
                    }
                }
                if ($changed === []) {
                    $this->planCourse($newCourses, $existing, $code, $name, $departmentId, $level, $levelIds, $hours, $subjectId);

                    continue;
                }
                $attributes = ['level' => $level, 'subject_id' => $subjectId, 'enrollment_type' => $type, 'row_version' => (int) $stored->row_version] + $changed;
            } else {
                $attributes = ['level' => $level, 'subject_id' => $subjectId, 'enrollment_type' => $type] + $values;
                foreach (self::REFERENCE_FIELDS as $field) {
                    if (! array_key_exists($field, $attributes)) {
                        $attributes[$field] = $this->castReference($field, $reference->{$field});
                    }
                }
            }
            $this->planCourse($newCourses, $existing, $code, $name, $departmentId, $level, $levelIds, $hours, $subjectId);
            $rules[$row] = ['row' => $row, 'attributes' => $attributes];
        }

        return ['errors' => $errors, 'rules' => $rules, 'newCourses' => $newCourses, 'rowCount' => count($sheet)];
    }

    /** @param array<string, array{data: array<string, mixed>, subject_id: int}> $newCourses */
    private function planCourse(array &$newCourses, array $existing, string $code, string $name, ?int $departmentId, int $level, array $levelIds, int $hours, int $subjectId): void
    {
        if (isset($existing[$code]) || isset($newCourses[$code])) {
            return;
        }
        $newCourses[$code] = [
            'data' => ['name' => $name, 'code' => $code, 'department_id' => $departmentId, 'study_year_id' => $levelIds[$level], 'weekly_hours' => $hours],
            'subject_id' => $subjectId,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $base
     * @return array<int, array<string, mixed>>
     */
    private function terms(string $scheme, array $base, int $coursework, int $exam, string $type = 'REGULAR'): array
    {
        $byKey = [];
        foreach ($base as $term) {
            $byKey[$term['key'] ?? ''] = $term;
        }
        $make = static fn (string $key, string $kind, string $label): array => ($byKey[$key] ?? []) + [
            'key' => $key, 'kind' => $kind, 'label' => $label, 'max_coursework' => null, 'max_exam' => null, 'min_total' => null, 'min_exam' => null,
        ];

        if ($scheme === 'SEMESTRAL') {
            $s1 = $make('S1', 'SEMESTER', 'الفصل الأول');
            $s2 = $make('S2', 'SEMESTER', 'الفصل الثاني');
            if ($type === 'INTISAB') {
                // an Intisab student sits one exam at the end of the year, out of the whole maximum: nothing in the first semester
                $s1['max_coursework'] = 0;
                $s1['max_exam'] = 0;
                $s2['max_coursework'] = 0;
                $s2['max_exam'] = $exam;

                return [$s1, $s2];
            }
            foreach ([&$s1, &$s2] as &$term) {
                $term['max_coursework'] = intdiv($coursework, 2);
                $term['max_exam'] = intdiv($exam, 2);
            }
            unset($term);

            return [$s1, $s2];
        }
        if ($scheme === 'PERIODS') {
            $final = $make('FINAL', 'EXAM', 'الامتحان النهائي');
            $final['max_exam'] = $exam;

            return [$make('P1', 'PERIOD', 'الفترة الأولى'), $make('P2', 'PERIOD', 'الفترة الثانية'), $final];
        }
        $year = $make('Y', 'YEAR', 'السنة');
        $year['max_coursework'] = $coursework;
        $year['max_exam'] = $exam;

        return [$year];
    }

    // ---------------------------------------------------------------------------------------------------------
    // helpers

    /** @return array<int, array<string, mixed>> */
    private function decodeTerms(mixed $terms): array
    {
        $decoded = is_string($terms) ? json_decode($terms, true) : $terms;

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
    }

    private function castReference(string $field, mixed $value): mixed
    {
        if (in_array($field, ['raise_in_second_round', 'require_total_min', 'require_exam_min'], true)) {
            return (bool) $value;
        }
        if ($field === 'exam_min_percent_bp') {
            return $value === null ? null : (int) $value;
        }

        return $value;
    }

    private function differs(string $field, mixed $stored, mixed $new): bool
    {
        if ($field === 'terms') {
            return $this->canonical($this->decodeTerms($stored)) !== $this->canonical($new);
        }
        if (is_bool($new) || in_array($field, ['is_exemptible', 'require_exam_min', 'require_total_min'], true)) {
            return (bool) $stored !== (bool) $new;
        }
        if ($stored === null || $new === null) {
            return $stored !== $new;
        }
        if (is_numeric($stored) && is_numeric($new)) {
            return abs((float) $stored - (float) $new) > 0.0000001;
        }

        return (string) $stored !== (string) $new;
    }

    /** @param array<int, array<string, mixed>> $terms */
    private function canonical(array $terms): string
    {
        $out = [];
        foreach ($terms as $term) {
            ksort($term);
            foreach ($term as $k => $v) {
                if (is_numeric($v) && ! is_string($v)) {
                    $term[$k] = (float) $v;
                } elseif (is_string($v) && is_numeric($v)) {
                    $term[$k] = (float) $v;
                }
            }
            $out[] = $term;
        }

        return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param  array<int, array<string, string>>  $errors  batch findings with paths like rules.{index}.{field}
     * @param  array<int|string, array{row: int, attributes: array<string, mixed>}>  $chunk
     * @param  array<int, int|string>  $offsets
     * @return array<int, array{row: int, message: string}>
     */
    private function mapBatchErrors(array $errors, array $chunk, array $offsets): array
    {
        $out = [];
        foreach ($errors as $error) {
            $row = 0;
            if (preg_match('/^rules\.(\d+)/', (string) ($error['path'] ?? ''), $m) === 1 && isset($offsets[(int) $m[1]])) {
                $row = (int) $chunk[$offsets[(int) $m[1]]]['row'];
            }
            $out[] = ['row' => $row, 'message' => (string) ($error['message'] ?? 'قيمة غير صالحة.') . (! empty($error['cell']) ? ' (' . $error['cell'] . ')' : '')];
        }

        return $out;
    }

    private function assertEditable(RuleSetVersion $version, int $yearId): void
    {
        if (ClosedYearGuard::isClosed($yearId)) {
            throw new RuleSetException(ClosedYearGuard::CODE, ClosedYearGuard::MESSAGE);
        }
        if ($version->status === RuleSetVersion::FROZEN) {
            throw new RuleSetException('FROZEN_IMMUTABLE', 'الإصدار مجمّد بعد الاعتماد المركزي ولا يقبل أي تعديل.');
        }
        if ($version->status !== RuleSetVersion::DRAFT) {
            throw new RuleSetException('VERSION_NOT_EDITABLE', 'الإصدار منشور ولا يُعدَّل مباشرة؛ اسحبه إلى مسودة أو أنشئ إصداراً جديداً.');
        }
    }

    private function yearId(RuleSetVersion $version): int
    {
        return (int) $version->ruleSet()->value('academic_year_id');
    }

    private function yearCode(RuleSetVersion $version): string
    {
        return (string) DB::table('academic_years')->where('id', $this->yearId($version))->value('code');
    }

    private function plain(mixed $value): int|float|string
    {
        if ($value === null || $value === '') {
            return '';
        }
        $float = (float) $value;

        return abs($float - round($float)) < 0.0000001 ? (int) round($float) : round($float, 2);
    }

    private function num(mixed $value): ?float
    {
        $text = trim(strtr((string) $value, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.', '٬' => '']));
        if ($text === '' || ! is_numeric($text)) {
            return null;
        }

        return (float) $text;
    }

    private function int(mixed $value): ?int
    {
        $number = $this->num($value);
        if ($number === null || abs($number - round($number)) > 0.0000001) {
            return null;
        }

        return (int) round($number);
    }

    /** @return array<int, array<int, string>> */
    private function helpRows(): array
    {
        $head = static fn (string $t): string => '<b><style bgcolor="#DCE6F5">' . $t . '</style></b>';

        return [
            [$head('العمود'), $head('الشرح')],
            ['عن النموذج', 'نموذج واحد لكل عام دراسي. كل صف مقرر واحد بصفة قيد واحدة. لا تغيّر عناوين الأعمدة ولا اسم الورقة الأولى.'],
            ['المرحلة', 'رقم المرحلة من 1 إلى 4. مطلوب.'],
            ['رقم المقرر الرسمي', 'الرقم الرسمي للمقرر في دليل المقررات. اتركه فارغاً إن كان رمز المقرر واسمه كافيين لتعريفه. اكتبه إن ظهر خطأ «لم يُعرف المقرر».'],
            ['رمز المقرر', 'رمز المقرر في هذا العام، حتى 20 حرفاً. مطلوب. إن لم يكن للعام مقرر بهذا الرمز أُضيف إلى المنهج.'],
            ['اسم المقرر', 'اسم المقرر. مطلوب. يُستعمل عند إضافة مقرر جديد فقط.'],
            ['الشعبة', 'اسم الشعبة مكتوباً كما هو في النظام. مطلوب.'],
            ['الساعات الأسبوعية', 'رقم من 1 إلى 4. مطلوب. يُستعمل عند إضافة مقرر جديد فقط.'],
            ['صفة القيد', 'اكتب «منتظم» أو «انتساب». مطلوب. للمقرر الواحد صف لكل صفة.'],
            ['الدرجة العظمى', 'درجة المقرر الكاملة، رقم صحيح أكبر من صفر.'],
            ['أعمال السنة', 'درجة أعمال السنة، رقم صحيح. اكتب صفراً لمقرر الانتساب.'],
            ['الامتحان', 'درجة الامتحان، رقم صحيح. مجموع أعمال السنة والامتحان يساوي الدرجة العظمى.'],
            ['حد النجاح', 'أقل درجة للنجاح في المقرر. أكبر من صفر ولا تزيد على الدرجة العظمى.'],
            ['الحد الأدنى للامتحان %', 'نسبة من درجة الامتحان لا ينجح من دونها الطالب، من 0 إلى 100. اتركه فارغاً لإبقاء القاعدة كما هي. اكتب 0 لإلغاء الحد.'],
            ['الدرجة العظمى لامتحان الدور الثاني', 'أعلى درجة يأخذها الطالب في امتحان الدور الثاني. اتركه فارغاً إن لم يكن للمقرر سقف خاص.'],
            ['حد الفترة الدورية', 'أعلى درجة للفترة الدورية الواحدة. لمقررات الفترات فقط، ويُترك فارغاً لغيرها.'],
            ['قابل للإعفاء', 'اكتب «نعم» إن كان المقرر يُعفى منه الطالب، وإلا «لا» أو اتركه فارغاً.'],
            ['بعد الرفع', 'يُضاف إلى المنهج ما ينقص العام من مقررات، وتُكتب القواعد في مسودة العام. لا يُنشر شيء تلقائياً: راجع القواعد في المحرر ثم انشرها.'],
            ['عند وجود خطأ', 'لا يُحفظ شيء. يظهر رقم الصف في الملف وسبب الخطأ. صحّح الصفوف المذكورة وأعد الرفع.'],
            ['مقررات الفصلين', 'أعمال السنة والامتحان يوزعان مناصفة على الفصلين، فيجب أن يكون كل منهما عدداً زوجياً.'],
        ];
    }
}
