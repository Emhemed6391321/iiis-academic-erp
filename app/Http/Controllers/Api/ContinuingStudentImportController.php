<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SystemAuditTrail;
use App\Services\Registration\ContinuingImportException;
use App\Services\Registration\ContinuingStudentImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * «استيراد طلاب السنتين الثانية والثالثة»: temporary screen, general manager (super_admin) only.
 * Stateless: «فحص» checks the file and writes nothing; «استيراد» receives the same file, checks it again and enrolls the valid rows.
 */
class ContinuingStudentImportController extends Controller
{
    public function __construct(private readonly ContinuingStudentImportService $service) {}

    /** GET ?format=xlsx|csv&examples=1 */
    public function template(Request $request): Response|JsonResponse
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $examples = $request->boolean('examples');
        $name = $examples ? 'مثال_استيراد_طلاب_السنتين_الثانية_والثالثة' : 'قالب_استيراد_طلاب_السنتين_الثانية_والثالثة';

        if (strtolower((string) $request->query('format', 'xlsx')) === 'csv') {
            return response($this->service->templateCsv($examples), 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => $this->disposition($name . '.csv'),
            ]);
        }

        return response($this->service->templateXlsx($examples), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => $this->disposition($name . '.xlsx'),
        ]);
    }

    /** POST file: checks every row, writes nothing. */
    public function check(Request $request): JsonResponse
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        try {
            $rows = $this->service->readFile($this->file($request));
        } catch (ContinuingImportException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $this->allowLongRun(); // a 2,000-row file takes several seconds; the default 30 s could cut it
        $result = $this->service->check($rows);

        return response()->json([
            'success' => true,
            'total' => $result['total'],
            'valid' => $result['valid'],
            'invalid' => $result['invalid'],
            'rows' => array_map(fn ($r) => $this->service->publicRow($r), $result['rows']),
        ]);
    }

    /** POST file: checks again and enrolls every valid row; the others are returned with their errors. */
    public function import(Request $request): JsonResponse
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        try {
            $file = $this->file($request);
            $rows = $this->service->readFile($file);
        } catch (ContinuingImportException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $user = Auth::user();
        $this->allowLongRun(); // 1,837 rows took 18 s locally; each row is its own transaction, so a cut-off loses no row
        $result = $this->service->import($rows, $user);
        $count = count($result['imported']);

        SystemAuditTrail::log(
            eventType: 'CONTINUING_STUDENTS_IMPORTED',
            description: "استيراد طلاب السنتين الثانية والثالثة: أُضيف {$count} من {$result['total']} من الملف " . $file->getClientOriginalName(),
            payload: [
                'file' => $file->getClientOriginalName(),
                'total' => $result['total'],
                'imported' => $count,
                'rejected' => count($result['rejected']),
                'student_ids' => array_column($result['imported'], 'student_id'),
            ],
            userId: $user->id,
        );

        return response()->json([
            'success' => $count > 0,
            'message' => $count > 0
                ? "أُضيف {$count} طالباً من {$result['total']}." . ($result['rejected'] ? ' لم يُضف ' . count($result['rejected']) . ' بسبب أخطاء في بياناتهم.' : '')
                : 'لم يُضف أي طالب. صحّح الأخطاء في الملف ثم أعد المحاولة.',
            'total' => $result['total'],
            'imported' => $result['imported'],
            'rejected' => $result['rejected'],
        ], $count > 0 ? 200 : 422);
    }

    /** Only raises a finite limit: on an unlimited one (CLI, tests) set_time_limit() would start a clock for the whole process. */
    private function allowLongRun(): void
    {
        $limit = (int) ini_get('max_execution_time');
        if ($limit !== 0 && $limit < 300) {
            set_time_limit(300);
        }
    }

    private function file(Request $request): \Illuminate\Http\UploadedFile
    {
        $request->validate(
            ['file' => 'required|file|max:10240|mimes:xlsx,xls,csv,txt'],
            [
                'file.required' => 'اختر ملف Excel أو CSV.',
                'file.mimes' => 'الملف يجب أن يكون بصيغة xlsx أو csv.',
                'file.max' => 'حجم الملف أكبر من 10 ميغابايت.',
            ]
        );

        return $request->file('file');
    }

    /** Temporary: the general manager only. */
    private function denied(): ?JsonResponse
    {
        $user = Auth::user();
        if ($user && $user->isSuperAdmin()) {
            return null;
        }

        return response()->json(['success' => false, 'message' => 'هذه الشاشة للمدير العام فقط.'], 403);
    }

    private function disposition(string $name): string
    {
        return "attachment; filename=\"continuing-students.{$this->extension($name)}\"; filename*=UTF-8''" . rawurlencode($name);
    }

    private function extension(string $name): string
    {
        return pathinfo($name, PATHINFO_EXTENSION);
    }
}
