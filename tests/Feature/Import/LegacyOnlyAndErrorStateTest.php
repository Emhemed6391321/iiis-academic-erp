<?php

namespace Tests\Feature\Import;

use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsImportFixtures;

/** Spec 007: the legacy-number-only warning (edge cases) and the «تحتوي أخطاء» state label (FR-006). */
class LegacyOnlyAndErrorStateTest extends AcademicTestCase
{
    use BuildsImportFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareImport();
    }

    protected function tearDown(): void
    {
        $this->cleanImport();
        parent::tearDown();
    }

    private function student(array $over): array
    {
        return $over + ['first_name' => 'خالد', 'father_name' => 'سالم', 'family_name' => 'الورفلي', 'gender_code' => '1', 'birth_date' => '1999-01-15'];
    }

    private function validated(array $rows): int
    {
        $id = $this->uploadRows('students', $rows)->assertStatus(201)->json('data.id');
        $this->validateBatch($id);

        return $id;
    }

    private function show(int $id)
    {
        return $this->actingAs($this->itUser())->getJson("/api/v1/import/batches/{$id}")->assertOk();
    }

    public function test_only_a_row_identified_by_the_legacy_number_alone_is_warned(): void
    {
        $id = $this->validated([
            $this->student(['legacy_study_number' => '307470001']),                                                  // row 2: legacy only
            $this->student(['identity_national_id' => '219811110003', 'legacy_study_number' => '307470002']),        // row 3
            $this->student(['identity_passport' => 'P1234567', 'legacy_study_number' => '307470003', 'nationality' => 'تونسي']), // row 4
            $this->student(['identity_admin_no' => 'A-55', 'legacy_study_number' => '307470004']),                   // row 5
        ]);

        $warned = DB::table('import_issues as i')->join('import_rows as r', 'r.id', '=', 'i.import_row_id')
            ->where('i.import_batch_id', $id)->where('i.code', 'W_LEGACY_ONLY')->pluck('r.file_row_no')->map(fn ($n) => (int) $n)->all();
        $this->assertSame([2], $warned);
        $this->assertSame('valid', DB::table('import_rows')->where('import_batch_id', $id)->where('file_row_no', 2)->value('status'), 'a warning does not block');
        $this->assertSame('تم التحقق', $this->show($id)->json('data.status_label'), 'warnings alone keep the clean label');
    }

    public function test_a_validated_batch_with_a_blocker_reads_as_having_errors(): void
    {
        $id = $this->validated([$this->student(['identity_national_id' => '12'])]);

        $this->assertSame('تحتوي أخطاء', $this->show($id)->json('data.status_label'));
        $this->assertSame('validated', DB::table('import_batches')->where('id', $id)->value('status'), 'the stored status is unchanged');
    }
}
