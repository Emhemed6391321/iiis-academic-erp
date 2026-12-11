<?php

namespace App\Http\Controllers\Api\Marks;

use App\Exceptions\Marks\InvalidMarkInput;
use App\Http\Controllers\Controller;
use App\Http\Requests\Marks\SaveByStudentRequest;
use App\Http\Requests\Marks\SaveMarksRequest;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\StudentEnrollment;
use App\Services\Marks\MarkWriter;
use App\Services\Marks\SheetFactory;
use App\Services\Marks\SheetViewBuilder;
use App\Services\Marks\StudentMarksViewBuilder;
use App\Services\Marks\StudentSheetsPreparer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /sheets/{id}/marks: save a batch of cells (by-subject and group modes share this one writer).
 * POST /marks/by-student, GET /marks/by-student/{enrollment}: the by-student mode, same writer, several sheets in one transaction.
 * POST /sheets/{id}/sync-roster: late enrollments join, exits become EXCLUDED.
 */
class MarkEntryController extends Controller
{
    public function __construct(
        private readonly MarkWriter $writer,
        private readonly SheetFactory $factory,
        private readonly StudentMarksViewBuilder $studentViews,
    ) {}

    public function save(SaveMarksRequest $request, int $id): JsonResponse
    {
        $user = $request->user();
        $sheet = MarkSheet::findOrFail($id); // BranchScope: a foreign branch id is a 404
        if ($sheet->component === MarkSheet::COMPONENT_DIPLOMA_EXAM && ! $user->hasPermission('marks.enter_diploma')) {
            abort(404); // the branch never sees the diploma exam
        }
        if (! SheetViewBuilder::canEnter($user, $sheet)) {
            return response()->json(['success' => false, 'status' => 'error', 'code' => 'forbidden', 'message' => 'ليست لديك صلاحية رصد الدرجات في هذا الكشف.'], 403);
        }

        if ($user->isSectionRestricted()) {
            // a cell of a student outside the user's sections is refused the way a student outside the roster is: the request fails as a whole
            $foreign = \App\Services\Marks\SectionScope::foreignEnrollmentIds($sheet, $user);
            $ids = array_filter(array_map(fn ($c) => is_array($c) && isset($c['mark_id']) && is_numeric($c['mark_id']) ? (int) $c['mark_id'] : 0, (array) $request->input('cells', [])));
            $bad = $foreign === [] || $ids === [] ? [] : Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->whereIn('id', $ids)->whereIn('enrollment_id', $foreign)->pluck('id')->all();
            if ($bad !== []) {
                $msg = 'هذا الطالب ليس من شعبك.';
                throw new InvalidMarkInput($msg, InvalidMarkInput::VALIDATION, ['cells' => array_map(fn ($id) => ['mark_id' => (int) $id, 'code' => 'validation', 'message' => $msg], $bad)]);
            }
        }

        $result = $this->writer->save($sheet, $user, $request->input('cells', []), $request->input('batch_uuid'), $request->input('reason'));

        return response()->json(['success' => true, 'status' => 'success', 'message' => 'تم حفظ الدرجات.', 'data' => $result]);
    }

    /** The cells of one student across their sheets, with the absence counter (GET, marks.view). */
    public function showByStudent(Request $request, int $enrollment): JsonResponse
    {
        $row = StudentEnrollment::findOrFail($enrollment); // BranchScope: a foreign branch's student is a 404
        if (! $request->user()->canSeeEnrollmentSection($row->department_id !== null ? (int) $row->department_id : null)) {
            abort(404); // outside the user's sections: same as a foreign branch
        }
        $data = $this->studentViews->build(
            $row,
            $request->user(),
            $request->filled('period') ? (string) $request->input('period') : null,
            $request->filled('round') ? (string) $request->input('round') : null,
        );

        return response()->json(['success' => true, 'status' => 'success', 'message' => '', 'data' => $data]);
    }

    /** By-student entry: opens the student's missing first-round sheets of open periods and adds the student to older open ones. */
    public function prepareByStudent(Request $request, int $enrollment, StudentSheetsPreparer $preparer): JsonResponse
    {
        $row = StudentEnrollment::findOrFail($enrollment); // BranchScope: a foreign branch's student is a 404
        if (! $request->user()->canSeeEnrollmentSection($row->department_id !== null ? (int) $row->department_id : null)) {
            abort(404);
        }

        return response()->json(['success' => true, 'status' => 'success', 'message' => '', 'data' => $preparer->prepare($row, $request->user())]);
    }

    /** By-student entry: cells of ONE student over several sheets; a refused cell is listed in data.refused and the rest save. */
    public function saveByStudent(SaveByStudentRequest $request): JsonResponse
    {
        $user = $request->user();
        $enrollment = StudentEnrollment::findOrFail((int) $request->input('enrollment_id')); // BranchScope: 404 for a foreign branch
        if (! $user->canSeeEnrollmentSection($enrollment->department_id !== null ? (int) $enrollment->department_id : null)) {
            return response()->json(['success' => false, 'status' => 'error', 'code' => 'forbidden', 'message' => 'هذا الطالب ليس من شعبك.'], 403);
        }
        $cells = array_values($request->input('cells', []));

        $ids = [];
        foreach ($cells as $cell) {
            $id = is_array($cell) ? ($cell['mark_id'] ?? null) : null;
            if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
                throw new InvalidMarkInput('رقم الخانة مطلوب لكل خانة.');
            }
            $ids[] = (int) $id;
        }
        $marks = Mark::whereIn('id', array_unique($ids))->get()->keyBy('id'); // BranchScope hides foreign cells
        if ($marks->count() !== count(array_unique($ids))) {
            abort(404);
        }
        foreach ($marks as $mark) {
            if ((int) $mark->enrollment_id !== (int) $enrollment->id) {
                throw new InvalidMarkInput('إحدى الخانات لا تخص هذا الطالب.');
            }
        }

        $sheets = MarkSheet::whereIn('id', $marks->pluck('mark_sheet_id')->unique()->all())->get()->keyBy('id');
        $groups = [];
        foreach ($sheets as $sheet) {
            if ($sheet->component === MarkSheet::COMPONENT_DIPLOMA_EXAM && ! $user->hasPermission('marks.enter_diploma')) {
                abort(404);
            }
            if (! SheetViewBuilder::canEnter($user, $sheet)) {
                return response()->json(['success' => false, 'status' => 'error', 'code' => 'forbidden', 'message' => 'ليست لديك صلاحية رصد الدرجات في أحد الكشوف المطلوبة.'], 403);
            }
            $groups[$sheet->id] = ['sheet' => $sheet, 'cells' => []];
        }
        foreach ($cells as $i => $cell) {
            $groups[$marks[$ids[$i]]->mark_sheet_id]['cells'][] = $cell;
        }

        $result = $this->writer->saveAcrossSheets(array_values($groups), $user, $request->input('batch_uuid'), $request->input('reason'));
        $refused = count($result['refused']);
        $message = $refused === 0 ? 'تم حفظ الدرجات.' : 'خانات حُفظت: ' . $result['saved'] . '، وخانات رُفضت: ' . $refused . '.';

        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $result]);
    }

    /** Add late enrollments, exclude exits; idempotent. */
    public function syncRoster(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $sheet = MarkSheet::findOrFail($id);
        if ($sheet->component === MarkSheet::COMPONENT_DIPLOMA_EXAM && ! $user->hasPermission('marks.enter_diploma')) {
            abort(404);
        }
        if (! SheetViewBuilder::canEnter($user, $sheet)) {
            return response()->json(['success' => false, 'status' => 'error', 'code' => 'forbidden', 'message' => 'ليست لديك صلاحية تعديل قائمة طلبة هذا الكشف.'], 403);
        }

        $counts = $this->factory->syncRoster($sheet, $user);

        return response()->json([
            'success' => true, 'status' => 'success',
            'message' => array_sum($counts) === 0 ? 'قائمة الكشف مطابقة لقائمة الطلبة الحالية.' : 'حُدّثت قائمة الطلبة.',
            'data' => $counts,
        ]);
    }
}
