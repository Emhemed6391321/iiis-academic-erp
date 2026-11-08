<?php

namespace App\Services\Import\Committers;

use App\Models\AcademicYear;
use App\Models\Import\ImportBatch;
use App\Models\Student;
use App\Services\AcademicNumberGeneratorService;
use App\Services\Import\ImportException;
use App\Services\Import\ImportLookups;
use App\Support\UniqueViolation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Numbering phase (Q-007b, FR-023/024): the ONLY place an imported student can receive a new academic number, and only when the
 * file gives that student an enrollment in the numbering year (import.numbering_year_label, today 2026-2027). It uses the existing
 * AcademicNumberGeneratorService (gender + registration year + 4-digit sequence); nothing here invents a format.
 *
 *  - one short transaction per student (a savepoint inside the chunk's transaction);
 *  - a unique collision on academic_number is retried up to 3 times with a fresh read;
 *  - the sequence ceiling (9999) fails the chunk with a clear Arabic message: earlier chunks stay, this chunk rolls back whole;
 *  - students created before this import, or already numbered, are never touched;
 *  - a student created by the import with NO enrollment in the numbering year stays with the legacy study number (W_NO_ACADEMIC_NUMBER).
 */
class NumberingCommitter extends Committer
{
    public const ATTEMPTS = 3;

    private ?AcademicYear $year = null;

    private bool $yearLoaded = false;

    public function __construct(ImportLookups $lookups, private readonly AcademicNumberGeneratorService $generator)
    {
        parent::__construct($lookups);
    }

    public function commit(ImportBatch $batch, array $rows): array
    {
        $out = $this->result();
        $year = $this->numberingYear();
        $enrollments = [];
        foreach (array_chunk(array_values(array_filter(array_map(fn ($r) => $r->live_id, $rows))), 500) as $part) {
            foreach (DB::table('student_enrollments')->whereIn('id', $part)->get(['id', 'student_id', 'academic_year_id']) as $e) {
                $enrollments[(int) $e->id] = $e;
            }
        }
        $warned = [];
        foreach ($rows as $row) {
            $e = $enrollments[(int) $row->live_id] ?? null;
            if ($e === null) {
                continue;
            }
            $studentId = (int) $e->student_id;
            $student = DB::table('students')->where('id', $studentId)->whereNull('import_voided_at')->first(['id', 'academic_number', 'import_row_id']);
            if ($student === null || $student->import_row_id === null) {
                continue; // a pre-existing student: never given a number by an import
            }
            $out['live'][(int) $row->id] = $studentId;
            if ($year !== null && (int) $e->academic_year_id === (int) $year->id) {
                if ($student->academic_number === null || $student->academic_number === '') {
                    $out['created'][] = $studentId;
                    $this->assign($studentId, $year);
                }
            } elseif (($student->academic_number === null || $student->academic_number === '') && ! isset($warned[$studentId]) && ! $this->hasEnrollmentIn($studentId, $year)) {
                $warned[$studentId] = true;
                $out['notes'][(int) $row->id] = ['W_NO_ACADEMIC_NUMBER', 'لا قيد للطالب في العام ' . ($year?->name ?? config('import.numbering_year_label')) . '؛ يبقى برقمه الدراسي القديم بلا رقم أكاديمي جديد.'];
            }
            $this->afterRow($batch, 'numbering');
        }

        return $out;
    }

    private function numberingYear(): ?AcademicYear
    {
        if (! $this->yearLoaded) {
            $this->yearLoaded = true;
            $this->year = AcademicYear::query()->where('code', (string) config('import.numbering_year_label'))->first();
        }

        return $this->year;
    }

    private function hasEnrollmentIn(int $studentId, ?AcademicYear $year): bool
    {
        return $year !== null && DB::table('student_enrollments')->where('student_id', $studentId)->where('academic_year_id', $year->id)->whereNull('voided_at')->whereNull('import_voided_at')->exists();
    }

    /** @throws ImportException */
    private function assign(int $studentId, AcademicYear $year): void
    {
        $student = Student::withoutGlobalScopes()->findOrFail($studentId);
        $student->setRelation('enrolledAcademicYear', $year); // the registration year of the number is the numbering year, not the first historical year
        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            try {
                DB::transaction(function () use ($student, $studentId): void {
                    $number = $this->generator->generate($student);
                    if (! preg_match('/^\d{3}\d{4}$/', $number)) {
                        throw new ImportException('NUMBER_EXHAUSTED', 'نفد التسلسل الأكاديمي: بلغ الرقم 9999 لهذا الجنس والعام (' . $number . ')؛ لا يمكن توليد أرقام أكاديمية جديدة. توقف هذا الجزء ولم يتأثر ما سبقه.', 409);
                    }
                    DB::table('students')->where('id', $studentId)->whereNull('academic_number')->update(['academic_number' => $number, 'updated_at' => now()]);
                });

                return;
            } catch (UniqueConstraintViolationException $e) {
                if (UniqueViolation::kind($e) !== UniqueViolation::ACADEMIC_NUMBER || $attempt === self::ATTEMPTS) {
                    throw new ImportException('NUMBER_COLLISION', 'تعذّر توليد رقم أكاديمي فريد بعد ' . self::ATTEMPTS . ' محاولات؛ أعد التشغيل للاستئناف.', 409);
                }
            }
        }
    }
}
