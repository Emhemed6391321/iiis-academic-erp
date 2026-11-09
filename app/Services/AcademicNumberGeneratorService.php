<?php

namespace App\Services;

use App\Models\Student;
use App\Models\Branch;
use App\Models\AcademicYear;
use App\Services\Safety\SerialNumberAllocator;
use App\Support\UniqueViolation;
use Carbon\Carbon;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class AcademicNumberGeneratorService
{
    /**
     * Generate standard official enrollment number format:
     * [Gender: 1=Male, 2=Female][Year Code: 2-digits, e.g. 26][4-digit Sequence: 0001-9999]
     * Example: 1260001
     */
    /** The two digits of the academic number that come from the year; the registration form previews the same value. */
    public function yearCode(?AcademicYear $academicYear): string
    {
        if ($academicYear) {
            if (preg_match('/(?:20)?(\d{2})/', $academicYear->code ?? '', $m)) {
                return $m[1];
            }
            if (preg_match('/(\d{2})/', $academicYear->name ?? '', $m)) {
                return $m[1];
            }
        }

        return Carbon::now()->format('y');
    }

    public function generate(Student $student): string
    {
        return DB::transaction(function () use ($student) {
            // 1. رقم الجنس: 1 للذكر، 2 للأنثى
            $genderDigit = ($student->gender === 'FEMALE' || $student->gender === '2') ? '2' : '1';

            // 2. كود العام الدراسي (خانتبن) مثل: 26
            $yearCode = $this->yearCode($student->enrolledAcademicYear ?? AcademicYear::where('is_current', true)->first());

            // 3. البادئة: رقم الجنس + كود العام الدراسي (مثلاً: 126 أو 226)
            $prefix = "{$genderDigit}{$yearCode}";

            // Find current maximum sequence for this prefix.
            // الرقم الأكاديمي فريد على مستوى المنظومة كلها، لذلك يُبحث عنه بلا تقييد الفرع
            // (وإلا تصادم رقم مدير الفرع مع طالب في فرع آخر).
            $latestNumber = $this->latestNumber($prefix);

            $nextSequence = 1;
            if ($latestNumber && strlen($latestNumber) >= (strlen($prefix) + 4)) {
                $currentSeq = (int) substr($latestNumber, -4);
                $nextSequence = $currentSeq + 1;
            }

            $formattedSeq = str_pad((string) $nextSequence, 4, '0', STR_PAD_LEFT);

            return "{$prefix}{$formattedSeq}";
        });
    }

    /**
     * Highest issued academic number for the prefix, across all branches (overridable to simulate a race in tests).
     */
    protected function latestNumber(string $prefix): ?string
    {
        return Student::withoutGlobalScopes()
            ->where('academic_number', 'LIKE', "{$prefix}%")
            ->orderBy('academic_number', 'DESC')
            ->value('academic_number');
    }

    /**
     * Issues a number and runs $persist($number) (which must save the student) inside one transaction.
     * A collision on academic_number (a concurrent registration took the same number) is retried with a fresh number;
     * any other unique violation (identity: national id / administrative number / passport) is NOT retried and is
     * rethrown unchanged so the caller can report a duplicate identity (research section 12).
     *
     * @param  Closure(string): mixed  $persist
     */
    public function issueFor(Student $student, Closure $persist, int $attempts = 5): mixed
    {
        $identityViolation = null;

        $result = app(SerialNumberAllocator::class)->withRetry(function () use ($student, $persist, &$identityViolation) {
            try {
                return DB::transaction(fn () => $persist($this->generate($student)));
            } catch (UniqueConstraintViolationException $e) {
                if (UniqueViolation::kind($e) === UniqueViolation::ACADEMIC_NUMBER) {
                    throw $e; // retried by the allocator
                }
                $identityViolation = $e;

                return null;
            }
        }, $attempts);

        if ($identityViolation !== null) {
            throw $identityViolation;
        }

        return $result;
    }
}
