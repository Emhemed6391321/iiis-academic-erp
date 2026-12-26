<?php

namespace App\Http\Controllers\Api\Marks;

use App\Contracts\Marks\MarksAuditor;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Marks\ConfidentialNumber;
use App\Models\StudentEnrollment;
use App\Services\Audit\AuditRecord;
use App\Support\Database\BusyRetry;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * contracts/marks-api.md "confidential": the central diploma committee ENTERS the confidential (blind marking) number
 * of an enrollment (Q-004a: no auto-generation). Everything here needs marks.confidential_manage and HQ scope; the number
 * is never selected by any branch endpoint. The audit entry records THAT it was set, never the value itself.
 */
class ConfidentialNumberController extends Controller
{
    public function __construct(private readonly MarksAuditor $auditor) {}

    public function index(Request $request): JsonResponse
    {
        $this->assertCommittee($request);
        $data = $request->validate([
            'year' => ['required', 'integer', 'exists:academic_years,id'],
            'level' => ['nullable', 'integer'],
            'branch_id' => ['nullable', 'integer'],
        ], ['year.required' => 'حدّد العام الدراسي.', 'year.exists' => 'العام الدراسي غير موجود.']);

        $query = DB::table('student_enrollments as e')
            ->join('students as s', 's.id', '=', 'e.student_id')
            ->join('branches as b', 'b.id', '=', 'e.branch_id')
            ->join('study_years as l', 'l.id', '=', 'e.study_year_id')
            ->leftJoin('confidential_numbers as c', function ($j) use ($data) {
                $j->on('c.enrollment_id', '=', 'e.id')->where('c.academic_year_id', '=', $data['year']);
            })
            ->where('e.academic_year_id', $data['year'])->where('e.annual_status', 'ENROLLED')->whereNull('e.voided_at')->whereNull('e.import_voided_at')->whereNull('s.import_voided_at')
            ->where('l.level_order', \App\Services\Marks\SeatNumberGenerator::DIPLOMA_LEVEL_ORDER) // confidential numbers are for the diploma exam only
            ->orderBy('b.name')->orderBy('l.level_order')->orderBy('e.id');
        if (! empty($data['level'])) {
            $query->where('e.study_year_id', $data['level']);
        }
        if (! empty($data['branch_id'])) {
            $query->where('e.branch_id', $data['branch_id']);
        } else {
            $query->whereNotIn('e.branch_id', Branch::trialIds());
        }

        $total = (clone $query)->count('e.id');
        $rows = $query->limit(1000)->get(['e.id as enrollment_id', 'e.branch_id', 'b.name as branch_name', 'l.name as level_name',
            's.first_name', 's.father_name', 's.grandfather_name', 's.family_name', 's.academic_number', 'c.code']);

        return response()->json(['success' => true, 'status' => 'success', 'message' => '', 'total' => $total, 'data' => $rows->map(fn ($r) => [
            'enrollment_id' => $r->enrollment_id,
            'student_name' => trim(implode(' ', array_filter([$r->first_name, $r->father_name, $r->grandfather_name, $r->family_name]))),
            'academic_number' => $r->academic_number,
            'branch_name' => $r->branch_name,
            'level_name' => $r->level_name,
            'code' => $r->code,
        ])->values()->all()]);
    }

    /** Printable list: seat number against secret number (committee only; the print is audited without the values). */
    public function sheet(Request $request): \Illuminate\Http\Response|JsonResponse
    {
        $this->assertCommittee($request);
        $data = $request->validate([
            'year' => ['required', 'integer', 'exists:academic_years,id'],
            'branch_id' => ['nullable', 'integer'],
        ], ['year.required' => 'حدّد العام الدراسي.', 'year.exists' => 'العام الدراسي غير موجود.']);

        try {
            $payload = app(\App\Services\Documents\OperationalSheetService::class)->secretNumbers($request->user(), (int) $data['year'], isset($data['branch_id']) ? (int) $data['branch_id'] : null);
        } catch (\App\Services\Documents\Exceptions\DocumentActionRefused $e) {
            return response()->json(['success' => false, 'code' => $e->errorCode, 'message' => $e->getMessage()], $e->status);
        }

        return response(view('documents.secret_numbers_list', ['p' => $payload])->render(), 200, [
            'Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function set(Request $request, int $enrollment): JsonResponse
    {
        $this->assertCommittee($request);
        $data = $request->validate(
            ['code' => ['required', 'string', 'max:20', 'regex:/^[0-9A-Za-z]+$/']],
            ['code.required' => 'اكتب الرقم السري.', 'code.max' => 'الرقم السري أطول من 20 خانة.', 'code.regex' => 'الرقم السري يقبل الأرقام والحروف اللاتينية فقط.'],
        );
        $code = strtoupper($data['code']);
        $row = StudentEnrollment::withoutGlobalScopes()->importVisible()->active()->findOrFail($enrollment); // HQ only (assertCommittee)
        $actor = $request->user();

        try {
            BusyRetry::run(fn () => DB::transaction(function () use ($row, $code, $actor): void {
                $taken = ConfidentialNumber::where('academic_year_id', $row->academic_year_id)->where('code', $code)
                    ->where('enrollment_id', '!=', $row->id)->exists();
                if ($taken) {
                    throw ValidationException::withMessages(['code' => 'هذا الرقم السري مستعمل لطالب آخر في العام نفسه.']);
                }
                $existing = ConfidentialNumber::where('academic_year_id', $row->academic_year_id)->where('enrollment_id', $row->id)->first();
                if ($existing !== null && $existing->code === $code) {
                    return;
                }
                if ($existing !== null) {
                    $existing->update(['code' => $code, 'entered_by' => $actor->id, 'entered_at' => now()]);
                } else {
                    ConfidentialNumber::create(['academic_year_id' => $row->academic_year_id, 'enrollment_id' => $row->id, 'code' => $code, 'entered_by' => $actor->id, 'entered_at' => now()]);
                }
                $this->auditor->record(new AuditRecord(
                    eventType: 'CONFIDENTIAL_SET',
                    entityType: 'confidential_number',
                    entityId: "enrollment:{$row->id}",
                    old: ['set' => $existing !== null],
                    new: ['set' => true],
                    actorId: $actor->id,
                    branchId: (int) $row->branch_id,
                    description: $existing !== null ? 'تعديل الرقم السري لطالب' : 'إدخال الرقم السري لطالب',
                ));
            }));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => 'هذا الرقم السري مستعمل لطالب آخر في العام نفسه.']);
        }

        return $this->ok('حُفظ الرقم السري.', ['enrollment_id' => $row->id, 'code' => $code]);
    }

    private function assertCommittee(Request $request): void
    {
        abort_unless($request->user()->hasGlobalAccessScope() && $request->user()->hasPermission('marks.confidential_manage'), 403, 'الأرقام السرية للجنة المركزية فقط.');
    }

    private function ok(string $message, mixed $data = null): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data]);
    }
}
