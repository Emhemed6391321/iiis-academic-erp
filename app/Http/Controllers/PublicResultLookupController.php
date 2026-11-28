<?php

namespace App\Http\Controllers;

use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Services\Documents\Payloads\PassFormPayload;
use App\Services\Results\ResultGate;
use App\Services\Results\ResultLabels;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Public, read-only «الاستعلام عن النتيجة»: seat number plus national id (or passport) shows an ANNOUNCED result only. */
class PublicResultLookupController extends Controller
{
    private const NOT_FOUND = 'لا توجد نتيجة معلنة لهذه البيانات. تحقق من رقم الجلوس والرقم الوطني.';

    public function form(): Response
    {
        $this->ensureOpen();

        return $this->page(['result' => null, 'message' => null, 'seat' => '']);
    }

    public function search(Request $request, ResultGate $gate, PassFormPayload $forms): Response
    {
        $this->ensureOpen();
        $seat = $this->clean($request->input('seat_number'));
        $id = $this->clean($request->input('identity'));

        $result = $this->find($seat, $id, $gate, $forms);

        return $this->page(['result' => $result, 'message' => $result === null ? self::NOT_FOUND : null, 'seat' => $seat]);
    }

    private function ensureOpen(): void
    {
        abort_unless(FeatureSwitch::isOpen('results_lookup'), 404);
    }

    private function clean(mixed $value): string
    {
        $value = is_string($value) ? trim($value) : '';

        return mb_substr(strtr($value, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']), 0, 40);
    }

    /** @return array<string, mixed>|null */
    private function find(string $seat, string $id, ResultGate $gate, PassFormPayload $forms): ?array
    {
        // the query always runs, even for empty input, so every miss takes the same path
        $studentIds = Student::withoutGlobalScopes()
            ->where(fn ($q) => $q->where('national_id', $id)->orWhere('passport_number', $id))
            ->pluck('id');
        $enrollment = StudentEnrollment::withoutGlobalScopes()
            ->where('seat_number', $seat)->whereIn('student_id', $studentIds)
            ->whereNull('voided_at')->whereNull('import_voided_at')
            ->orderByDesc('academic_year_id')->orderByDesc('id')->first();

        if ($seat === '' || $id === '' || $enrollment === null) {
            return null;
        }

        $round = null;
        foreach ([EnrollmentResult::ROUND_SECOND, EnrollmentResult::ROUND_FIRST] as $candidate) {
            if ($gate->stateOf((int) $enrollment->branch_id, (int) $enrollment->academic_year_id, $candidate) === ResultRelease::STATE_ANNOUNCED
                && EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $enrollment->id)->where('round', $candidate)->whereNull('import_voided_at')->exists()) {
                $round = $candidate;
                break;
            }
        }
        if ($round === null) {
            return null;
        }

        $part = $forms->build((int) $enrollment->id, $round, (string) $enrollment->enrollment_type, []);
        $student = Student::withoutGlobalScopes()->find($enrollment->student_id);
        $totals = $part['totals'];

        return [
            'name' => (string) $student?->full_name,
            'level' => (string) $enrollment->studyYear()->withoutGlobalScopes()->value('name'),
            'year' => (string) $enrollment->academicYear()->withoutGlobalScopes()->value('name'),
            'round' => ResultLabels::round($round),
            'outcome' => $totals['result'],
            'percentage' => $totals['percentage'],
            'band' => $totals['band'],
            'rows' => array_map(fn ($r) => ['subject' => $r['subject'], 'total' => $r['total'], 'max' => $r['max'], 'status' => $r['status']], $part['rows']),
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function page(array $data): Response
    {
        return response()->view('results_lookup', $data)->withHeaders([
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
