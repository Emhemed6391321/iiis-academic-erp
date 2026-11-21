<?php

namespace App\Http\Controllers\Api\Academic;

use App\Exceptions\AuditWriteFailedException;
use App\Exceptions\Academic\AcademicYearException;
use App\Http\Controllers\Controller;
use App\Models\Subject;
use App\Models\SubjectYearName;
use App\Services\Academic\AcademicAudit;
use App\Services\Academic\AcademicAuditEvent;
use App\Services\Academic\SubjectCatalogService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** contracts/api.md "الكتالوج والشُّعب": catalog.manage writes; reads need rules.view|catalog.manage. */
class SubjectCatalogController extends Controller
{
    public function __construct(
        private readonly SubjectCatalogService $catalog,
        private readonly AcademicAudit $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Subject::query()->with('studyYear:id,name,level_order')->orderBy('study_year_id')->orderBy('id');
        if ($request->filled('level')) {
            $query->whereHas('studyYear', fn ($q) => $q->where('level_order', (int) $request->input('level')));
        }
        if ($request->filled('kind')) {
            $query->where('kind', (string) $request->input('kind'));
        }
        $yearId = $request->filled('year_id') ? (int) $request->input('year_id') : null;

        $data = $query->get()->map(fn (Subject $s) => [
            'id' => $s->id,
            'official_code' => $s->official_code,
            'internal_code' => $s->internal_code,
            'kind' => $s->kind,
            'level' => optional($s->studyYear)->level_order,
            'default_name' => $s->default_name,
            'name' => $yearId ? $s->nameIn($yearId) : $s->default_name,
            'is_active' => (bool) $s->is_active,
            'equivalent_subject_id' => $s->equivalent_subject_id,
        ])->values();

        return response()->json(['status' => 'success', 'data' => $data]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $request->user()?->hasGlobalAccessScope()) {
            return $this->error('هذا الإجراء للإدارة المركزية فقط.', 403);
        }
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:150',
            'study_year_id' => 'required|integer|exists:study_years,id',
            'kind' => 'required|in:CURRENT,LEGACY',
            'official_code' => 'nullable|integer|between:1101,3112',
        ]);
        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request): JsonResponse {
            $subject = $this->catalog->create($request->only(['name', 'study_year_id', 'kind', 'official_code']));

            return response()->json(['status' => 'success', 'message' => 'تمت إضافة المقرر.', 'data' => ['id' => $subject->id]], 201);
        });
    }

    public function update(Request $request, int $id): JsonResponse
    {
        if (! $request->user()?->hasGlobalAccessScope()) {
            return $this->error('هذا الإجراء للإدارة المركزية فقط.', 403);
        }
        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|string|max:150',
            'is_active' => 'sometimes|boolean',
            'reason' => 'nullable|string|max:500',
        ]);
        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request, $id): JsonResponse {
            $subject = $this->catalog->update(Subject::findOrFail($id), $request->only(['name', 'is_active', 'reason']));

            return response()->json(['status' => 'success', 'message' => 'تم تحديث المقرر.', 'data' => ['id' => $subject->id, 'is_active' => (bool) $subject->is_active]]);
        });
    }

    public function setName(Request $request, int $id, int $yearId): JsonResponse
    {
        if (! $request->user()?->hasGlobalAccessScope()) {
            return $this->error('هذا الإجراء للإدارة المركزية فقط.', 403);
        }
        $validator = Validator::make($request->all(), ['name' => 'required|string|max:150']);
        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request, $id, $yearId): JsonResponse {
            if (\App\Services\Academic\ClosedYearGuard::isClosed($yearId)) {
                throw new AcademicYearException(\App\Services\Academic\ClosedYearGuard::CODE, \App\Services\Academic\ClosedYearGuard::MESSAGE);
            }
            $subject = Subject::findOrFail($id);
            // One transaction: when the audit write fails the name change must not survive (FR-070).
            DB::transaction(function () use ($request, $subject, $yearId): void {
                $old = SubjectYearName::where('subject_id', $subject->id)->where('academic_year_id', $yearId)->value('name');
                SubjectYearName::updateOrCreate(['subject_id' => $subject->id, 'academic_year_id' => $yearId], ['name' => (string) $request->input('name')]);
                $this->audit->record(new AcademicAuditEvent(eventType: 'SUBJECT_NAME_SET', entityType: 'subject', entityId: $subject->id,
                    old: ['name' => $old], new: ['name' => (string) $request->input('name'), 'academic_year_id' => $yearId]));
            });

            return response()->json(['status' => 'success', 'message' => 'تم حفظ اسم المقرر لهذا العام.']);
        });
    }

    public function equivalent(Request $request, int $id): JsonResponse
    {
        if (! $request->user()?->hasGlobalAccessScope()) {
            return $this->error('هذا الإجراء للإدارة المركزية فقط.', 403);
        }
        $validator = Validator::make($request->all(), ['equivalent_subject_id' => 'nullable|integer|exists:subjects,id']);
        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request, $id): JsonResponse {
            $subject = $this->catalog->linkEquivalent(Subject::findOrFail($id), $request->input('equivalent_subject_id'));

            return response()->json(['status' => 'success', 'message' => 'تم حفظ ربط التكافؤ (للإحصاء فقط).', 'data' => ['equivalent_subject_id' => $subject->equivalent_subject_id]]);
        });
    }

    public function sections(): JsonResponse
    {
        $rows = DB::table('departments')->orderBy('id')->get(['id', 'name', 'code', 'section_code', 'is_active']);

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function storeSection(Request $request): JsonResponse
    {
        if (! $request->user()?->hasGlobalAccessScope()) {
            return $this->error('هذا الإجراء للإدارة المركزية فقط.', 403);
        }
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:150',
            'section_code' => 'required|integer|min:1|max:255|unique:departments,section_code',
        ]);
        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request): JsonResponse {
            $id = $this->catalog->createSection((string) $request->input('name'), (int) $request->input('section_code'));

            return response()->json(['status' => 'success', 'message' => 'تمت إضافة الشعبة.', 'data' => ['id' => $id]], 201);
        });
    }

    public function updateSection(Request $request, int $id): JsonResponse
    {
        if (! $request->user()?->hasGlobalAccessScope()) {
            return $this->error('هذا الإجراء للإدارة المركزية فقط.', 403);
        }
        $validator = Validator::make($request->all(), ['is_active' => 'sometimes|boolean', 'name' => 'sometimes|string|max:150']);
        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request, $id): JsonResponse {
            $this->catalog->updateSection($id, $request->only(['is_active', 'name']));

            return response()->json(['status' => 'success', 'message' => 'تم تحديث الشعبة.']);
        });
    }

    public function reviewItems(Request $request): JsonResponse
    {
        $items = $this->catalog->reviewItemsFor($request->user(), $request->input('kind'), $request->input('resolved'));

        return response()->json(['status' => 'success', 'data' => $items]);
    }

    public function resolveReviewItem(Request $request, int $id): JsonResponse
    {
        if (! $request->user()?->hasGlobalAccessScope()) {
            return $this->error('هذا الإجراء للإدارة المركزية فقط.', 403);
        }
        $validator = Validator::make($request->all(), ['note' => 'required|string|min:3|max:500']);
        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request, $id): JsonResponse {
            $this->catalog->resolveReviewItem($request->user(), $id, (string) $request->input('note'));

            return response()->json(['status' => 'success', 'message' => 'أُغلق عنصر المراجعة بالملاحظة.']);
        });
    }

    public function linkCourse(Request $request, int $id): JsonResponse
    {
        if (! $request->user()?->hasGlobalAccessScope()) {
            return $this->error('هذا الإجراء للإدارة المركزية فقط.', 403);
        }
        $validator = Validator::make($request->all(), [
            'subject_id' => 'required|integer|exists:subjects,id',
            'reason' => 'required|string|min:5|max:500',
        ], ['reason.required' => 'يجب إدخال سبب الربط اليدوي لتوثيقه.']);
        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request, $id): JsonResponse {
            $subjectId = $this->catalog->linkCourseManually($id, (int) $request->input('subject_id'), (string) $request->input('reason'));

            return response()->json(['status' => 'success', 'message' => 'تم ربط المقرر القديم بالكتالوج.', 'data' => ['subject_id' => $subjectId]]);
        });
    }

    private function guarded(Closure $action): JsonResponse
    {
        try {
            return $action();
        } catch (AcademicYearException $e) {
            return $this->error($e->getMessage(), 422, $e->codeName);
        } catch (AuditWriteFailedException) {
            return response()->json(['status' => 'error', 'code' => 'AUDIT_FAILED', 'message' => 'تعذّر توثيق العملية في سجل التدقيق؛ لم يُحفظ أي تغيير.'], 500);
        }
    }

    private function error(string $message, int $status, ?string $code = null): JsonResponse
    {
        return response()->json(array_filter(['status' => 'error', 'message' => $message, 'code' => $code], fn ($v) => $v !== null), $status);
    }
}
