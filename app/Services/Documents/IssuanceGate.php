<?php

namespace App\Services\Documents;

use App\Contracts\Results\ResultsReadModel;
use App\Exceptions\Results\GateDenied;
use App\Exceptions\Results\ResultsException;
use App\Models\AcademicYear;
use App\Models\DocumentType;
use App\Models\Results\EnrollmentResult;
use App\Models\Student;
use App\Models\StudentBehavior;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\AdminSettingsService;
use App\Services\Documents\Exceptions\IssuanceBlocked;
use App\Services\Documents\Payloads\TermReportCard;
use App\Services\Results\ResultGate;
use App\Services\Results\ResultLabels;

/**
 * Every precondition of issuing, checked BEFORE a serial number is consumed. Whether a result is approved is asked of the 005
 * ResultGate / ResultsReadModel and never re-implemented here.
 */
class IssuanceGate
{
    /** Types that are lists of a whole class or branch rather than a document about one student's enrollment. */
    private const LIST_TYPES = ['SEAT_NUMBERS_LIST', 'MARK_SHEET'];

    private const ACTIVE_ENROLLMENT_TYPES = ['CONDUCT_CERTIFICATE', 'STUDENT_ID_LETTER'];

    private const SEVERE_LEVELS = ['LEVEL_3', 'LEVEL_4', 'EXPULSION'];

    /** The study year (level_order) each result document belongs to: transfer documents for years 1-2, diploma and grade 3 for year 3. */
    private const TYPE_LEVELS = [
        'TRANSFER_PASS_FORM' => [1, 2], 'TRANSFER_GENERAL_TRANSCRIPT' => [1, 2], 'TRANSFER_TRANSCRIPT' => [1, 2],
        'DIPLOMA_GENERAL_TRANSCRIPT' => [3], 'DIPLOMA_PASS_STATEMENT' => [3], 'DIPLOMA_PASS_FORM' => [3],
        'GRADE3_PASS_STATEMENT' => [3], 'GRADE3_TRANSCRIPT' => [3], 'GRADE3_FAIL_FORM' => [3],
        'S1_REPORT_CARD' => [1, 2], 'P1_REPORT_CARD' => [3], 'P2_REPORT_CARD' => [3],
    ];

    /** Documents that state the student passed; the transcripts print any approved result and stay open to everyone. */
    private const PASS_TYPES = ['TRANSFER_PASS_FORM', 'DIPLOMA_PASS_FORM', 'DIPLOMA_PASS_STATEMENT', 'GRADE3_PASS_STATEMENT'];

    public function __construct(private readonly ResultGate $resultGate, private readonly ResultsReadModel $results) {}

    /**
     * @throws IssuanceBlocked
     */
    public function check(DocumentType $type, Student $student, ?StudentEnrollment $enrollment, ?string $round, User $actor, string $term = 'YEAR'): GateResult
    {
        if (! $type->is_active) {
            throw new IssuanceBlocked('NO_TEMPLATE', 'نوع الوثيقة غير مفعّل.');
        }
        // K-1: the lists are operational sheets (print only, no serial, no archive row): they never go through the issuing pipeline.
        if (in_array($type->code, self::LIST_TYPES, true)) {
            throw new IssuanceBlocked('NO_TEMPLATE', 'قائمة أرقام الجلوس وكشف رصد الدرجات تُطبع من «كشوف تشغيلية للطباعة» ولا تُصدر برقم تسلسلي.');
        }
        if ($student->import_voided_at !== null) {
            throw new IssuanceBlocked('NOT_ENROLLED', 'سجل هذا الطالب أُبطل بتراجع عن دفعة استيراد؛ لا تصدر وثيقة له.');
        }
        if (! $actor->hasPermission($type->issuePermission())) {
            throw new IssuanceBlocked('SCOPE_FORBIDDEN', $type->scope === DocumentType::SCOPE_CENTRAL
                ? 'الوثائق المركزية تقتصر على أصحاب الصلاحية المركزية.'
                : 'لا تملك صلاحية إصدار هذا النوع من الوثائق.');
        }
        if (! $actor->hasGlobalAccessScope() && (int) $actor->branch_id !== (int) $student->branch_id) {
            throw new IssuanceBlocked('WRONG_BRANCH', 'لا يمكنك إصدار وثيقة لطالب من فرع آخر.');
        }

        // the first-semester pass document is gone: a term is printed by its report card, which never says pass or fail
        if ($term === 'S1') {
            throw new IssuanceBlocked('TERM_NOT_SUPPORTED', 'وثيقة نجاح الفصل الأول أُلغيت. اختر «بطاقة الفصل الدراسي الأول» من نوع الوثيقة.');
        }

        $enrollment = $this->resolveEnrollment($type, $student, $enrollment);
        $this->assertLevelMatches($type, $enrollment);
        $this->assertCleanConductRecord($type, $student);
        $template = $type->publishedTemplate($enrollment?->academic_year_id ? (int) $enrollment->academic_year_id : null);
        if ($template === null) {
            throw new IssuanceBlocked('NO_TEMPLATE', 'لا يوجد قالب منشور لهذا النوع من الوثائق.');
        }

        $round = $type->requires_results_approval ? ($round ?: 'FIRST') : $round;
        if (isset(TermReportCard::TERMS[$type->code])) {
            // a report card needs the approved sheets of its term only: no round, no result release
            $round = null;
            $this->assertTermMarksApproved($enrollment, TermReportCard::TERMS[$type->code]);
        } elseif ($type->requires_results_approval) {
            $this->assertResultsApproved($enrollment, (string) $round);
            $this->assertPassed($type, $enrollment, (string) $round);
            $this->assertFailed($type, $enrollment, (string) $round);
        }

        $signatories = $this->resolveSignatories($type, $template, $student);

        return new GateResult($type, $student, $enrollment, $template, $signatories, $round, 'YEAR');
    }

    private function resolveEnrollment(DocumentType $type, Student $student, ?StudentEnrollment $enrollment): ?StudentEnrollment
    {
        if (in_array($type->code, self::LIST_TYPES, true)) {
            return $enrollment;
        }
        if ($enrollment === null) {
            $yearId = AcademicYear::current()?->id;
            $enrollment = StudentEnrollment::withoutGlobalScopes()->active()->importVisible()
                ->where('student_id', $student->id)->when($yearId, fn ($q) => $q->where('academic_year_id', $yearId))
                ->orderByDesc('id')->first();
        }
        if ($enrollment === null || (int) $enrollment->student_id !== (int) $student->id || $enrollment->voided_at !== null || $enrollment->import_voided_at !== null) {
            throw new IssuanceBlocked('NOT_ENROLLED', 'الطالب غير مقيّد قيداً نشطاً في العام الدراسي المطلوب.');
        }
        // R9: these two attest present enrollment, so the enrollment must still be ENROLLED (a result document may follow a closed year)
        if (in_array($type->code, self::ACTIVE_ENROLLMENT_TYPES, true) && $enrollment->annual_status !== 'ENROLLED') {
            throw new IssuanceBlocked('NOT_ENROLLED', 'الطالب غير مقيّد قيداً نشطاً في العام الدراسي المطلوب.');
        }
        // a suspension approved from the student requests screen changes the student, not the enrollment of the year
        if (in_array($type->code, self::ACTIVE_ENROLLMENT_TYPES, true) && $student->academic_status === 'SUSPENDED') {
            throw new IssuanceBlocked('NOT_ENROLLED', 'قيد الطالب موقوف؛ لا تصدر هذه الوثيقة حتى يُجدَّد قيده.');
        }

        return $enrollment;
    }

    /** A transfer document is for years 1-2, a diploma or grade-3 document for year 3 only. */
    private function assertLevelMatches(DocumentType $type, ?StudentEnrollment $enrollment): void
    {
        $levels = self::TYPE_LEVELS[$type->code] ?? null;
        if ($levels === null || $enrollment === null) {
            return;
        }
        $level = (int) \App\Models\StudyYear::query()->whereKey($enrollment->study_year_id)->value('level_order');
        if (! in_array($level, $levels, true)) {
            throw new IssuanceBlocked('LEVEL_MISMATCH', $levels === [3]
                ? 'هذه الوثيقة لطلاب السنة الثالثة فقط.'
                : 'هذه الوثيقة لطلاب السنتين الأولى والثانية فقط.');
        }
    }

    /** The good-conduct certificate is never issued over a severe violation in the student's record (same rule as the legacy flow). */
    private function assertCleanConductRecord(DocumentType $type, Student $student): void
    {
        if ($type->code !== 'CONDUCT_CERTIFICATE') {
            return;
        }
        $severe = StudentBehavior::query()->where('student_id', $student->id)->whereIn('warning_level', self::SEVERE_LEVELS)->exists();
        if ($severe) {
            throw new IssuanceBlocked('CONDUCT_RECORD', 'لا يمكن إصدار شهادة حسن سيرة وسلوك: يوجد في سجل الطالب السلوكي مخالفة جسيمة مسجلة.');
        }
    }

    /** Every subject the rules give a mark in this term must have its sheets approved; a student with no such subject has no card. */
    private function assertTermMarksApproved(?StudentEnrollment $enrollment, string $term): void
    {
        $name = TermReportCard::card($term)['term_name'];
        $part = $enrollment === null ? ['applicable' => false, 'missing' => []] : app(TermReportCard::class)->compute($enrollment, $term);
        if (! $part['applicable']) {
            throw new IssuanceBlocked('TERM_NOT_AVAILABLE', $enrollment?->enrollment_type === 'INTISAB'
                ? 'طالب الانتساب لا بطاقة له: يُرصد له امتحان نهاية العام فقط.'
                : "قواعد العام لا تحدد درجات تُرصد في {$name}.");
        }
        if ($part['missing'] !== []) {
            $notListed = $part['not_listed'] ?? [];
            $pending = array_values(array_diff($part['missing'], $notListed));
            $says = [];
            if ($pending !== []) {
                $says[] = "درجات {$name} لم تُعتمد بعد في: " . implode('، ', $pending) . '.';
            }
            if ($notListed !== []) {
                $says[] = 'الطالب غير مدرج في كشوف ' . implode('، ', $notListed) . ' لأنه قُيّد بعد اعتمادها. اطلب فك اعتماد هذه الكشوف، ثم ارصد درجته وأعد اعتمادها.';
            }
            throw new IssuanceBlocked($pending === [] ? 'TERM_STUDENT_NOT_LISTED' : 'TERM_MARKS_NOT_APPROVED', implode(' ', $says),
                ['subjects' => $part['missing'], 'not_listed' => $notListed]);
        }
    }

    private function assertResultsApproved(?StudentEnrollment $enrollment, string $round): void
    {
        $reason = 'لا يمكن إصدار هذه الوثيقة قبل الاعتماد المركزي لنتائج الطالب.';
        if ($enrollment === null) {
            throw new IssuanceBlocked('RESULTS_NOT_APPROVED', $reason);
        }
        try {
            $this->resultGate->assert((int) $enrollment->branch_id, (int) $enrollment->academic_year_id, $round, ResultGate::OFFICIAL_DOCUMENTS);
        } catch (GateDenied) {
            throw new IssuanceBlocked('RESULTS_NOT_APPROVED', $reason);
        }
        if (! $this->results->centralApproved((int) $enrollment->id, $round)) {
            throw new IssuanceBlocked('RESULTS_NOT_APPROVED', $reason);
        }
        // the round is approved for the branch, but this student may have no result in it (passed in an earlier round)
        try {
            $this->results->forDocument((int) $enrollment->id, $round);
        } catch (ResultsException) {
            throw new IssuanceBlocked('NO_RESULT_IN_ROUND', 'لا توجد نتيجة لهذا الطالب في ' . ResultLabels::round($round) . '. اختر الدور الذي ظهرت فيه نتيجته.');
        }
    }

    private function assertPassed(DocumentType $type, StudentEnrollment $enrollment, string $round): void
    {
        if (! in_array($type->code, self::PASS_TYPES, true)) {
            return;
        }
        $outcome = $this->results->forDocument((int) $enrollment->id, $round)->outcome;
        if (! in_array($outcome, [EnrollmentResult::OUTCOME_PROMOTED, EnrollmentResult::OUTCOME_GRADUATED], true)) {
            throw new IssuanceBlocked('NOT_PASSED', 'لا تصدر هذه الوثيقة إلا لطالب ناجح. نتيجة الطالب في هذا الدور: ' . ResultLabels::outcome($outcome) . '. لطباعة درجاته اختر كشف الدرجات.');
        }
    }

    /** «وثيقة رسوب» states a final fail: a student who still has a round to sit is not refused the year yet. */
    private function assertFailed(DocumentType $type, StudentEnrollment $enrollment, string $round): void
    {
        if ($type->code !== 'GRADE3_FAIL_FORM') {
            return;
        }
        $outcome = $this->results->forDocument((int) $enrollment->id, $round)->outcome;
        if (! in_array($outcome, [EnrollmentResult::OUTCOME_FAILED, EnrollmentResult::OUTCOME_REPEAT], true)) {
            throw new IssuanceBlocked('NOT_FAILED', 'لا تصدر وثيقة الرسوب إلا لطالب راسب في نتيجته النهائية. نتيجة الطالب في هذا الدور: ' . ResultLabels::outcome($outcome) . '.');
        }
    }

    /**
     * What a required signature slot still lacks in the signatory directory, or null when it is complete (FR-005). The one
     * definition used by issuing and by the readiness list of the documents screen.
     *
     * @param  array<string, mixed>  $slot  the template slot
     * @param  array<string, mixed>|null  $row  the directory row (AdminSettingsService::getSignatoriesFor)
     */
    public static function slotProblem(array $slot, ?array $row): ?string
    {
        if (! (bool) ($slot['required'] ?? false)) {
            return null;
        }
        if ($row === null) {
            return 'الخانة غير موجودة أو غير مفعّلة';
        }
        $title = trim((string) ($row['title'] ?? $slot['fallback_title'] ?? ''));
        if ((bool) ($row['show_title'] ?? true) && $title === '') {
            return 'لا مسمى وظيفي';
        }
        if ((bool) ($row['show_name'] ?? true) && trim((string) ($row['name'] ?? '')) === '') {
            return 'لا اسم لصاحب الصفة';
        }

        return null;
    }

    /**
     * 2.18.5: what a required slot lacks, named as the settings screen names it: the slot's own label (read even when the slot
     * is switched off, so a message never shows a raw key such as approved_by) and the Arabic name of its directory.
     *
     * @param  array<string, mixed>  $slot
     * @param  array<string, mixed>|null  $row
     * @return array{label:string, document:string, problem:string, inactive:bool}|null
     */
    public static function describeSlotProblem(string $documentCode, array $slot, ?array $row): ?array
    {
        if (($problem = self::slotProblem($slot, $row)) === null) {
            return null;
        }
        $key = (string) ($slot['slot_key'] ?? '');
        $stored = $row === null
            ? \App\Models\OfficialDocumentSignatory::query()->where('document_code', $documentCode)->where('slot_key', $key)->first(['slot_label', 'is_active'])
            : null;
        $label = trim((string) ($row['slot_label'] ?? $stored?->slot_label ?? $slot['fallback_title'] ?? ''));
        $inactive = $stored !== null && ! $stored->is_active;

        return [
            'label' => $label !== '' ? $label : 'خانة التوقيع',
            'document' => \App\Models\OfficialDocumentSignatory::DOCUMENT_LABELS[$documentCode] ?? $documentCode,
            'problem' => $row === null ? ($inactive ? 'غير مفعّلة' : 'غير موجودة') : $problem,
            'inactive' => $inactive,
        ];
    }

    /** @param  array{label:string, document:string, problem:string, inactive:bool}  $missing */
    public static function signatoryMessage(array $missing): string
    {
        $where = '«الإعدادات الإدارية» ← «مسميات التوقيعات والاعتمادات»';
        if ($missing['inactive']) {
            return "لا يمكن الإصدار: خانة التوقيع «{$missing['label']}» في «{$missing['document']}» غير مفعّلة. فعّلها من {$where}.";
        }

        return "لا يمكن الإصدار: خانة التوقيع «{$missing['label']}» في «{$missing['document']}» ناقصة ({$missing['problem']}). أكملها من {$where}.";
    }

    /**
     * Every required slot of the template must be defined: a title, and a name when the slot shows names (FR-005).
     *
     * @return array<int, array{slot_key:string,title:string,name:string,show_name:bool,show_title:bool}>
     */
    private function resolveSignatories(DocumentType $type, \App\Models\DocumentTemplate $template, Student $student): array
    {
        $directory = AdminSettingsService::getSignatoriesFor($type->signatory_document_code, $student->branch_id ? (int) $student->branch_id : null);
        $out = [];
        foreach ((array) ($template->config['signature_slots'] ?? []) as $slot) {
            $key = (string) $slot['slot_key'];
            $row = $directory[$key] ?? null;
            $title = trim((string) ($row['title'] ?? $slot['fallback_title'] ?? ''));
            $name = trim((string) ($row['name'] ?? ''));
            $showName = (bool) ($row['show_name'] ?? true);
            $showTitle = (bool) ($row['show_title'] ?? true);

            if (($missing = self::describeSlotProblem((string) $type->signatory_document_code, $slot, $row)) !== null) {
                throw new IssuanceBlocked('SIGNATORY_MISSING', self::signatoryMessage($missing), ['slot_key' => $key]);
            }
            $out[] = ['slot_key' => $key, 'title' => $title, 'name' => $name, 'show_name' => $showName, 'show_title' => $showTitle, 'stamp' => ! ($type->code === 'TRANSFER_GENERAL_TRANSCRIPT' && $key === 'prepared_by')];
        }

        return $out;
    }
}
