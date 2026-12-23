<?php

namespace App\Http\Controllers\Teachers;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Teachers\TeacherMovement;
use App\Services\Teachers\TeacherMovementService;
use App\Services\Teachers\TeacherSheet;
use App\Services\Teachers\TeachersSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MovementPagesController extends Controller
{
    public function __construct(private readonly TeacherMovementService $movements) {}

    /** ?teacher_id=&type= opens the request dialog filled (the link of the teacher's file). */
    public function index(Request $request): View
    {
        $open = $request->validate(
            ['teacher_id' => ['nullable', 'integer'], 'type' => ['nullable', Rule::in(array_keys(config('teachers.movement_types')))], 'box' => ['nullable', 'in:todo,open,all']],
            [],
            ['teacher_id' => 'المعلم', 'type' => 'نوع الطلب', 'box' => 'القائمة'],
        );
        $user = $request->user();

        return view('teachers.movements', ['active' => 'movements', 'boot' => [
            'box' => $open['box'] ?? 'todo',
            'central' => TeacherMovementService::isCentral($user),
            'canRequest' => TeacherMovementService::canRequest($user),
            'branchId' => $user->hasGlobalAccessScope() ? null : (int) $user->branch_id,
            'windowOpen' => TeachersSettings::transferWindowOpen(),
            'branches' => Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'postings' => $this->movements->postingOptions($user),
            'open' => ['teacher_id' => isset($open['teacher_id']) ? (int) $open['teacher_id'] : null, 'type' => $open['type'] ?? null],
        ]]);
    }

    public function print(Request $request, int $id): View
    {
        $movement = TeacherMovement::query()->with(['teacher', 'fromBranch', 'toBranch'])->findOrFail($id);
        $row = $this->movements->present($request->user(), collect([$movement]))[0];
        $specialization = $movement->hidesTeacherFrom($request->user()) ? null : $movement->teacher->specialization;

        return view('teachers.print.movement', ['p' => TeacherSheet::payload($request->user(), 'نموذج ' . $row['type_label'], null, [
            'row' => $row, 'specialization' => $specialization,
        ])]);
    }
}
