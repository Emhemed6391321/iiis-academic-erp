<?php

namespace App\Http\Controllers\Teachers;

use App\Http\Controllers\Controller;
use App\Models\Teachers\Teacher;
use App\Services\Teachers\TeacherAccess;
use App\Services\Teachers\TeacherFileService;
use App\Services\Teachers\TeacherSheet;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** The pages of the teacher files; data and actions go through /api/v1/teachers. */
class TeacherPagesController extends Controller
{
    public function __construct(private readonly TeacherFileService $files) {}

    public function index(Request $request): View
    {
        return view('teachers.index', $this->branches($request));
    }

    public function create(Request $request): View
    {
        return view('teachers.form', $this->branches($request) + ['teacher' => null]);
    }

    public function edit(Request $request, int $id): View
    {
        $teacher = Teacher::query()->findOrFail($id);
        abort_unless(TeacherAccess::canEdit($request->user(), $teacher), 403, 'ملف المعلم يعدّله فرعه الأساسي أو الإدارة العامة وهو على رأس العمل.');

        return view('teachers.form', $this->branches($request) + ['teacher' => $this->files->file($request->user(), $teacher)['teacher']]);
    }

    public function show(Request $request, int $id): View
    {
        $teacher = Teacher::query()->findOrFail($id);

        return view('teachers.show', $this->branches($request) + ['teacherId' => $teacher->id]);
    }

    public function import(Request $request): View
    {
        return view('teachers.import', ['central' => $request->user()->hasGlobalAccessScope()]);
    }

    public function print(Request $request, int $id): View
    {
        $teacher = Teacher::query()->findOrFail($id);
        $user = $request->user();

        return view('teachers.print.file', [
            'p' => TeacherSheet::payload($user, 'ملف معلم', (int) $teacher->branch_id, ['file' => $this->files->file($user, $teacher)]),
        ]);
    }

    private function branches(Request $request): array
    {
        return ['branches' => TeacherAccess::branches($request->user()), 'central' => $request->user()->hasGlobalAccessScope()];
    }
}
