<?php

namespace App\Http\Controllers;

use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Services\Documents\Payloads\TermReportCard;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Public, read-only lookup of the first-semester (years 1-2) or first-period (year 3) report card: academic number plus national
 * id (or passport). It shows the card only when every subject of the term is approved, exactly as the printed card reads it.
 */
class PublicTermCardLookupController extends Controller
{
    private const NOT_FOUND = 'لا توجد بطاقة لهذه البيانات. تحقق من رقم القيد والرقم الوطني.';

    public function form(): Response
    {
        $this->ensureOpen();

        return $this->page(['card' => null, 'message' => null, 'number' => '']);
    }

    public function search(Request $request, TermReportCard $cards): Response
    {
        $this->ensureOpen();
        $number = $this->clean($request->input('academic_number'));
        $id = $this->clean($request->input('identity'));

        [$card, $message] = $this->find($number, $id, $cards);

        return $this->page(['card' => $card, 'message' => $message, 'number' => $number]);
    }

    private function ensureOpen(): void
    {
        abort_unless(FeatureSwitch::isOpen('term_cards_lookup'), 404);
    }

    private function clean(mixed $value): string
    {
        $value = is_string($value) ? trim($value) : '';

        return mb_substr(strtr($value, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']), 0, 40);
    }

    /** @return array{0: ?array<string, mixed>, 1: ?string} the card, or the message to show */
    private function find(string $number, string $id, TermReportCard $cards): array
    {
        // the query always runs, even for empty input, so every miss takes the same path
        $student = Student::withoutGlobalScopes()->where('academic_number', $number)
            ->where(fn ($q) => $q->where('national_id', $id)->orWhere('passport_number', $id))->first();
        $enrollment = $student === null ? null : StudentEnrollment::withoutGlobalScopes()->where('student_id', $student->id)
            ->whereNull('voided_at')->whereNull('import_voided_at')->orderByDesc('academic_year_id')->orderByDesc('id')->first();
        if ($number === '' || $id === '' || $enrollment === null) {
            return [null, self::NOT_FOUND];
        }

        $level = StudyYear::withoutGlobalScopes()->find($enrollment->study_year_id);
        $term = (int) $level?->level_order === 3 ? 'P1' : 'S1';
        $part = $cards->compute($enrollment, $term);
        if (! $part['applicable']) { // an Intisab student has no term card
            return [null, 'لا توجد بطاقة ' . $part['card']['term_name'] . ' لهذا الطالب.'];
        }
        if ($part['missing'] !== []) {
            return [null, 'بطاقة ' . $part['card']['term_name'] . ' لم تكتمل بعد؛ تظهر بعد اعتماد درجات كل المقررات.'];
        }

        return [[
            'name' => (string) $student->full_name,
            'academic_number' => (string) $student->academic_number,
            'level' => (string) $level?->name,
            'year' => (string) $enrollment->academicYear()->withoutGlobalScopes()->value('name'),
            'term_name' => $part['card']['term_name'],
            'labels' => $part['card'],
            'rows' => $part['rows'],
            'totals' => $part['totals'],
        ], null];
    }

    /** @param  array<string, mixed>  $data */
    private function page(array $data): Response
    {
        return response()->view('term_card_lookup', $data)->withHeaders([
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
