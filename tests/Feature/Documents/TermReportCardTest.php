<?php

namespace Tests\Feature\Documents;

use App\Models\DocumentType;
use App\Models\IssuedDocument;
use App\Models\Marks\Mark;
use App\Services\Documents\VerificationService;
use App\Models\Marks\MarkSheet;
use App\Models\RuleSetVersion;
use App\Models\StudentEnrollment;
use App\Services\Academic\RuleSetResolver;
use App\Services\Academic\RuleSetVersionService;
use App\Services\Documents\Payloads\TermReportCard;
use App\Services\Documents\TemplatePreview;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Marks\BuildsSheets;
use Tests\Feature\Marks\MarksTestCase;

/**
 * The report cards of the first semester (years 1-2) and of the two periods (year 3): approved sheets are enough, every subject
 * carries a grade, a subject under half of its mark reads «يحتاج إلى متابعة», and nothing says pass or fail.
 */
class TermReportCardTest extends MarksTestCase
{
    use BuildsSheets;

    private const PERIODS = ['S1' => ['S1_COURSEWORK', 'S1_EXAM'], 'P1' => ['P1_COURSEWORK', 'P1_EXAM'], 'P2' => ['P2_COURSEWORK', 'P2_EXAM']];

    private function ready(bool $split = false): void
    {
        Storage::fake('issued_documents');
        if ($split) {
            $this->publishSplitRules();
            $this->openMarksModule();
        } else {
            $this->readyMarks([]);
        }
        foreach (array_merge(...array_values(self::PERIODS)) as $period) {
            $this->openPeriod($period);
        }
        FeatureSwitch::set('official_documents', true);
        DB::table('official_document_signatories')->where('document_code', 'term_report_card')->where('slot_key', 'approved_by')
            ->update(['custom_title_override' => 'مدير المعهد', 'custom_name_override' => 'اسم المدير']);
    }

    /** Year 3 with each period split: 6 for the work and 10 for the exam (two periods = the 32 of the year coursework). */
    private function publishSplitRules(): void
    {
        $this->actingAs($this->superAdmin());
        $versionId = $this->draftFromFixture($this->yearId, 'y2018_plus', function (array $raw): array {
            foreach ($raw['rules'] as &$rule) {
                if ($rule['level'] === 3 && $rule['enrollment_type'] === 'REGULAR' && (float) $rule['max_coursework'] === 32.0) {
                    foreach ($rule['terms'] as &$term) {
                        if ($term['kind'] === 'PERIOD') {
                            $term['max_coursework'] = 6;
                            $term['max_exam'] = 10;
                        }
                    }
                    unset($term);
                }
            }

            return $raw;
        });
        $this->version = app(RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($versionId));
    }

    /**
     * Opens and approves the sheets of the term for every subject that has a cell in it; the cells of $e get $share of their maximum.
     *
     * @return array{0: string[], 1: array<string, array<string, MarkSheet>>}
     */
    private function termSheets(StudentEnrollment $e, string $term, int $level, float $share = 1.0): array
    {
        $manager = $this->branchUser('branch_manager');
        [$cwPeriod, $exPeriod] = self::PERIODS[$term];
        $names = [];
        $sheets = [];
        foreach (app(RuleSetResolver::class)->effectiveFor($this->yearId)->subjectRules($level, 'REGULAR') as $rule) {
            foreach (['coursework' => $cwPeriod, 'exam' => $exPeriod] as $field => $period) {
                if (! $rule->hasCell($term, $field)) {
                    continue;
                }
                $sheet = $this->sheetFor($manager, $this->sheetPayload($period, $level, (int) $rule->officialCode));
                $max = (float) DB::table('marks')->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $e->id)->value('max_value');
                DB::table('marks')->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $e->id)
                    ->update(['raw_value' => round($max * $share, 2), 'entry_status' => Mark::VALUE]);
                DB::table('mark_sheets')->where('id', $sheet->id)->update(['status' => MarkSheet::STATUS_BRANCH_APPROVED, 'requires_central' => false]);
                $sheets[$rule->name][$period] = $sheet;
                $names[$rule->name] = $rule->name;
            }
        }

        return [array_values($names), $sheets];
    }

    private function body(StudentEnrollment $e, string $type = 'S1_REPORT_CARD'): array
    {
        return ['document_type' => $type, 'student_id' => $e->student_id, 'enrollment_id' => $e->id, 'round' => 'FIRST'];
    }

    private function officer()
    {
        return $this->userWithRole('branch_exams_officer', $this->branchA);
    }

    /** @return array{0: IssuedDocument, 1: string, 2: array<string, mixed>} the document, its archived bytes and its stored payload */
    private function issue(StudentEnrollment $e, string $type = 'S1_REPORT_CARD'): array
    {
        $id = $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($e, $type))->assertStatus(201)->json('data.id');
        $doc = IssuedDocument::withoutGlobalScopes()->findOrFail($id);
        $payload = json_decode((string) DB::table('issued_document_snapshots')->where('issued_document_id', $id)->value('payload'), true);

        return [$doc, Storage::disk('issued_documents')->get($doc->file_path), $payload];
    }

    public function test_the_two_types_are_seeded_as_branch_documents_signed_by_the_director_alone(): void
    {
        foreach (['S1_REPORT_CARD' => ['SRC', 'بطاقة الفصل الدراسي الأول'], 'P1_REPORT_CARD' => ['PRC', 'بطاقة الفترة الأولى']] as $code => [$prefix, $name]) {
            $type = DocumentType::query()->where('code', $code)->firstOrFail();
            $this->assertSame([$prefix, $name, 'BRANCH', 'term_report_card', 'documents.term_report_card'], [$type->serial_prefix, $type->name_ar, $type->scope, $type->signatory_document_code, $type->template_view]);
            $this->assertFalse((bool) $type->requires_results_approval);
            $this->assertSame(['approved_by'], array_column((array) $type->publishedTemplate(null)->config['signature_slots'], 'slot_key'));
        }

        $before = [DB::table('document_types')->count(), DB::table('document_templates')->count()];
        (require database_path('migrations/2027_02_19_000002_add_term_report_card_document_types.php'))->up();
        $this->assertSame($before, [DB::table('document_types')->count(), DB::table('document_templates')->count()], 'running it again adds nothing');

        // 2.18.3: renamed to «بطاقة» by a new published template version; running the rename again changes nothing
        $this->assertSame('بطاقة الفصل الدراسي الأول', DocumentType::query()->where('code', 'S1_REPORT_CARD')->firstOrFail()->publishedTemplate(null)->config['title']);
        $templates = DB::table('document_templates')->count();
        (require database_path('migrations/2027_02_21_000001_rename_term_report_cards_to_bitaqa.php'))->up();
        $this->assertSame($templates, DB::table('document_templates')->count());
    }

    public function test_the_first_semester_card_issues_from_approved_sheets_with_a_grade_per_subject_and_no_verdict(): void
    {
        $this->ready();
        $e = $this->enrollmentFor($this->branchA);
        [$names] = $this->termSheets($e, 'S1', 1);

        [$doc, $bytes, $payload] = $this->issue($e);

        $this->assertStringStartsWith('SRC-', (string) $doc->serial_label);
        $this->assertSame(app(\App\Services\Academic\RuleSetResolver::class)->effectiveVersion((int) $e->academic_year_id)->id, (int) \Illuminate\Support\Facades\DB::table('issued_document_snapshots')->where('issued_document_id', $doc->id)->value('rule_set_version_id'), 'FR-019: a term card archives the pack it was computed with');
        $this->assertNull($doc->term);
        $this->assertNull($doc->round);
        $this->assertNull($doc->result_label);
        $this->assertSame('VALID', $doc->status);
        $this->assertCount(count($names), $payload['rows']);
        $this->assertSame(['ممتاز'], array_values(array_unique(array_column($payload['rows'], 'grade'))));
        $this->assertSame('100', $payload['totals']['percentage']);
        $this->assertArrayNotHasKey('result', $payload['totals']);

        $this->assertStringContainsString('بطاقة الفصل الدراسي الأول', $bytes);
        $this->assertStringContainsString('أعمال الفصل', $bytes);
        $this->assertStringContainsString('امتحان الفصل', $bytes);
        $this->assertStringContainsString('النجاح والرسوب يُحددان في نهاية العام', $bytes);
        $this->assertStringContainsString('data-signature="approved_by"', $bytes);
        $this->assertTrue($payload['card']['show_total']);
        $this->assertSame(1, substr_count($bytes, '<th>المجموع</th>'), 'the total column');
        $this->assertStringContainsString('المجموع الكلي', $bytes);
        $this->assertStringNotContainsString('ناجح', $bytes);
        $this->assertStringNotContainsString('راسب', $bytes);
    }

    public function test_a_subject_under_half_reads_follow_up_and_never_fail(): void
    {
        $this->ready();
        $e = $this->enrollmentFor($this->branchA);
        [$names, $sheets] = $this->termSheets($e, 'S1', 1, 0.7);
        $weak = $names[0];
        foreach ($sheets[$weak] as $sheet) {
            $max = (float) DB::table('marks')->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $e->id)->value('max_value');
            DB::table('marks')->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $e->id)->update(['raw_value' => round($max * 0.4, 2)]);
        }
        $absent = $names[1];
        DB::table('marks')->where('mark_sheet_id', $sheets[$absent]['S1_EXAM']->id)->where('enrollment_id', $e->id)
            ->update(['raw_value' => null, 'entry_status' => Mark::ABSENT_UNEXCUSED]);

        [, $bytes, $payload] = $this->issue($e);
        $grades = array_column($payload['rows'], 'grade', 'subject');

        $this->assertSame(TermReportCard::FOLLOW_UP, $grades[$weak]);
        $this->assertSame('غائب', $grades[$absent]);
        $this->assertSame('جيد', $grades[$names[2]], '70% of the term mark');
        $this->assertStringContainsString('يحتاج إلى متابعة', $bytes);
        $this->assertStringNotContainsString('راسب', $bytes);
        $this->assertStringNotContainsString('ناجح', $bytes);
    }

    public function test_half_is_judged_after_rounding_like_the_rule_engine(): void
    {
        $this->ready();
        $e = $this->enrollmentFor($this->branchA);
        [$names, $sheets] = $this->termSheets($e, 'S1', 1, 0.5);
        [$roundsUp, $under] = [$names[0], $names[1]];
        // HALF_UP: half minus 0.5 rounds back to half; half minus 0.75 rounds down below it
        DB::table('marks')->where('mark_sheet_id', $sheets[$roundsUp]['S1_EXAM']->id)->where('enrollment_id', $e->id)->decrement('raw_value', 0.5);
        DB::table('marks')->where('mark_sheet_id', $sheets[$under]['S1_EXAM']->id)->where('enrollment_id', $e->id)->decrement('raw_value', 0.75);

        [, , $payload] = $this->issue($e);
        $grades = array_column($payload['rows'], 'grade', 'subject');

        $this->assertSame('مقبول', $grades[$roundsUp]);
        $this->assertSame(TermReportCard::FOLLOW_UP, $grades[$under]);
        $this->assertSame('مقبول', $grades[$names[2]]);
    }

    public function test_a_sheet_not_approved_yet_refuses_and_names_the_subject_before_any_serial(): void
    {
        $this->ready();
        $e = $this->enrollmentFor($this->branchA);
        [$names, $sheets] = $this->termSheets($e, 'S1', 1);
        $subject = $names[0];
        DB::table('mark_sheets')->where('id', $sheets[$subject]['S1_EXAM']->id)->update(['status' => MarkSheet::STATUS_DRAFT]);

        $r = $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(422);

        $this->assertSame('TERM_MARKS_NOT_APPROVED', $r->json('gate'));
        $this->assertStringContainsString('درجات الفصل الدراسي الأول لم تُعتمد بعد في', $r->json('message'));
        $this->assertStringContainsString($subject, $r->json('message'));
        $this->assertSame(0, DB::table('issued_documents')->count());
    }

    public function test_a_student_enrolled_after_the_approval_is_told_to_unlock_the_sheet(): void
    {
        $this->ready();
        $e = $this->enrollmentFor($this->branchA);
        [$names, $sheets] = $this->termSheets($e, 'S1', 1);
        // the sheets of the first subject were approved before the student was enrolled: no row for the student
        DB::table('marks')->whereIn('mark_sheet_id', collect($sheets[$names[0]])->pluck('id')->all())->where('enrollment_id', $e->id)->delete();

        $r = $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(422);

        $this->assertSame('TERM_STUDENT_NOT_LISTED', $r->json('gate'));
        $this->assertStringContainsString('الطالب غير مدرج في كشوف ' . $names[0], $r->json('message'));
        $this->assertStringContainsString('اطلب فك اعتماد', $r->json('message'));
        $this->assertStringNotContainsString('لم تُعتمد بعد', $r->json('message'));

        // with another subject still a draft, the message says both things
        DB::table('mark_sheets')->where('id', $sheets[$names[1]]['S1_EXAM']->id)->update(['status' => MarkSheet::STATUS_DRAFT]);
        $r = $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(422);
        $this->assertSame('TERM_MARKS_NOT_APPROVED', $r->json('gate'));
        $this->assertStringContainsString('لم تُعتمد بعد في: ' . $names[1] . '.', $r->json('message'));
        $this->assertStringContainsString('الطالب غير مدرج في كشوف ' . $names[0], $r->json('message'));
        $this->assertSame(0, DB::table('issued_documents')->count());
    }

    public function test_each_card_belongs_to_its_years(): void
    {
        $this->ready();
        $first = $this->enrollmentFor($this->branchA);
        $third = $this->enrollmentFor($this->branchA, 'REGULAR', 3);

        $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($third))
            ->assertStatus(422)->assertJson(['gate' => 'LEVEL_MISMATCH', 'message' => 'هذه الوثيقة لطلاب السنتين الأولى والثانية فقط.']);
        $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($first, 'P1_REPORT_CARD'))
            ->assertStatus(422)->assertJson(['gate' => 'LEVEL_MISMATCH', 'message' => 'هذه الوثيقة لطلاب السنة الثالثة فقط.']);
    }

    public function test_an_intisab_student_has_no_card(): void
    {
        $this->ready();
        $e = $this->enrollmentFor($this->branchA, 'INTISAB');

        $r = $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(422);

        $this->assertSame('TERM_NOT_AVAILABLE', $r->json('gate'));
        $this->assertStringContainsString('طالب الانتساب لا بطاقة له', $r->json('message'));
    }

    public function test_the_cancelled_pass_document_is_refused_for_a_term_too(): void
    {
        $this->ready();
        $e = $this->enrollmentFor($this->branchA);
        $this->termSheets($e, 'S1', 1);

        $r = $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', ['document_type' => 'TRANSFER_PASS_FORM', 'student_id' => $e->student_id, 'enrollment_id' => $e->id, 'term' => 'S1'])
            ->assertStatus(422);

        $this->assertSame('NO_TEMPLATE', $r->json('gate'));
        $this->assertSame(0, DB::table('issued_documents')->count());
    }

    public function test_a_period_without_an_exam_in_the_rules_prints_the_work_column_alone(): void
    {
        $this->ready();
        $e = $this->enrollmentFor($this->branchA, 'REGULAR', 3);
        $this->termSheets($e, 'P1', 3, 0.9);
        foreach (['BRANCH' => ['B-77', $e->branch_id], 'CENTRAL' => ['C-99', 0]] as $scope => [$number, $key]) {
            DB::table('seat_numbers')->insert(['academic_year_id' => $this->yearId, 'scope' => $scope, 'branch_id' => $e->branch_id, 'branch_key' => $key, 'study_level_id' => $e->study_year_id, 'enrollment_id' => $e->id, 'sequence' => 1, 'seat_number' => $number, 'issued_by' => 1, 'issued_at' => now()]);
        }
        DB::table('student_enrollments')->where('id', $e->id)->update(['seat_number' => 'C-99']); // the last issued one

        [$doc, $bytes, $payload] = $this->issue($e, 'P1_REPORT_CARD');

        $this->assertSame('B-77', $payload['student']['seat_no'], 'a period card shows the branch number, not the diploma one');
        $this->assertStringStartsWith('PRC-', (string) $doc->serial_label);
        $this->assertTrue($payload['card']['show_coursework']);
        $this->assertFalse($payload['card']['show_exam']);
        $this->assertFalse($payload['card']['show_total'], 'with one column the total would repeat it');
        $this->assertSame(0, substr_count($bytes, '<th>المجموع</th>'), 'no total column, only the totals row');
        $this->assertStringContainsString('colspan="2" class="c">المجموع الكلي', $bytes);
        $this->assertStringNotContainsString('<td colspan="2"></td>', $bytes, 'no blank cells without a total column');
        $this->assertStringContainsString('بطاقة الفترة الأولى', $bytes);
        $this->assertStringContainsString('أعمال الفترة', $bytes);
        $this->assertStringNotContainsString('امتحان الفترة', $bytes);
        $this->assertSame(['ممتاز'], array_values(array_unique(array_column($payload['rows'], 'grade'))));
    }

    public function test_a_split_period_needs_both_sheets_and_prints_work_and_exam(): void
    {
        $this->ready(true);
        $e = $this->enrollmentFor($this->branchA, 'REGULAR', 3);
        [$names, $sheets] = $this->termSheets($e, 'P1', 3);
        $split = collect($sheets)->filter(fn (array $byPeriod) => isset($byPeriod['P1_EXAM']))->keys()->all();
        $this->assertNotEmpty($split);

        // the exam sheet of one subject is still a draft: no card
        DB::table('mark_sheets')->where('id', $sheets[$split[0]]['P1_EXAM']->id)->update(['status' => MarkSheet::STATUS_DRAFT]);
        $r = $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($e, 'P1_REPORT_CARD'))->assertStatus(422);
        $this->assertSame('TERM_MARKS_NOT_APPROVED', $r->json('gate'));
        $this->assertStringContainsString('درجات الفترة الأولى لم تُعتمد بعد في', $r->json('message'));
        $this->assertStringContainsString($split[0], $r->json('message'));

        DB::table('mark_sheets')->where('id', $sheets[$split[0]]['P1_EXAM']->id)->update(['status' => MarkSheet::STATUS_BRANCH_APPROVED]);
        [, $bytes, $payload] = $this->issue($e, 'P1_REPORT_CARD');
        $row = collect($payload['rows'])->firstWhere('subject', $split[0]);

        $this->assertSame(['6', '10', '16', '16', 'ممتاز'], [$row['coursework'], $row['exam'], $row['total'], $row['max'], $row['grade']]);
        $this->assertTrue($payload['card']['show_exam']);
        $this->assertStringContainsString('امتحان الفترة', $bytes);
        $this->assertCount(count($names), $payload['rows']);
    }

    /** 2.24.0: the second-period card is the first-period card over the P2 cells. */
    public function test_the_second_period_card_prints_the_second_period_only(): void
    {
        $this->ready(true);
        $first = DocumentType::query()->where('code', 'P1_REPORT_CARD')->firstOrFail();
        $second = DocumentType::query()->where('code', 'P2_REPORT_CARD')->firstOrFail();
        $this->assertSame(['PSC', 'بطاقة الفترة الثانية', 'term_report_card', $first->template_view], [$second->serial_prefix, $second->name_ar, $second->signatory_document_code, $second->template_view]);
        $this->assertSame(['title' => 'بطاقة الفترة الثانية'] + $first->publishedTemplate(null)->config, ['title' => $second->publishedTemplate(null)->config['title']] + $second->publishedTemplate(null)->config);
        $before = [DB::table('document_types')->count(), DB::table('document_templates')->count()];
        (require database_path('migrations/2027_03_22_000002_add_second_period_report_card.php'))->up();
        $this->assertSame($before, [DB::table('document_types')->count(), DB::table('document_templates')->count()], 'running it again adds nothing');

        $e = $this->enrollmentFor($this->branchA, 'REGULAR', 3);
        $this->termSheets($e, 'P1', 3);
        $r = $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($e, 'P2_REPORT_CARD'))->assertStatus(422);
        $this->assertSame('TERM_MARKS_NOT_APPROVED', $r->json('gate'), 'approved first-period sheets do not open the second card');
        $this->assertStringContainsString('درجات الفترة الثانية لم تُعتمد بعد في', $r->json('message'));

        [$names] = $this->termSheets($e, 'P2', 3, 0.5);
        [$doc, $bytes, $payload] = $this->issue($e, 'P2_REPORT_CARD');
        $this->assertStringStartsWith('PSC-', (string) $doc->serial_label);
        $this->assertStringContainsString('بطاقة الفترة الثانية', $bytes);
        $this->assertStringNotContainsString('الفترة الأولى', $bytes);
        $this->assertCount(count($names), $payload['rows']);
        $row = collect($payload['rows'])->firstWhere('max', '16');
        $this->assertSame(['3', '5', '8'], [$row['coursework'], $row['exam'], $row['total']], 'the second-period marks, not the full first-period ones');

        $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($this->enrollmentFor($this->branchA), 'P2_REPORT_CARD'))
            ->assertStatus(422)->assertJson(['gate' => 'LEVEL_MISMATCH']);
    }

    public function test_the_template_preview_renders_a_sample_card(): void
    {
        $template = DocumentType::query()->where('code', 'P1_REPORT_CARD')->firstOrFail()->publishedTemplate(null);

        $out = app(TemplatePreview::class)->render($template, now());

        $this->assertStringContainsString('بطاقة الفترة الأولى', $out['bytes']);
        $this->assertStringContainsString('مقرر تجريبي', $out['bytes']);
    }

    public function test_a_branch_user_cannot_issue_a_card_for_another_branch(): void
    {
        $this->ready();
        $e = $this->enrollmentFor($this->branchB);

        $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(422)->assertJsonValidationErrors('student_id');
    }

    public function test_marks_print_without_trailing_zeros_and_rows_fill_the_page(): void
    {
        $fmt = new \ReflectionMethod(\App\Services\Documents\Payloads\TermReportCard::class, 'fmt');
        $card = app(\App\Services\Documents\Payloads\TermReportCard::class);
        $this->assertSame(['12', '12.5', '12.25', '0'], [$fmt->invoke($card, 1200), $fmt->invoke($card, 1250), $fmt->invoke($card, 1225), $fmt->invoke($card, 0)]);
        $this->assertSame('7.2', \App\Services\Documents\Payloads\TermReportCard::rowHeight(12));
        $this->assertSame('9.5', \App\Services\Documents\Payloads\TermReportCard::rowHeight(4), 'few subjects: rows stop growing');
        $this->assertSame('5.2', \App\Services\Documents\Payloads\TermReportCard::rowHeight(20), 'many subjects: rows stop shrinking');
    }
    /** 2.18.3: the QR page of a valid card shows the whole card; the JSON answer and a revoked card show no marks. */
    public function test_the_qr_page_shows_the_whole_card_while_it_is_valid(): void
    {
        $this->ready();
        $e = $this->enrollmentFor($this->branchA);
        [$names] = $this->termSheets($e, 'S1', 1);
        [$doc, , $payload] = $this->issue($e);

        $page = $this->get('/verify/' . $doc->document_uuid)->assertOk()->getContent();
        $this->assertStringContainsString('data-verify-card', $page);
        $this->assertSame(count($names), substr_count($page, 'data-verify-row'));
        $this->assertStringContainsString($names[0], $page);
        $this->assertStringContainsString($payload['totals']['mark'], $page);
        $this->assertStringContainsString('بطاقة الفصل الدراسي الأول', $page);

        $json = $this->getJson('/api/v1/verify/' . $doc->document_uuid)->assertOk();
        $this->assertSame(VerificationService::WHITELIST, array_keys($json->json('data.document')));
        $this->assertArrayNotHasKey('card', $json->json('data'));

        DB::table('issued_documents')->where('id', $doc->id)->update(['status' => IssuedDocument::STATUS_REVOKED, 'revoked_at' => now()]);
        $this->assertStringNotContainsString('data-verify-card', $this->get('/verify/' . $doc->document_uuid)->assertOk()->getContent());
    }

    public function test_the_cards_have_their_own_signature_slot_named_after_them(): void
    {
        $slot = DB::table('official_document_signatories')->where('document_code', 'term_report_card')->where('slot_key', 'approved_by')->first();
        $this->assertNotNull($slot);
        $this->assertSame('يعتمد / مدير المعهد', $slot->slot_label);
        $this->assertTrue((bool) $slot->is_active);
        $this->assertSame('بطاقة الفصل الدراسي الأول وبطاقتا الفترتين الأولى والثانية', \App\Models\OfficialDocumentSignatory::DOCUMENT_LABELS['term_report_card']);

        // the migration copies the pass form's director slot once, switched on, and leaves the pass form as it is
        DB::table('official_document_signatories')->where('document_code', 'term_report_card')->delete();
        DB::table('document_types')->whereIn('code', ['S1_REPORT_CARD', 'P1_REPORT_CARD'])->update(['signatory_document_code' => 'transfer_pass_form']);
        DB::table('official_document_signatories')->where('document_code', 'transfer_pass_form')->where('slot_key', 'approved_by')
            ->update(['is_active' => false, 'show_name' => true, 'custom_title_override' => 'مدير فرع المعهد', 'custom_name_override' => 'اسم المدير']);
        $migration = require database_path('migrations/2027_02_28_000002_give_term_report_cards_their_own_signature.php');
        $migration->up();
        $migration->up();

        $copies = DB::table('official_document_signatories')->where('document_code', 'term_report_card')->get();
        $this->assertCount(1, $copies);
        $this->assertSame(['مدير فرع المعهد', 'اسم المدير', true, true, true], [$copies[0]->custom_title_override, $copies[0]->custom_name_override, (bool) $copies[0]->is_active, (bool) $copies[0]->show_title, (bool) $copies[0]->show_name]);
        $this->assertFalse((bool) DB::table('official_document_signatories')->where('document_code', 'transfer_pass_form')->where('slot_key', 'approved_by')->value('is_active'));
        $this->assertSame(['term_report_card'], DB::table('document_types')->whereIn('code', ['S1_REPORT_CARD', 'P1_REPORT_CARD'])->distinct()->pluck('signatory_document_code')->all());
    }

    public function test_a_switched_off_slot_is_refused_with_its_label_and_document_never_its_key(): void
    {
        $this->ready();
        $e = $this->enrollmentFor($this->branchA);
        $this->termSheets($e, 'S1', 1);
        DB::table('official_document_signatories')->where('document_code', 'term_report_card')->where('slot_key', 'approved_by')->update(['is_active' => false]);
        \App\Services\AdminSettingsService::clearCache();

        $message = (string) $this->actingAs($this->officer())->postJson('/api/v1/documents/issue', $this->body($e))
            ->assertStatus(422)->assertJson(['gate' => 'SIGNATORY_MISSING'])->json('message');

        $this->assertStringContainsString('«يعتمد / مدير المعهد»', $message);
        $this->assertStringContainsString('«بطاقة الفصل الدراسي الأول وبطاقتا الفترتين الأولى والثانية»', $message);
        $this->assertStringContainsString('غير مفعّلة', $message);
        $this->assertStringContainsString('مسميات التوقيعات والاعتمادات', $message);
        $this->assertStringNotContainsString('approved_by', $message);
    }
    public function test_the_branch_term_marks_sheet_lists_students_by_name_with_their_subject_totals(): void
    {
        $this->ready(true);
        $zaid = $this->enrollmentFor($this->branchA, 'REGULAR', 3, ['first_name' => 'زيد']);
        $ahmad = $this->enrollmentFor($this->branchA, 'REGULAR', 3, ['first_name' => 'أحمد']);
        $this->termSheets($zaid, 'P1', 3);
        $this->termSheets($zaid, 'P2', 3, 0.5);
        $this->enrollmentFor($this->branchB, 'REGULAR', 3, ['first_name' => 'ياسر']);
        $this->enrollmentFor($this->branchA, 'INTISAB', 3, ['first_name' => 'منتسب']);
        $url = fn (string $sheet, int $level = 3) => '/api/v1/documents/sheets/term-marks?' . http_build_query(['sheet' => $sheet, 'year' => $this->yearId, 'level' => $this->level($level)->id]);
        $manager = $this->branchUser('branch_manager');

        $html = $this->actingAs($manager)->get($url('P1P2'))->assertOk()->getContent();
        $this->assertStringContainsString('كشف درجات الفترة الأولى والثانية', $html);
        $this->assertLessThan(strpos($html, 'زيد'), strpos($html, 'أحمد'), 'alphabetical order');
        $this->assertStringNotContainsString('ياسر', $html, 'own branch only');
        $this->assertStringNotContainsString('منتسب', $html, 'no term mark, so no row with a zero');
        $this->assertStringContainsString('طلبة الانتساب (1)', $html);
        $this->assertStringContainsString('ف1', $html);
        $this->assertStringContainsString('ف2', $html);
        $this->assertStringContainsString('">—</td>', $html, 'Ahmad has no approved row');

        $p1 = $this->actingAs($manager)->get($url('P1'))->assertOk()->getContent();
        $this->assertStringContainsString('كشف درجات الفترة الأولى', $p1);
        $this->assertStringContainsString('100%', $p1);
        $this->actingAs($manager)->getJson($url('S1'))->assertStatus(422)->assertJson(['code' => 'WRONG_LEVEL']);
        $this->actingAs($manager)->getJson($url('P1', 1))->assertStatus(422);
        $this->actingAs($manager)->get($url('S1', 1))->assertOk();
    }
}
