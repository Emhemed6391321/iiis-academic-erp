<?php

namespace App\Services\Registration;

use App\Models\AcademicYear;
use App\Models\AdministrativeRequest;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Import\LegacyStudyNumber;
use App\Models\Student;
use App\Models\StudyYear;
use App\Models\User;
use App\Services\AcademicNumberGeneratorService;
use App\Services\AdministrativeRequestService;
use App\Services\AdmissionRulesService;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Temporary bulk entry of second- and third-year students and first-year repeaters (general manager only) from one Excel or
 * CSV file. New first-year students stay on the registration form, and an exhausted, suspended or graduate one is refused.
 *
 * Each row goes through the checks of the registration form: the field formats, the mandatory fields set in the registration
 * requirements, the national ID (gender from its first digit), one file per identity, and the admission age rule. The age is
 * judged on the date the student entered the first year (reference date minus one year per level above the first, and one more
 * for a repeater), because the student was admitted then. An approved age exception for the same identity waives the age rule, as in
 * the form. The grade-level reason (entry above the first year) is waived: that is the purpose of this screen.
 *
 * A valid row is enrolled like a direct registration: academic number, audit row, computer exemption and the yearly enrollment
 * row (student_enrollments) of the current academic year, so the marks screens list the student. Non-Libyan students and files
 * that need documents stay on the registration form. Rows are independent: a bad row is reported and the others still go in.
 */
class ContinuingStudentImportService
{
    public const MAX_ROWS = 2000;

    public const LEVELS = [1, 2, 3];

    /** Codes of the old system that are not imported (1 = new, 2 = repeater are). An exceptional year needs its own request. */
    private const OLD_STATUS_CODES = ['3' => 'استثنائي', '4' => 'استنفذ', '6' => 'موقوف', '7' => 'خريج'];

    public const DEFAULT_HEALTH = 'سليم ومعافى';

    /** Columns of the template, in order. Headers are the system's own field names (RegistrationRequirementsRepository::FIELD_CATALOG). */
    public const COLUMNS = [
        'national_id' => ['label' => 'الرقم الوطني', 'required' => true, 'note' => '12 رقماً. يبدأ بـ 1 للذكر و2 للأنثى.'],
        'first_name' => ['label' => 'الاسم الأول', 'required' => true, 'note' => ''],
        'father_name' => ['label' => 'اسم الأب', 'required' => true, 'note' => ''],
        'grandfather_name' => ['label' => 'اسم الجد', 'required' => true, 'note' => ''],
        'family_name' => ['label' => 'اللقب', 'required' => true, 'note' => ''],
        'mother_name' => ['label' => 'اسم الأم', 'required' => true, 'note' => 'الاسم الكامل.'],
        'gender' => ['label' => 'الجنس', 'required' => false, 'note' => 'ذكر أو أنثى. إن تُرك فارغاً يُؤخذ من الرقم الوطني.'],
        'birth_date' => ['label' => 'تاريخ الميلاد', 'required' => true, 'note' => 'سنة-شهر-يوم مثل 2007-03-15، أو يوم/شهر/سنة مثل 15/03/2007.'],
        'birth_place' => ['label' => 'مكان الميلاد', 'required' => true, 'note' => ''],
        'phone' => ['label' => 'رقم الهاتف', 'required' => true, 'note' => 'هاتف الطالب.'],
        'guardian_phone' => ['label' => 'هاتف ولي الأمر', 'required' => true, 'note' => ''],
        'guardian_name' => ['label' => 'اسم ولي الأمر', 'required' => false, 'note' => ''],
        'guardian_relationship' => ['label' => 'صلة القرابة', 'required' => false, 'note' => 'مثل: أب، أم، أخ.'],
        'address' => ['label' => 'العنوان', 'required' => false, 'note' => ''],
        'branch' => ['label' => 'الفرع', 'required' => true, 'note' => 'اسم الفرع كما في ورقة «القوائم».'],
        'department' => ['label' => 'الشعبة', 'required' => true, 'note' => 'اسم الشعبة كما في ورقة «القوائم».'],
        'study_year' => ['label' => 'السنة الدراسية', 'required' => true, 'note' => 'السنة الثانية أو السنة الثالثة، أو السنة الأولى للمعيد فقط.'],
        'study_type' => ['label' => 'صفة القيد', 'required' => true, 'note' => 'نظامي أو انتساب.'],
        'entry_status' => ['label' => 'حالة القيد', 'required' => false, 'note' => 'مستجد أو معيد، أو رمزهما 1 و2. إن تُرك فارغاً يُعد الطالب مستجداً. المعيد في السنة الأولى تُكتب حالته «معيد». الاستثنائي والمستنفذ والموقوف والخريج لا يُستوردون.'],
        'legacy_number' => ['label' => 'رقم القيد السابق', 'required' => false, 'note' => 'رقم الطالب في السجلات الورقية أو المنظومة السابقة، إن وُجد. يُحفظ مع ملفه ويُبحث به.'],
        'ministry_student_id' => ['label' => 'رقم قيد وزارة التعليم', 'required' => false, 'note' => ''],
        'email' => ['label' => 'البريد الإلكتروني', 'required' => false, 'note' => ''],
        'blood_type' => ['label' => 'فصيلة الدم', 'required' => false, 'note' => 'مثل: O+ أو A-.'],
        'health_status' => ['label' => 'الحالة الصحية', 'required' => false, 'note' => 'إن تُرك فارغاً يُكتب «سليم ومعافى».'],
        'notes' => ['label' => 'ملاحظات', 'required' => false, 'note' => ''],
    ];

    /** Other spellings accepted in a header row (after normalization). */
    private const HEADER_ALIASES = [
        'رقم الهوية' => 'national_id', 'الرقم الوطني للطالب' => 'national_id',
        'الاسم' => 'first_name', 'اسم الطالب' => 'first_name',
        'اسم العائلة' => 'family_name', 'العائلة' => 'family_name',
        'النوع' => 'gender',
        'محل الميلاد' => 'birth_place', 'مكان الولادة' => 'birth_place', 'تاريخ الولادة' => 'birth_date',
        'الهاتف' => 'phone', 'هاتف الطالب' => 'phone', 'رقم هاتف الطالب' => 'phone',
        'رقم ولي الامر' => 'guardian_phone',
        'القسم' => 'department', 'القسم العلمي' => 'department',
        'السنه' => 'study_year', 'المستوي' => 'study_year', 'المستوي الدراسي' => 'study_year', 'الصف' => 'study_year',
        'نظام القيد' => 'study_type', 'نظام الدراسه' => 'study_type', 'نوع القيد' => 'study_type',
        'رقم القيد القديم' => 'legacy_number', 'رقم القيد' => 'legacy_number',
        'الملاحظات' => 'notes',
    ];

    private ?Collection $branches = null;

    private ?Collection $departments = null;

    private ?Collection $studyYears = null;

    public function __construct(
        private readonly AdmissionRulesService $admission,
        private readonly RegistrationSubmissionService $submission,
        private readonly AdministrativeRequestService $requests,
        private readonly AcademicNumberGeneratorService $numbers,
    ) {}

    // ------------------------------------------------------------------ reading the file

    /**
     * Rows of the uploaded file keyed by field, each with its sheet line number in '_line'.
     *
     * @return array<int, array<string, string>>
     *
     * @throws ContinuingImportException when the file cannot be read or a mandatory column is missing
     */
    public function readFile(UploadedFile $file): array
    {
        $ext = strtolower((string) $file->getClientOriginalExtension());
        $path = (string) $file->getRealPath();
        $raw = (string) @file_get_contents($path);

        if ($raw === '') {
            throw new ContinuingImportException('الملف فارغ.');
        }

        $isZip = str_starts_with($raw, "PK\x03\x04");
        if ($ext === 'xls' && ! $isZip) {
            throw new ContinuingImportException('صيغة xls القديمة لا تُقرأ. افتح الملف في Excel واحفظه بصيغة xlsx أو CSV ثم ارفعه.');
        }

        $table = $isZip ? $this->xlsxTable($path) : $this->csvTable($raw);

        return $this->mapRows($table);
    }

    /** @return array<int, array<int, mixed>> */
    private function xlsxTable(string $path): array
    {
        $xlsx = \Shuchkin\SimpleXLSX::parse($path);
        if (! $xlsx) {
            throw new ContinuingImportException('تعذرت قراءة ملف Excel. احفظه بصيغة xlsx أو CSV ثم ارفعه.');
        }

        // The data sheet is the one whose first row carries the national ID header (the template's first sheet).
        $count = max(1, count($xlsx->sheetNames()));
        for ($i = 0; $i < $count; $i++) {
            $rows = $xlsx->rows($i);
            if ($rows && in_array('national_id', $this->headerKeys($rows[0] ?? []), true)) {
                return $rows;
            }
        }

        return $xlsx->rows(0) ?: [];
    }

    /** @return array<int, array<int, string>> */
    private function csvTable(string $raw): array
    {
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        if (! mb_check_encoding($raw, 'UTF-8')) {
            // Excel on Arabic Windows saves "CSV" in Windows-1256.
            $converted = function_exists('iconv') ? @iconv('CP1256', 'UTF-8//IGNORE', $raw) : false;
            if ($converted === false || $converted === '') {
                throw new ContinuingImportException('ترميز ملف CSV غير مدعوم. احفظه بصيغة «CSV UTF-8» أو xlsx.');
            }
            $raw = $converted;
        }

        $lines = preg_split('/\r\n|\r|\n/', $raw);
        $first = '';
        foreach ($lines as $line) {
            if (trim($line) !== '') {
                $first = $line;
                break;
            }
        }
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : (str_contains($first, "\t") && ! str_contains($first, ',') ? "\t" : ',');

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $raw);
        rewind($handle);
        $table = [];
        while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            $table[] = $cells;
        }
        fclose($handle);

        return $table;
    }

    /** @return array<int, array<string, string>> */
    private function mapRows(array $table): array
    {
        if (count($table) < 2) {
            throw new ContinuingImportException('لا توجد صفوف طلاب في الملف. الصف الأول للعناوين، والطلاب من الصف الثاني.');
        }

        $keys = $this->headerKeys($table[0]);
        $missing = [];
        foreach (self::COLUMNS as $key => $column) {
            if ($column['required'] && ! in_array($key, $keys, true)) {
                $missing[] = $column['label'];
            }
        }
        if ($missing) {
            throw new ContinuingImportException('أعمدة ناقصة في الملف: ' . implode('، ', $missing) . '. استعمل القالب ولا تغيّر عناوين أعمدته.');
        }

        $rows = [];
        foreach (array_slice($table, 1) as $offset => $cells) {
            $row = [];
            foreach ($keys as $index => $key) {
                if ($key !== null) {
                    $row[$key] = $this->cellText($cells[$index] ?? '');
                }
            }
            if (implode('', $row) === '') {
                continue;
            }
            $row['_line'] = (string) ($offset + 2);
            $rows[] = $row;
        }

        if ($rows === []) {
            throw new ContinuingImportException('لا توجد صفوف طلاب في الملف.');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new ContinuingImportException('في الملف ' . count($rows) . ' صفاً، والحد ' . self::MAX_ROWS . ' صف في المرة. قسّمه إلى ملفين أو أكثر.');
        }

        return $rows;
    }

    /** @return array<int, ?string> field key per column index (null = unknown column, ignored) */
    private function headerKeys(array $headers): array
    {
        $lookup = [];
        foreach (self::COLUMNS as $key => $column) {
            $lookup[self::normalize($column['label'])] = $key;
            $lookup[$key] = $key;
        }
        foreach (self::HEADER_ALIASES as $alias => $key) {
            $lookup[self::normalize($alias)] = $key;
        }

        $keys = [];
        $seen = [];
        foreach ($headers as $index => $header) {
            $name = self::normalize(preg_replace('/\(.*\)|\*/u', '', (string) $header));
            $key = $lookup[$name] ?? null;
            if ($key !== null && isset($seen[$key])) {
                $key = null; // a repeated column: the first one wins
            }
            if ($key !== null) {
                $seen[$key] = true;
            }
            $keys[$index] = $key;
        }

        return $keys;
    }

    private function cellText(mixed $value): string
    {
        if (is_float($value) && floor($value) === $value && abs($value) < 1e15) {
            $value = (string) (int) $value;
        }

        $text = trim(preg_replace('/[\x{200B}-\x{200F}\x{FEFF}\x{00A0}]/u', ' ', (string) $value));

        // ="0912345678" is how a CSV keeps a leading zero in Excel.
        return preg_match('/^="(.*)"$/u', $text, $m) ? trim($m[1]) : $text;
    }

    // ------------------------------------------------------------------ checking

    /**
     * Checks every row without writing anything.
     *
     * @return array{rows: array<int, array>, total: int, valid: int, invalid: int}
     */
    public function check(array $rows): array
    {
        $results = [];
        $seen = [];
        foreach ($rows as $row) {
            $result = $this->checkRow($row);
            $nid = $result['data']['national_id'] ?? null;
            if ($nid && isset($seen[$nid])) {
                $result['errors'][] = "الرقم الوطني مكرر في الملف (الصف {$seen[$nid]}).";
            } elseif ($nid) {
                $seen[$nid] = $result['line'];
            }
            $result['ok'] = $result['errors'] === [];
            $results[] = $result;
        }

        $valid = count(array_filter($results, fn ($r) => $r['ok']));

        return ['rows' => $results, 'total' => count($results), 'valid' => $valid, 'invalid' => count($results) - $valid];
    }

    /** @return array{line: int, name: string, national_id: string, errors: string[], data: array, age_exception: ?AdministrativeRequest, legacy_number: ?string, summary: array} */
    private function checkRow(array $row): array
    {
        $errors = [];
        $v = fn (string $key): string => trim((string) ($row[$key] ?? ''));

        $nationalId = preg_replace('/[\s\-]+/', '', self::latinDigits($v('national_id')));
        $name = trim(implode(' ', array_filter([$v('first_name'), $v('father_name'), $v('grandfather_name'), $v('family_name')])));

        // Identity: a Libyan national ID (non-Libyan students are registered from the form, with their documents).
        $gender = null;
        if ($nationalId === '') {
            $errors[] = 'الرقم الوطني فارغ. الطالب غير الليبي يُسجَّل من استمارة التسجيل.';
        } elseif (! preg_match('/^[0-9]{12}$/', $nationalId)) {
            $errors[] = "الرقم الوطني «{$nationalId}» يجب أن يكون 12 رقماً.";
        } else {
            $gender = ['1' => 'MALE', '2' => 'FEMALE'][$nationalId[0]] ?? null;
            if ($gender === null) {
                $errors[] = 'الرقم الوطني يجب أن يبدأ بالرقم 1 (ذكر) أو 2 (أنثى).';
            }
        }
        $typedGender = self::genderOf($v('gender'));
        if ($v('gender') !== '' && $typedGender === null) {
            $errors[] = 'الجنس يُكتب ذكر أو أنثى.';
        } elseif ($typedGender !== null && $gender !== null && $typedGender !== $gender) {
            $errors[] = 'الجنس المكتوب لا يوافق الرقم الوطني (أول رقم 1 للذكر و2 للأنثى).';
        }
        $gender ??= $typedGender;

        [$branch, $branchError] = $this->resolveBranch($v('branch'));
        [$department, $departmentError] = $this->resolveDepartment($v('department'));
        [$studyYear, $studyYearError] = $this->resolveStudyYear($v('study_year'));
        $studyType = self::studyTypeOf($v('study_type'));
        foreach ([$branchError, $departmentError, $studyYearError] as $error) {
            if ($error) {
                $errors[] = $error;
            }
        }
        if ($studyType === null) {
            $errors[] = $v('study_type') === '' ? 'صفة القيد فارغة. اكتب نظامي أو انتساب.' : "صفة القيد «{$v('study_type')}» غير معروفة. اكتب نظامي أو انتساب.";
        }

        $repeater = self::isRepeater($v('entry_status'));
        if ($repeater === null) {
            $code = self::latinDigits($v('entry_status'));
            $errors[] = 'حالة القيد «' . (self::OLD_STATUS_CODES[$code] ?? $v('entry_status')) . '» لا تُستورد. يُستورد المستجد والمعيد فقط.';
        } elseif (! $repeater && $studyYear && (int) $studyYear->level_order === 1) {
            $errors[] = 'طالب السنة الأولى المستجد يُسجَّل من استمارة التسجيل. إن كان معيداً فاكتب «معيد» في «حالة القيد».';
        }

        $birthDate = self::dateOf($v('birth_date'));
        if ($v('birth_date') !== '' && $birthDate === null) {
            $errors[] = "تاريخ الميلاد «{$v('birth_date')}» غير مفهوم. اكتبه سنة-شهر-يوم مثل 2007-03-15.";
        }

        $data = [
            'nationality_category' => 'LIBYAN',
            'nationality' => Student::LIBYAN_NATIONALITY,
            'national_id' => $nationalId,
            'first_name' => $v('first_name'),
            'father_name' => $v('father_name'),
            'grandfather_name' => $v('grandfather_name'),
            'family_name' => $v('family_name'),
            'mother_name' => $v('mother_name'),
            'gender' => $gender,
            'birth_date' => $birthDate,
            'birth_place' => $v('birth_place'),
            'phone' => self::phoneOf($v('phone')),
            'guardian_phone' => self::phoneOf($v('guardian_phone')),
            'guardian_name' => $v('guardian_name') ?: null,
            'guardian_relationship' => $v('guardian_relationship') ?: null,
            'address' => $v('address') ?: null,
            'email' => $v('email') ?: null,
            'ministry_student_id' => $v('ministry_student_id') ?: null,
            'blood_type' => strtoupper($v('blood_type')) ?: null,
            'health_status' => $v('health_status') ?: self::DEFAULT_HEALTH,
            'branch_id' => $branch?->id,
            'department_id' => $department?->id,
            'current_study_year_id' => $studyYear?->id,
            'study_type' => $studyType,
            'notes' => trim(($repeater ? 'معيد. ' : '') . $v('notes')) ?: null,
        ];

        // The same formats as the registration form (StudentController::register).
        $validator = Validator::make($data, [
            'first_name' => 'nullable|string|max:50',
            'father_name' => 'nullable|string|max:50',
            'grandfather_name' => 'nullable|string|max:50',
            'family_name' => 'nullable|string|max:50',
            'mother_name' => 'nullable|string|max:100',
            'birth_date' => 'nullable|date|before_or_equal:today|after:1900-01-01',
            'birth_place' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:30',
            'guardian_phone' => 'nullable|string|max:30',
            'guardian_name' => 'nullable|string|max:100',
            'guardian_relationship' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:100',
            'ministry_student_id' => 'nullable|string|max:50',
            'blood_type' => 'nullable|string|max:10',
            'health_status' => 'nullable|string|max:50',
        ], [], array_map(fn ($c) => $c['label'], self::COLUMNS));
        foreach ($validator->errors()->all() as $message) {
            $errors[] = $message;
        }

        // The mandatory fields set in the registration requirements (photo and signature cannot come in a sheet).
        $request = Request::create('/', 'POST', $data);
        $fieldCheck = $this->submission->validateFields($request, $this->submission->contextFor($request));
        foreach ($fieldCheck['errors'] as $field => $messages) {
            if (in_array($field, ['profile_photo_base64', 'signature_base64', 'national_id'], true)) {
                continue;
            }
            if (in_array($field, ['branch_id', 'department_id', 'current_study_year_id', 'study_type', 'gender', 'birth_date'], true) && $errors !== []) {
                continue; // already reported in its own words above
            }
            foreach ($messages as $message) {
                $errors[] = $message;
            }
        }

        // One file per identity (any status, any branch) and no pending request for it.
        if (preg_match('/^[0-9]{12}$/', $nationalId)) {
            $duplicate = $this->submission->findDuplicateIdentity(['national_id' => $nationalId]);
            if ($duplicate) {
                $errors[] = $duplicate['type'] === 'student'
                    ? "الطالب مسجل من قبل في النظام (رقم القيد {$duplicate['ref']})."
                    : "للرقم الوطني طلب معلق ({$duplicate['ref']}).";
            }
        }

        // The admission age rule, judged on the date the student entered the first year.
        $ageException = null;
        if ($birthDate && $gender && $studyType && $studyYear && $branch && $errors === []) {
            $yearsAgo = max(0, (int) $studyYear->level_order - 1) + ($repeater ? 1 : 0);
            $reference = $this->admission->referenceDate()->copy()->subYears($yearsAgo);
            $age = $this->admission->evaluate($studyType, $gender, $branch->city, Carbon::parse($birthDate)->startOfDay(), $reference, $this->currentYear()?->id);
            if ($age['reason'] === 'NO_RULE') {
                $errors[] = $age['message'];
            } elseif (! $age['allowed']) {
                $ageException = $this->approvedAgeException($nationalId);
                if (! $ageException) {
                    $errors[] = $age['message'] . ' (العمر محسوب عند دخوله السنة الأولى، في ' . $reference->format('d-m-Y') . '.) إن قُبل باستثناء عمر فسجّله من استمارة التسجيل.';
                }
            }
        }

        $legacy = preg_replace('/\s+/', '', self::latinDigits($v('legacy_number')));
        if (mb_strlen($legacy) > 30) {
            $errors[] = 'رقم القيد السابق أطول من 30 خانة.';
        }

        return [
            'line' => (int) ($row['_line'] ?? 0),
            'name' => $name,
            'national_id' => $nationalId,
            'errors' => array_values(array_unique($errors)),
            'data' => $data,
            'age_exception' => $ageException,
            'legacy_number' => $legacy !== '' ? $legacy : null,
            'summary' => [
                'branch' => $branch?->name,
                'department' => $department?->name,
                'study_year' => $studyYear ? $studyYear->name . ($repeater ? ' (معيد)' : '') : null,
                'study_type' => $studyType === 'INTISAB' ? 'انتساب' : ($studyType === 'REGULAR' ? 'نظامي' : null),
                'gender' => $gender === 'FEMALE' ? 'أنثى' : ($gender === 'MALE' ? 'ذكر' : null),
            ],
        ];
    }

    private function approvedAgeException(string $nationalId): ?AdministrativeRequest
    {
        if ((string) \App\Services\AdminSettingsService::getSetting('registration.legacy_request_number_enabled', '1') !== '1') {
            return null;
        }

        return $this->requests->findApproved(AdministrativeRequest::TYPE_AGE_EXCEPTION, ['national_id' => $nationalId]);
    }

    // ------------------------------------------------------------------ importing

    /**
     * Re-checks the rows and enrolls every valid one, each in its own transaction.
     *
     * @return array{imported: array<int, array>, rejected: array<int, array>, total: int}
     */
    public function import(array $rows, User $actor): array
    {
        $checked = $this->check($rows);
        $imported = [];
        $rejected = [];
        $year = $this->currentYear();

        foreach ($checked['rows'] as $result) {
            if (! $result['ok']) {
                $rejected[] = $this->publicRow($result);
                continue;
            }

            try {
                $student = $this->enroll($result, $actor, $year);
                $imported[] = [
                    'line' => $result['line'],
                    'name' => $result['name'],
                    'national_id' => $result['national_id'],
                    'academic_number' => $student->academic_number,
                    'student_id' => $student->id,
                ] + $result['summary'];
            } catch (QueryException $e) {
                $result['errors'] = [$this->isUniqueViolation($e) ? 'الطالب مسجل من قبل في النظام.' : 'تعذر حفظ هذا الصف. أعد المحاولة.'];
                Log::warning('Continuing student import row failed: ' . $e->getMessage(), ['line' => $result['line']]);
                $rejected[] = $this->publicRow($result);
            } catch (ContinuingImportException $e) {
                $result['errors'] = [$e->getMessage()];
                $rejected[] = $this->publicRow($result);
            }
        }

        return ['imported' => $imported, 'rejected' => $rejected, 'total' => $checked['total']];
    }

    private function enroll(array $result, User $actor, ?AcademicYear $year): Student
    {
        $data = $result['data'];
        $data += [
            'enrolled_academic_year_id' => $year?->id,
            'academic_status' => 'ENROLLED_ACTIVE',
            'approved_by' => $actor->id,
            'approved_at' => Carbon::now(),
        ];
        $data['notes'] = $data['notes'] ?: 'أُضيف من استيراد طلاب السنوات السابقة.';

        return DB::transaction(function () use ($data, $result, $actor, $year): Student {
            if ($result['age_exception'] && ! $this->requests->consume($result['age_exception'])) {
                throw new ContinuingImportException('طلب استثناء العمر المعتمد مستهلك أو لم يعد صالحاً.');
            }

            $temp = new Student($data);
            if ($year) {
                $temp->setRelation('enrolledAcademicYear', $year);
            }
            $student = $this->numbers->issueFor($temp, fn (string $number) => Student::create($data + ['academic_number' => $number]));

            if ($result['legacy_number']) {
                $number = $result['legacy_number'];
                LegacyStudyNumber::create([
                    'student_id' => $student->id,
                    'number' => $number,
                    'format' => in_array(strlen($number), [8, 9], true) && ctype_digit($number) ? (string) strlen($number) : 'other',
                    'source' => 'manual',
                ]);
            }

            app(AuditLedger::class)->record(new AuditRecord(
                eventType: 'STUDENT_REGISTERED',
                entityType: 'student',
                entityId: $student->id,
                new: ['academic_status' => $student->academic_status, 'academic_number' => $student->academic_number],
                actorId: $actor->id,
                branchId: $student->branch_id !== null ? (int) $student->branch_id : null,
                description: 'قيد طالب من استيراد السنتين الثانية والثالثة (رقم القيد ' . $student->academic_number . ')',
                payload: ['student_id' => $student->id, 'route' => 'CONTINUING_IMPORT', 'line' => $result['line']],
            ));

            // The same follow-up as a direct registration: computer exemption and the yearly enrollment row.
            app(RegistrationEnrollmentService::class)->afterEnrollment($student->fresh(), $actor, null);

            return $student;
        });
    }

    /** What the screen shows for a row (no internal objects). */
    public function publicRow(array $result): array
    {
        return [
            'line' => $result['line'],
            'name' => $result['name'],
            'national_id' => $result['national_id'],
            'ok' => $result['errors'] === [],
            'errors' => $result['errors'],
            'birth_date' => $result['data']['birth_date'] ?? null,
            'legacy_number' => $result['legacy_number'],
        ] + $result['summary'];
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $code = (string) ($e->errorInfo[0] ?? $e->getCode());

        return in_array($code, ['23000', '23505'], true) || str_contains(strtolower($e->getMessage()), 'unique');
    }

    // ------------------------------------------------------------------ lookups

    private function currentYear(): ?AcademicYear
    {
        return AcademicYear::where('is_current', true)->first() ?? AcademicYear::selectable()->latest('id')->first();
    }

    /** @return array{0: ?Branch, 1: ?string} */
    private function resolveBranch(string $raw): array
    {
        if ($raw === '') {
            return [null, 'الفرع فارغ.'];
        }
        $this->branches ??= Branch::query()->get(['id', 'name', 'code', 'short_name', 'city', 'is_active']);
        $found = $this->findByName($this->branches, $raw, ['name', 'short_name']);
        if (! $found) {
            return [null, "الفرع «{$raw}» غير موجود. انسخ اسمه من ورقة «القوائم» في القالب."];
        }
        if (! $found->is_active) {
            return [null, "الفرع «{$found->name}» موقوف في النظام."];
        }

        return [$found, null];
    }

    /** @return array{0: ?Department, 1: ?string} */
    private function resolveDepartment(string $raw): array
    {
        if ($raw === '') {
            return [null, 'الشعبة فارغة.'];
        }
        $this->departments ??= Department::query()->get(['id', 'name', 'code']);
        $found = $this->findByName($this->departments, $raw, ['name']);

        return $found ? [$found, null] : [null, "الشعبة «{$raw}» غير موجودة. انسخ اسمها من ورقة «القوائم» في القالب."];
    }

    /** @return array{0: ?StudyYear, 1: ?string} */
    private function resolveStudyYear(string $raw): array
    {
        if ($raw === '') {
            return [null, 'السنة الدراسية فارغة. اكتبها كما في ورقة «القوائم».'];
        }
        $this->studyYears ??= StudyYear::query()->get(['id', 'name', 'level_order']);

        $level = null;
        $digits = self::latinDigits($raw);
        if (ctype_digit($digits)) {
            $level = (int) $digits;
        } else {
            $byName = $this->studyYears->first(fn ($y) => self::normalize($y->name) === self::normalize($raw));
            if ($byName) {
                $level = (int) $byName->level_order;
            } else {
                $words = ['اولي' => 1, 'اول' => 1, 'ثانيه' => 2, 'ثاني' => 2, 'ثالثه' => 3, 'ثالث' => 3, 'رابعه' => 4, 'رابع' => 4];
                $normal = self::normalize($raw);
                foreach ($words as $word => $number) {
                    if (str_contains($normal, $word)) {
                        $level = $number;
                        break;
                    }
                }
            }
        }

        if ($level === null) {
            return [null, "السنة الدراسية «{$raw}» غير مفهومة. اكتبها كما في ورقة «القوائم»."];
        }
        if (! in_array($level, self::LEVELS, true)) {
            return [null, 'هذا الاستيراد للسنوات الأولى (المعيدون) والثانية والثالثة فقط.'];
        }
        $year = $this->studyYears->firstWhere('level_order', $level);

        return $year ? [$year, null] : [null, 'السنة الدراسية غير معرفة في النظام.'];
    }

    /** Id, code, exact name, then a single partial name match. */
    private function findByName(Collection $items, string $raw, array $nameFields): ?object
    {
        $digits = self::latinDigits($raw);
        $normal = self::normalize($raw);

        $exact = $items->first(function ($item) use ($digits, $normal, $nameFields) {
            if ((ctype_digit($digits) && (int) $digits === (int) $item->id) || ($item->code !== null && strtoupper((string) $item->code) === strtoupper($digits))) {
                return true;
            }
            foreach ($nameFields as $field) {
                if ($item->{$field} !== null && self::normalize((string) $item->{$field}) === $normal) {
                    return true;
                }
            }

            return false;
        });
        if ($exact || mb_strlen($normal) < 3) {
            return $exact;
        }

        $partial = $items->filter(fn ($item) => str_contains(self::normalize((string) $item->{$nameFields[0]}), $normal));

        return $partial->count() === 1 ? $partial->first() : null;
    }

    // ------------------------------------------------------------------ value helpers

    /** Lower-case, no diacritics or tatweel, one spelling of alef / ya / ta marbuta, single spaces. */
    public static function normalize(string $text): string
    {
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text);
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', '_' => ' ']);

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text)));
    }

    public static function latinDigits(string $text): string
    {
        return strtr($text, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
    }

    private static function genderOf(string $raw): ?string
    {
        $value = self::normalize($raw);

        return match (true) {
            in_array($value, ['ذكر', 'male', 'm', '1'], true) => 'MALE',
            in_array($value, ['انثي', 'female', 'f', '2'], true) => 'FEMALE',
            default => null,
        };
    }

    private static function studyTypeOf(string $raw): ?string
    {
        $value = self::normalize($raw);

        return match (true) {
            in_array($value, ['نظامي', 'regular'], true) => 'REGULAR',
            in_array($value, ['انتساب', 'منتسب', 'intisab'], true) => 'INTISAB',
            default => null,
        };
    }

    /** False for a new student, true for a repeater, null for anything else (see OLD_STATUS_CODES). */
    private static function isRepeater(string $raw): ?bool
    {
        return match (self::normalize(self::latinDigits($raw))) {
            '', '1', 'مستجد', 'مستجده', 'مقيد', 'مقيده' => false,
            '2', 'معيد', 'معيده' => true,
            default => null,
        };
    }

    /** A 9-digit mobile number written without its leading zero (Excel drops it) gets the zero back. */
    private static function phoneOf(string $raw): string
    {
        $phone = trim(self::latinDigits($raw));
        if (preg_match('/^9[0-9]{8}$/', $phone)) {
            return '0' . $phone;
        }

        return $phone;
    }

    /** Y-m-d from a typed date, an Excel serial number or the reader's "Y-m-d H:i:s"; null when it cannot be read. */
    public static function dateOf(string $raw): ?string
    {
        $raw = trim(self::latinDigits($raw));
        if ($raw === '') {
            return null;
        }
        if (is_numeric($raw) && (float) $raw > 1000 && (float) $raw < 80000) {
            return gmdate('Y-m-d', (int) round(((float) $raw - 25569) * 86400));
        }
        if (preg_match('/^(\d{4})[\-\/.](\d{1,2})[\-\/.](\d{1,2})(?:[ T].*)?$/', $raw, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[\-\/.](\d{1,2})[\-\/.](\d{4})$/', $raw, $m)) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }

        return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    // ------------------------------------------------------------------ templates

    /** The two sample students of the example file, on real branch / department names. */
    public function exampleRows(): array
    {
        $this->branches ??= Branch::query()->get(['id', 'name', 'code', 'short_name', 'city', 'is_active']);
        $this->departments ??= Department::query()->get(['id', 'name', 'code']);
        $this->studyYears ??= StudyYear::query()->get(['id', 'name', 'level_order']);
        $active = $this->branches->where('is_active', true)->values();
        $branch1 = $active->get(0)?->name ?? 'فرع طرابلس المركزي';
        $branch2 = $active->get(1)?->name ?? $branch1;
        $department = $this->departments->first()?->name ?? 'شعبة الدعوة وأصول الدين';
        $year2 = $this->studyYears->firstWhere('level_order', 2)?->name ?? 'السنة الثانية';
        $year3 = $this->studyYears->firstWhere('level_order', 3)?->name ?? 'السنة الثالثة';

        // Birth dates fit the default age rule on the date each student entered the first year.
        // The national ID follows the Libyan layout: gender digit, birth year, then seven digits.
        $ref = $this->admission->referenceDate();
        $birth1 = $ref->copy()->subYears(1 + 16)->month(3)->day(15);
        $birth2 = $ref->copy()->subYears(2 + 16)->month(8)->day(20);

        return [
            [
                'national_id' => '1' . $birth1->format('Y') . '0012345', 'first_name' => 'محمد', 'father_name' => 'علي', 'grandfather_name' => 'سالم', 'family_name' => 'الورفلي',
                'mother_name' => 'فاطمة أحمد الترهوني', 'gender' => 'ذكر', 'birth_date' => $birth1->format('Y-m-d'),
                'birth_place' => 'طرابلس', 'phone' => '0912345678', 'guardian_phone' => '0923456789', 'guardian_name' => 'علي سالم الورفلي',
                'guardian_relationship' => 'أب', 'address' => 'طرابلس - سوق الجمعة', 'branch' => $branch1, 'department' => $department,
                'study_year' => $year2, 'study_type' => 'نظامي', 'legacy_number' => '0250017', 'ministry_student_id' => '', 'email' => '',
                'blood_type' => 'O+', 'health_status' => '', 'notes' => 'مثال: طالب في السنة الثانية',
            ],
            [
                'national_id' => '2' . $birth2->format('Y') . '0054321', 'first_name' => 'عائشة', 'father_name' => 'عمر', 'grandfather_name' => 'إبراهيم', 'family_name' => 'المصراتي',
                'mother_name' => 'خديجة محمد الزليتني', 'gender' => 'أنثى', 'birth_date' => $birth2->format('Y-m-d'),
                'birth_place' => 'مصراتة', 'phone' => '0919876543', 'guardian_phone' => '0927654321', 'guardian_name' => 'عمر إبراهيم المصراتي',
                'guardian_relationship' => 'أب', 'address' => 'مصراتة - الزروق', 'branch' => $branch2, 'department' => $department,
                'study_year' => $year3, 'study_type' => 'نظامي', 'legacy_number' => '', 'ministry_student_id' => '', 'email' => '',
                'blood_type' => 'A+', 'health_status' => 'سليم ومعافى', 'notes' => 'مثال: طالبة في السنة الثالثة',
            ],
        ];
    }

    /** The xlsx template: sheet «الطلاب» (headers, plus the two examples when asked), «التعليمات» and «القوائم». */
    public function templateXlsx(bool $withExamples): string
    {
        $headerStyle = fn (string $text, bool $required) => '<style bgcolor="' . ($required ? '#14268D' : '#5B6B8C') . '" color="#FFFFFF" border="thin"><b><center>' . \Shuchkin\SimpleXLSXGen::esc($text) . '</center></b></style>';

        $data = [array_map(fn ($c) => $headerStyle($c['label'], $c['required']), array_values(self::COLUMNS))];
        if ($withExamples) {
            foreach ($this->exampleRows() as $example) {
                $data[] = array_map(fn ($key) => "\0" . (string) ($example[$key] ?? ''), array_keys(self::COLUMNS));
            }
        }

        $instructions = [
            ['<b>طريقة التعبئة</b>', ''],
            ['1', 'سطر واحد لكل طالب في ورقة «الطلاب»، ابتداءً من السطر الثاني. لا تغيّر عناوين الأعمدة ولا ترتيبها.'],
            ['2', 'هذا الملف لطلاب السنتين الثانية والثالثة ومعيدي السنة الأولى. المستجدون في السنة الأولى والطلاب غير الليبيين يُسجَّلون من استمارة التسجيل.'],
            ['3', 'الأعمدة الزرقاء الداكنة إلزامية، والرمادية اختيارية.'],
            ['4', 'اكتب الفرع والشعبة والسنة الدراسية كما هي في ورقة «القوائم».'],
            ['5', 'إن كتبت الرقم الوطني أو الهاتف رقماً فقد يحذف Excel الصفر الأول أو يحوّله؛ اجعل خلايا هذه الأعمدة «نص».'],
            ['6', 'يُحفظ الملف بصيغة xlsx أو CSV UTF-8. الحد ' . self::MAX_ROWS . ' طالب في الملف الواحد.'],
            ['7', 'في الشاشة: «فحص الملف» يعرض أخطاء كل سطر دون حفظ شيء. صحّح الأخطاء في الملف ثم افحصه مرة أخرى، ثم «استيراد».'],
            ['8', 'يُحسب العمر عند دخول الطالب السنة الأولى: لطالب السنة الثانية قبل عام، ولطالب السنة الثالثة قبل عامين، ويُزاد عام للمعيد.'],
            ['', ''],
            ['<b>العمود</b>', '<b>الشرح</b>'],
        ];
        foreach (self::COLUMNS as $column) {
            $instructions[] = ["\0" . $column['label'] . ($column['required'] ? ' (إلزامي)' : ''), "\0" . $column['note']];
        }

        $lists = [['<b>الفرع</b>', '<b>الشعبة</b>', '<b>السنة الدراسية</b>', '<b>صفة القيد</b>', '<b>الجنس</b>']];
        $branchNames = Branch::query()->where('is_active', true)->orderBy('id')->pluck('name')->all();
        $departmentNames = Department::query()->orderBy('id')->pluck('name')->all();
        $yearNames = StudyYear::query()->whereIn('level_order', self::LEVELS)->orderBy('level_order')->pluck('name')->all();
        $height = max(count($branchNames), count($departmentNames), count($yearNames), 2);
        for ($i = 0; $i < $height; $i++) {
            $lists[] = [
                "\0" . ($branchNames[$i] ?? ''),
                "\0" . ($departmentNames[$i] ?? ''),
                "\0" . ($yearNames[$i] ?? ''),
                "\0" . (['نظامي', 'انتساب'][$i] ?? ''),
                "\0" . (['ذكر', 'أنثى'][$i] ?? ''),
            ];
        }

        $xlsx = \Shuchkin\SimpleXLSXGen::fromArray($data, 'الطلاب')
            ->setColWidth('A:Y', 18)
            ->freezePanes('A2')
            ->addSheet($instructions, 'التعليمات')
            ->setColWidth(1, 26)
            ->setColWidth(2, 110)
            ->addSheet($lists, 'القوائم')
            ->setColWidth('A:E', 34)
            ->rightToLeft();
        $xlsx->setDefaultFont('Arial');

        return (string) $xlsx;
    }

    /** The CSV template: UTF-8 with BOM so Excel shows Arabic, headers plus the two examples when asked. */
    public function templateCsv(bool $withExamples): string
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, array_map(fn ($c) => $c['label'], array_values(self::COLUMNS)), ',', '"', '');
        if ($withExamples) {
            foreach ($this->exampleRows() as $example) {
                fputcsv($handle, array_map(fn ($key) => (string) ($example[$key] ?? ''), array_keys(self::COLUMNS)), ',', '"', '');
            }
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}
