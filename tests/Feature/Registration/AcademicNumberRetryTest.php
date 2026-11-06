<?php

namespace Tests\Feature\Registration;

use App\Models\Student;
use App\Services\AcademicNumberGeneratorService;
use App\Support\UniqueViolation;
use Illuminate\Database\UniqueConstraintViolationException;

/** T008 - research section 12: an academic_number collision is retried; an identity collision is still reported as a duplicate identity. */
class AcademicNumberRetryTest extends RegistrationTestCase
{
    private function payload(string $nid, string $number): array
    {
        $base = $this->makeStudent($this->branchA, '500000000000')->only([
            'first_name', 'father_name', 'grandfather_name', 'family_name', 'mother_name', 'birth_date', 'birth_place',
            'gender', 'nationality', 'nationality_category', 'phone', 'guardian_phone', 'branch_id', 'current_study_year_id',
            'enrolled_academic_year_id', 'department_id', 'academic_status', 'study_type',
        ]);
        $base['birth_date'] = '2005-01-01';

        return $base + ['national_id' => $nid, 'academic_number' => $number];
    }

    public function test_a_forced_academic_number_collision_is_retried_and_succeeds(): void
    {
        $this->actingAs($this->managerA);
        $gen = new class extends AcademicNumberGeneratorService {
            public int $reads = 0;

            protected function latestNumber(string $prefix): ?string
            {
                $this->reads++;
                // first read is stale (another registrar just took the number)
                return $this->reads === 1 ? null : parent::latestNumber($prefix);
            }
        };
        $proto = Student::withoutGlobalScopes()->first();
        $taken = $gen->generate($proto);          // what a stale read would hand out
        Student::withoutGlobalScopes()->whereKey($proto->id)->update(['academic_number' => $taken]);
        $gen->reads = 0;

        $tries = 0;
        $new = $gen->issueFor($proto, function (string $number) use (&$tries) {
            $tries++;

            return Student::create($this->payload('600000000001', $number));
        });

        $this->assertSame(2, $tries, 'collision retried once');
        $this->assertNotSame($taken, $new->academic_number);
        $this->assertSame(1, Student::withoutGlobalScopes()->where('academic_number', $new->academic_number)->count());
    }

    public function test_identity_collision_is_not_retried_and_is_classified_as_identity(): void
    {
        $this->actingAs($this->managerA);
        $existing = Student::withoutGlobalScopes()->where('branch_id', $this->branchA->id)->first();
        $gen = app(AcademicNumberGeneratorService::class);

        $tries = 0;
        try {
            $gen->issueFor($existing, function (string $number) use (&$tries, $existing) {
                $tries++;

                return Student::create($this->payload($existing->national_id, $number));
            });
            $this->fail('duplicate identity must surface');
        } catch (UniqueConstraintViolationException $e) {
            $this->assertSame(1, $tries, 'identity collisions are never retried');
            $this->assertSame(UniqueViolation::IDENTITY, UniqueViolation::kind($e));
        }
    }

    public function test_classifier_distinguishes_index_names_for_sqlite_and_mysql_messages(): void
    {
        $this->assertSame(UniqueViolation::ACADEMIC_NUMBER, UniqueViolation::classify('SQLSTATE[23000]: UNIQUE constraint failed: students.academic_number'));
        $this->assertSame(UniqueViolation::ACADEMIC_NUMBER, UniqueViolation::classify("Duplicate entry '1260001' for key 'students_academic_number_unique'"));
        $this->assertSame(UniqueViolation::IDENTITY, UniqueViolation::classify('UNIQUE constraint failed: students.national_id'));
        $this->assertSame(UniqueViolation::IDENTITY, UniqueViolation::classify('UNIQUE constraint failed: students.administrative_number'));
        $this->assertSame(UniqueViolation::IDENTITY, UniqueViolation::classify("Duplicate entry 'P1' for key 'students_passport_number_unique'"));
        $this->assertSame(UniqueViolation::OTHER, UniqueViolation::classify('UNIQUE constraint failed: branches.code'));
        $this->assertSame(UniqueViolation::OTHER, UniqueViolation::classify('some other error'));
    }
}
