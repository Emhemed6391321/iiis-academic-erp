<?php

namespace App\Services\Documents;

use App\Models\DocumentTemplate;
use App\Models\DocumentType;
use App\Models\Marks\SeatNumber;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Services\AdminSettingsService;
use App\Services\Documents\Payloads\PassFormPayload;
use App\Services\Documents\Payloads\TermReportCard;
use App\Services\Results\ResultLabels;
use App\Services\SecureFileVaultService;
use App\Support\Documents\HijriDate;
use Carbon\CarbonInterface;

/**
 * Builds the fixed payload of contracts/services.md. It prints, it never judges: results (`rows`, `totals`) are filled by the document
 * family builders from the approved result only (US1/US4/US5). Signatories come from the SERVER directory (AdminSettingsService::
 * getSignatoriesFor), never from the admin-only settings endpoint. Digits are Latin everywhere.
 */
class DocumentPayloadBuilder
{
    /** Document types whose result part is the pass-form family (US1). */
    public const PASS_FORM_TYPES = ['TRANSFER_PASS_FORM', 'DIPLOMA_PASS_FORM'];

    /**
     * Every document that prints an approved result (US1/US4/US5): the pass forms, the transcripts and the pass statements. They all
     * read the same ResultsReadModel part; a statement just does not print the subject table.
     */
    public const RESULT_TYPES = [
        'TRANSFER_PASS_FORM', 'DIPLOMA_PASS_FORM', 'TRANSFER_GENERAL_TRANSCRIPT',
        'DIPLOMA_GENERAL_TRANSCRIPT', 'DIPLOMA_PASS_STATEMENT', 'GRADE3_PASS_STATEMENT', 'GRADE3_TRANSCRIPT', 'TRANSFER_TRANSCRIPT',
        'GRADE3_FAIL_FORM',
    ];

    public function __construct(private readonly PassFormPayload $passForms) {}

    /**
     * @return array<string, mixed>
     */
    public function build(DocumentType $type, DocumentTemplate $template, Student $student, ?StudentEnrollment $enrollment, CarbonInterface $issuedAt, ?string $round = null, string $term = 'YEAR'): array
    {
        $config = (array) $template->config;
        $branch = $student->branch ?? null;
        $branchName = (string) ($branch?->name ?? '');
        $header = (array) ($config['header'] ?? []);
        $year = $enrollment?->academicYear;
        $level = $enrollment?->studyYear ?? $student->currentStudyYear;
        $gender = strtoupper((string) $student->gender) === 'FEMALE' ? 'FEMALE' : 'MALE';
        $yearHijri = $this->yearHijri($year?->label_hijri);
        $yearGregorian = (string) ($year?->label_gregorian ?? '');
        if ($type->code === 'TRANSFER_TRANSCRIPT') {
            $yearGregorian = implode('-', array_reverse(explode('-', $yearGregorian))); // the owner reads it from the right: 2027-2026
        }

        $replace = [
            '{level}' => (string) ($level?->name ?? ''),
            // inside a plain-text title the years are wrapped in LTR isolates (U+2066 .. U+2069) so "2026-2027" is not shown reversed
            '{year_hijri}' => $this->ltr($yearHijri),
            '{year_gregorian}' => $this->ltr($yearGregorian),
            '{branch_name}' => $branchName,
            '{enrollment_type}' => $enrollment?->enrollment_type === 'INTISAB' ? 'انتساب' : 'نظامي',
        ];

        $payload = [
            'header' => [
                'gov' => (string) ($header['gov_line'] ?? ''),
                'ministry' => (string) ($header['ministry_line'] ?? ''),
                'department' => (string) ($header['department_line'] ?? ''),
                'institute' => $this->instituteLine((string) ($header['institute_line_template'] ?? ''), $branchName, $type->scope === DocumentType::SCOPE_CENTRAL),
                'city' => (string) ($branch?->city ?? ''),
                'logos' => ['show' => (bool) ($header['show_logos'] ?? false)],
            ],
            'doc' => [
                'title' => strtr((string) ($config['title'] ?? $type->name_ar), $replace),
                'intro' => (string) ($config['intro_phrase'] ?? ''),
                'serial' => '',
                'qr_svg' => '',
                'issued_hijri' => HijriDate::format($issuedAt),
                'issued_gregorian' => \App\Support\InstituteClock::show($issuedAt, 'Y-m-d'),
                'gender_forms' => $this->genderForms($gender),
            ],
            'student' => [
                'full_name' => (string) $student->full_name,
                'mother_name' => (string) $student->mother_name,
                'gender' => $gender,
                'nationality' => $this->nationality((string) $student->nationality, $gender),
                'birth_date' => $student->birth_date ? $student->birth_date->format('Y-m-d') : '',
                // a passport number stands in when there is no national id, so the field is never printed empty
                'national_or_passport' => (string) ($student->national_id ?: $student->passport_number ?: ''),
                'academic_number' => (string) ($student->academic_number ?? ''),
                'seat_no' => $enrollment?->seat_number,
            ],
            'enrollment' => [
                'type' => (string) ($enrollment?->enrollment_type ?? ''),
                'type_label' => $replace['{enrollment_type}'],
                'level' => (string) ($level?->name ?? ''),
                'section' => (string) ($student->department?->name ?? ''),
                'year_hijri' => $yearHijri,
                'year_gregorian' => $yearGregorian,
                'branch' => $branchName,
            ],
            'rows' => [],
            'totals' => [],
            'signatories' => $this->signatories($type, $template, $student),
            'footer' => ['text' => (string) ($config['footer_text'] ?? '')],
        ];

        if (isset(TermReportCard::TERMS[$type->code])) {
            // the term exams use the branch number; the enrollment keeps the last issued one, the diploma number in year 3
            $payload['student']['seat_no'] = $enrollment ? SeatNumber::numbersOf([$enrollment->id], SeatNumber::SCOPE_BRANCH, true)->first() : null;
            if ($branchName !== '' && ! str_starts_with($branchName, 'فرع')) {
                $payload['header']['institute'] = $this->instituteLine((string) ($header['institute_line_template'] ?? ''), 'فرع ' . $branchName, false);
            }
            $payload = $this->withReportCard($payload, $enrollment, TermReportCard::TERMS[$type->code]);
        } elseif (in_array($type->code, self::RESULT_TYPES, true) && $enrollment !== null) {
            $payload = $this->withPassForm($payload, $enrollment, $round ?: 'FIRST', $config, $type->code !== 'DIPLOMA_PASS_FORM');
        }

        if ($type->code === 'GRADE3_FAIL_FORM' && $payload['totals'] !== []) {
            // the stored outcome may read «إعادة السنة», and a high average has a band: a fail document says «راسب» with no grade
            $payload['totals'] = ['band' => '-', 'result' => ResultLabels::outcome('FAILED')] + $payload['totals'];
        }
        if ($type->code === 'DIPLOMA_PASS_FORM') {
            $payload['student']['photo'] = app(SecureFileVaultService::class)->thumbnail($student->profile_photo_path, 300);
        }

        return $payload;
    }

    /** A central document is issued by the institute as a whole, so the branch part of the line is left out. */
    private function instituteLine(string $template, string $branchName, bool $central): string
    {
        if (! $central) {
            return strtr($template, ['{branch_name}' => $branchName]);
        }

        return trim(rtrim(trim(str_replace('{branch_name}', '', $template)), ' -'));
    }

    /**
     * The report card of a term: grades per subject from the approved sheets, never a pass or a fail. Without an enrollment (the
     * template preview) only the printed words of the term are filled.
     *
     * @param  array<string, mixed>  $payload
     */
    private function withReportCard(array $payload, ?StudentEnrollment $enrollment, string $term): array
    {
        $payload['card'] = TermReportCard::card($term);
        $payload['totals'] = ['mark' => '', 'max' => '', 'percentage' => ''];
        if ($enrollment !== null) {
            $part = app(TermReportCard::class)->compute($enrollment, $term);
            $payload['card'] = $part['card'];
            $payload['rows'] = $part['rows'];
            $payload['totals'] = $part['totals'] ?: $payload['totals'];
        }

        return $payload;
    }

    /** @param  bool  $nameSystem  adds «انتساب» to the title; the diploma form prints the system in a box of its own */
    private function withPassForm(array $payload, StudentEnrollment $enrollment, string $round, array $config, bool $nameSystem): array
    {
        $part = $this->passForms->build((int) $enrollment->id, $round, (string) $enrollment->enrollment_type, $config);
        $payload['rows'] = $part['rows'];
        $payload['totals'] = $part['totals'];
        $payload['columns'] = $part['columns'];
        $payload['unit_word'] = (string) ($config['unit_word'] ?? '');
        $payload['doc']['round'] = $round;
        $payload['doc']['round_label'] = ResultLabels::round($round);
        if ($nameSystem && $enrollment->enrollment_type === 'INTISAB' && ! str_contains($payload['doc']['title'], 'انتساب')) {
            $payload['doc']['title'] .= ' - انتساب';
        }

        return $payload;
    }

    /**
     * The printed signatories in the order of the template slots. Only the server directory is read here.
     *
     * @return array<int, array{slot_key:string,title:string,name:string,show_name:bool,show_title:bool}>
     */
    public function signatories(DocumentType $type, DocumentTemplate $template, Student $student): array
    {
        $directory = AdminSettingsService::getSignatoriesFor($type->signatory_document_code, $student->branch_id ? (int) $student->branch_id : null);
        $out = [];
        foreach ((array) ($template->config['signature_slots'] ?? []) as $slot) {
            $key = (string) $slot['slot_key'];
            $row = $directory[$key] ?? null;
            $out[] = [
                'slot_key' => $key,
                'title' => (string) ($row['title'] ?? $slot['fallback_title'] ?? ''),
                'name' => (string) ($row['name'] ?? ''),
                'show_name' => (bool) ($row['show_name'] ?? true),
                'show_title' => (bool) ($row['show_title'] ?? true),
                // a blank box for the hand stamp next to every signature except the section head on the transfer general sheet
                'stamp' => ! ($type->code === 'TRANSFER_GENERAL_TRANSCRIPT' && $key === 'prepared_by'),
            ];
        }

        return $out;
    }

    /** The nationality list holds masculine adjectives (ليبي); a female student's document prints ليبية. */
    private function nationality(string $value, string $gender): string
    {
        return $gender === 'FEMALE' && str_ends_with($value, 'ي') ? $value . 'ة' : $value;
    }

    /** @return array<string, string> grammar forms of the student's gender (printed, never computed in the template) */
    private function genderForms(string $gender): array
    {
        return $gender === 'FEMALE'
            ? ['student' => 'الطالبة', 'passed' => 'نجحت', 'son_of' => 'ابنة', 'born' => 'المولودة', 'enrolled' => 'مقيدة', 'conduct' => 'كانت حسنة السيرة والسلوك خلال فترة دراستها', 'to' => 'لها', 'request' => 'طلبها', 'mentioned' => 'المذكورة', 'examined' => 'امتحنت', 'obtained' => 'تحصلت']
            : ['student' => 'الطالب', 'passed' => 'نجح', 'son_of' => 'ابن', 'born' => 'المولود', 'enrolled' => 'مقيد', 'conduct' => 'كان حسن السيرة والسلوك خلال فترة دراسته', 'to' => 'له', 'request' => 'طلبه', 'mentioned' => 'المذكور', 'examined' => 'امتحن', 'obtained' => 'تحصل'];
    }

    /** '1448-1449' (the academic year label) to its first Hijri year, in Latin digits. */
    /** Wraps a number in LTR isolates for plain text inside right-to-left lines; empty stays empty. */
    private function ltr(string $value): string
    {
        return $value === '' ? '' : "\u{2066}{$value}\u{2069}";
    }

    private function yearHijri(?string $label): string
    {
        return $label ? (string) strtr(explode('-', $label)[0], ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']) : '';
    }
}
