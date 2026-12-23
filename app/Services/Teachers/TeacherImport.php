<?php

namespace App\Services\Teachers;

use App\Exceptions\Teachers\TeachersException;
use App\Models\Branch;
use App\Models\Teachers\Teacher;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use DateTime;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Shuchkin\SimpleXLSX;
use Shuchkin\SimpleXLSXGen;

/** The teachers sheet: its template, its check (which writes nothing) and the all-or-nothing import. */
class TeacherImport
{
    public const MAX_ROWS = 500;

    private const COLUMNS = [
        'full_name', 'gender', 'identity_number', 'nationality', 'birth_date', 'phone', 'phone_alt', 'email', 'address', 'marital_status',
        'specialization', 'job_title', 'contract_type', 'appointment_date', 'service_start_date', 'external_service_years',
        'emergency_name', 'emergency_relation', 'emergency_phone', 'branch_id',
    ];

    private const REQUIRED = ['full_name', 'gender', 'identity_number', 'phone', 'job_title', 'contract_type'];

    /** column => config list whose labels the sheet accepts */
    private const LISTS = ['gender' => 'genders', 'marital_status' => 'marital_statuses', 'job_title' => 'job_titles', 'contract_type' => 'contract_types'];

    private const DATES = ['birth_date', 'appointment_date', 'service_start_date'];

    public function __construct(private readonly TeacherFileService $files, private readonly AuditLedger $audit) {}

    public function template(): string
    {
        $labels = TeacherFileService::attributes();
        $header = array_map(fn ($key) => $labels[$key] . (in_array($key, self::REQUIRED, true) ? ' *' : ''), self::COLUMNS);

        $values = [['العمود', 'القيم المقبولة']];
        foreach (self::LISTS as $key => $list) {
            $values[] = [$labels[$key], implode('، ', config("teachers.{$list}"))];
        }
        $values[] = ['التواريخ', 'سنة-شهر-يوم، مثل 1985-03-10'];
        $values[] = ['رقم الهوية والهاتف', 'اجعل خلاياهما «نص» حتى لا يحذف Excel الصفر الأول.'];
        $values[] = [$labels['branch_id'], 'اسم الفرع أو رمزه. مطلوب للإدارة العامة، ويترك فارغاً في الفرع.'];

        return (string) SimpleXLSXGen::fromArray([$header], 'المعلمون')->setColWidth('A:T', 20)
            ->addSheet($values, 'القيم المقبولة')->setColWidth('A:B', 60)->rightToLeft();
    }

    /** @return array{rows: array<int, array{line: int, values: array, errors: string[]}>, valid: int, invalid: int} */
    public function check(User $user, UploadedFile $file): array
    {
        $rows = array_map(fn ($row) => Arr::except($row, 'data'), $this->checkRows($user, $this->read($file)));
        $invalid = count(array_filter($rows, fn ($r) => $r['errors'] !== []));

        return ['rows' => $rows, 'valid' => count($rows) - $invalid, 'invalid' => $invalid];
    }

    /** @return int number of teachers added */
    public function import(User $user, UploadedFile $file): int
    {
        $rows = $this->checkRows($user, $this->read($file));
        $errors = [];
        foreach ($rows as $row) {
            if ($row['errors'] !== []) {
                $errors[] = 'السطر ' . $row['line'] . ': ' . implode(' ', $row['errors']);
            }
        }
        if ($errors !== []) {
            throw TeachersException::refuse('لم يُستورد أي سطر. صحّح الأخطاء ثم أعد المحاولة.', 'import_invalid', ['rows' => array_slice($errors, 0, 20)]);
        }

        return DB::transaction(function () use ($user, $rows) {
            $numbers = array_map(fn ($row) => $this->files->create($user, $row['data'])->file_number, $rows);
            $this->audit->record(new AuditRecord(
                eventType: 'TEACHERS_IMPORTED', entityType: 'teachers_import', branchId: $user->branch_id,
                description: 'استيراد معلمين من ملف Excel', payload: ['count' => count($numbers), 'file_numbers' => $numbers],
            ));

            return count($numbers);
        });
    }

    /** @return array<int, array{line: int, values: array<string, string>}> */
    private function read(UploadedFile $file): array
    {
        $xlsx = SimpleXLSX::parse($file->getRealPath());
        $table = $xlsx ? $xlsx->rows() : [];
        if ($table === []) {
            throw TeachersException::refuse('تعذر قراءة الملف. استعمل قالب Excel.', 'file_unreadable');
        }

        $labels = TeacherFileService::attributes();
        $keys = [];
        foreach ($table[0] as $index => $header) {
            $name = trim(str_replace('*', '', (string) $header));
            $key = array_search($name, Arr::only($labels, self::COLUMNS), true);
            if ($key !== false && ! in_array($key, $keys, true)) {
                $keys[$index] = $key;
            }
        }
        if ($missing = array_diff(self::REQUIRED, $keys)) {
            throw TeachersException::refuse('أعمدة ناقصة في الملف: ' . implode('، ', Arr::only($labels, $missing)) . '. استعمل القالب ولا تغيّر عناوين أعمدته.', 'file_columns');
        }

        $rows = [];
        foreach (array_slice($table, 1, null, true) as $offset => $cells) {
            $values = [];
            foreach ($keys as $index => $key) {
                $value = $cells[$index] ?? '';
                // a General cell keeps a phone as a number and loses its leading zero
                $lostZero = in_array($key, ['phone', 'phone_alt', 'emergency_phone'], true) && (is_int($value) || is_float($value));
                if (is_float($value) && floor($value) === $value && abs($value) < 1e15) {
                    $value = (int) $value;
                }
                $values[$key] = trim((string) $value);
                if ($lostZero && preg_match('/^9\d{8}$/', $values[$key])) {
                    $values[$key] = '0' . $values[$key];
                }
            }
            if (implode('', $values) !== '') {
                $rows[] = ['line' => $offset + 1, 'values' => $values];
            }
        }
        if ($rows === []) {
            throw TeachersException::refuse('لا توجد أسطر معلمين في الملف.', 'file_empty');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw TeachersException::refuse('الحد ' . self::MAX_ROWS . ' سطر في المرة الواحدة. قسّم الملف.', 'too_many_rows');
        }

        return $rows;
    }

    private function checkRows(User $user, array $rows): array
    {
        $branches = Branch::query()->get(['id', 'name', 'code']);
        $seen = [];
        foreach ($rows as &$row) {
            $errors = [];
            $data = $row['values'];
            foreach ($data as $key => $value) {
                $data[$key] = $value === '' ? null : (in_array($key, self::DATES, true) ? $this->date($value) : $value);
            }
            foreach (self::LISTS as $key => $list) {
                $code = array_search($data[$key] ?? null, config("teachers.{$list}"), true);
                if ($code !== false) {
                    $data[$key] = $code;
                }
            }

            $branchText = $data['branch_id'] ?? null;
            $branch = $branchText === null ? null : $branches->first(fn ($b) => $b->name === $branchText || $b->code === $branchText);
            if (! $user->hasGlobalAccessScope()) {
                if ($branchText !== null && $branch?->id !== (int) $user->branch_id) {
                    $errors[] = 'الفرع في الملف ليس فرعك. اترك العمود فارغاً.';
                }
                $data['branch_id'] = (int) $user->branch_id;
            } else {
                if (! $branch) {
                    $errors[] = $branchText === null ? 'الفرع مطلوب.' : 'الفرع غير موجود.';
                }
                $data['branch_id'] = $branch?->id;
            }

            $data = TeacherFileService::clean($data);
            $validator = Validator::make($data, TeacherFileService::rules(), TeacherFileService::messages(), TeacherFileService::attributes());
            array_push($errors, ...$validator->errors()->all());

            $identity = $data['identity_number'] ?? '';
            if ($identity !== '') {
                if ($error = TeacherFileService::identityError($data['nationality'], $identity)) {
                    $errors[] = $error;
                }
                if (isset($seen[$identity])) {
                    $errors[] = "رقم الهوية مكرر في الملف (السطر {$seen[$identity]}).";
                }
                $seen[$identity] ??= $row['line'];
            }
            $row['errors'] = $errors;
            $row['data'] = $data;
        }
        unset($row);

        // one question for the whole sheet; the answer says nothing about who holds the number
        $taken = Teacher::withoutGlobalScopes()->whereIn('identity_number', array_map('strval', array_keys($seen)))->pluck('identity_number')->flip();
        foreach ($rows as &$row) {
            if (isset($taken[$row['data']['identity_number'] ?? ''])) {
                $row['errors'][] = 'رقم الهوية مسجل لمعلم من قبل.';
            }
        }
        unset($row);

        return $rows;
    }

    /** Y-m-d from the usual ways a date is typed; anything else is left for the validator to refuse. */
    private function date(string $value): string
    {
        $text = TeacherFileService::latinDigits(preg_replace('/ 00:00:00$/', '', $value));
        foreach (['Y-m-d', 'Y/m/d', 'd/m/Y', 'd-m-Y'] as $format) {
            $date = DateTime::createFromFormat('!' . $format, $text);
            $errors = DateTime::getLastErrors();
            if ($date && (! $errors || $errors['warning_count'] + $errors['error_count'] === 0)) {
                return $date->format('Y-m-d');
            }
        }

        return $value;
    }
}
