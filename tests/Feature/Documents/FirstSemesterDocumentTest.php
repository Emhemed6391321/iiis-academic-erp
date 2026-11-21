<?php

namespace Tests\Feature\Documents;

use App\Contracts\Results\ResultsReadModel;
use App\Models\IssuedDocument;
use App\Models\Marks\MarkSheet;
use App\Models\StudentEnrollment;
use App\Services\Academic\RuleSetResolver;
use App\Services\Results\ResultGate;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Marks\BuildsSheets;
use Tests\Feature\Marks\MarksTestCase;

/** The transfer pass form for the first semester alone: approved S1 sheets are enough, no result release. */
class FirstSemesterDocumentTest extends MarksTestCase
{
    use BuildsSheets;

    private function ready(): void
    {
        Storage::fake('issued_documents');
        $this->readyMarks();
        FeatureSwitch::set('official_documents', true);
        DB::table('official_document_signatories')->where('document_code', 'transfer_pass_form')->where('slot_key', 'approved_by')
            ->update(['custom_title_override' => 'مدير المعهد', 'custom_name_override' => 'اسم المدير']);
    }

    /** Creates the S1 sheets of every semestral subject of the level; the cells of $e are filled with a full mark. */
    private function s1Sheets(StudentEnrollment $e, int $level = 1): array
    {
        $manager = $this->branchUser('branch_manager');
        $names = [];
        $sheets = [];
        foreach (app(RuleSetResolver::class)->effectiveFor($this->yearId)->subjectRules($level, 'REGULAR') as $rule) {
            $s1 = collect($rule->terms)->firstWhere('key', 'S1');
            if ($rule->termScheme !== 'SEMESTRAL' || $s1 === null) {
                continue;
            }
            $names[] = $rule->name;
            foreach (['S1_COURSEWORK' => $s1->maxCoursework, 'S1_EXAM' => $s1->maxExam] as $period => $max) {
                $sheet = $this->sheetFor($manager, $this->sheetPayload($period, $level, (int) $rule->officialCode));
                DB::table('marks')->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $e->id)->update(['raw_value' => $max / 100, 'entry_status' => 'VALUE']);
                DB::table('mark_sheets')->where('id', $sheet->id)->update(['status' => MarkSheet::STATUS_BRANCH_APPROVED, 'requires_central' => false]);
                $sheets[$rule->name][$period] = $sheet;
            }
        }

        return [$names, $sheets];
    }

    private function body(StudentEnrollment $e, string $term = 'S1'): array
    {
        return ['document_type' => 'TRANSFER_PASS_FORM', 'student_id' => $e->student_id, 'enrollment_id' => $e->id, 'term' => $term];
    }

    private function officer()
    {
        return $this->userWithRole('branch_exams_officer', $this->branchA);
    }

    public function test_s1_issues_with_only_the_approved_s1_sheets_and_no_release(): void
    {
        $this->ready();
        $e = $this->enrollmentFor($this->branchA);
        $this->s1Sheets($e);

        $id = $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(201)->json('data.id');
        $doc = IssuedDocument::withoutGlobalScopes()->findOrFail($id);
        $bytes = Storage::disk('issued_documents')->get($doc->file_path);
        $this->assertSame('S1', $doc->term);
        $this->assertStringContainsString('وثيقة نجاح - الفصل الدراسي الأول', $bytes);
        $this->assertStringContainsString('ناجح في الفصل الأول', $bytes);
        $this->assertStringContainsString('data-signature="approved_by"', $bytes);
        $this->assertStringNotContainsString('النسبة المئوية', $bytes);

        // a reissue keeps the term
        $new = app(\App\Services\Documents\DocumentIssuanceService::class)->reissue($doc, 'سبب', $this->officer());
        $this->assertSame('S1', $new->term);
    }

    public function test_a_draft_s1_sheet_refuses_and_names_the_subject(): void
    {
        $this->ready();
        $e = $this->enrollmentFor($this->branchA);
        [$names, $sheets] = $this->s1Sheets($e);
        $subject = $names[0];
        DB::table('mark_sheets')->where('id', $sheets[$subject]['S1_EXAM']->id)->update(['status' => MarkSheet::STATUS_DRAFT]);

        $r = $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(422);
        $this->assertSame('S1_MARKS_NOT_APPROVED', $r->json('gate'));
        $this->assertStringContainsString('درجات الفصل الأول لم تُعتمد بعد في', $r->json('message'));
        $this->assertStringContainsString($subject, $r->json('message'));
    }

    public function test_a_level_three_student_is_refused_for_s1(): void
    {
        $this->ready();
        $e = $this->enrollmentFor($this->branchA, 'REGULAR', 3);

        $r = $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(422);
        $this->assertSame('TERM_NOT_AVAILABLE', $r->json('gate'));
    }

    public function test_a_foreign_branch_student_is_a_422_like_a_missing_one(): void
    {
        $this->ready();
        $e = $this->enrollmentFor($this->branchB);

        $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(422)->assertJsonValidationErrors('student_id');
    }

    public function test_year_stays_as_before_and_coexists_with_s1(): void
    {
        $this->ready();
        $fake = new FakeResultsReadModel();
        $this->app->instance(ResultsReadModel::class, $fake);
        $this->mock(ResultGate::class, fn ($m) => $m->shouldReceive('assert')->byDefault());
        $e = $this->enrollmentFor($this->branchA);

        // without a release the year form is still refused
        $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($e, 'YEAR'))->assertStatus(422)->assertJson(['gate' => 'RESULTS_NOT_APPROVED']);

        $subjects = [['name' => 'مادة', 'max' => 10000, 'min' => 5000, 'mark' => 7000, 'coursework' => 2000, 'exam' => 5000, 'status' => 'PASS', 'outcome' => 'PASS']];
        $fake->put($e->id, 'FIRST', FakeResultsReadModel::view($e->id, $e->academic_year_id, $e->branch_id, $subjects, ['type' => 'REGULAR', 'round' => 'FIRST', 'totals' => ['total_mark' => 7000, 'total_max' => 10000]]));
        $this->s1Sheets($e);

        $year = $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($e, 'YEAR'))->assertStatus(201)->json('data.id');
        $s1 = $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($e, 'S1'))->assertStatus(201)->json('data.id');

        $this->assertNull(IssuedDocument::withoutGlobalScopes()->find($year)->term);
        $this->assertSame('S1', IssuedDocument::withoutGlobalScopes()->find($s1)->term);
        $this->assertSame('VALID', IssuedDocument::withoutGlobalScopes()->find($year)->status);
        $this->assertSame('VALID', IssuedDocument::withoutGlobalScopes()->find($s1)->status);
    }
}
