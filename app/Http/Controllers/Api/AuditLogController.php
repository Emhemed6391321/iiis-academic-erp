<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Models\GradeLog;
use App\Models\Marks\MarkSheet;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SystemAuditTrail;
use App\Services\Marks\MarkHistoryQuery;

class AuditLogController extends Controller
{
    public function getGradeLogs(Request $request): JsonResponse
    {
        $page = GradeLog::with(['student', 'course', 'branch', 'user'])
            ->orderBy('id', 'desc')
            ->paginate(50);

        return response()->json([
            'success' => true,
            'logs' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function getSystemAuditTrails(Request $request): JsonResponse
    {
        $page = SystemAuditTrail::with(['user', 'branch'])
            ->when($request->boolean('marks'), fn ($q) => $q->whereIn('event_type', array_keys(MarkHistoryQuery::LABELS)))
            ->orderBy('id', 'desc')
            ->paginate(50);
        $this->describeMarks($page->getCollection(), $request->user());

        return response()->json([
            'success' => true,
            'trails' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /** Marks events are stored as codes and ids; this adds what a reader needs. Diploma sheets keep the label only without marks.enter_diploma. */
    private function describeMarks(\Illuminate\Support\Collection $rows, \App\Models\User $user): void
    {
        $ids = [];
        foreach ($rows as $row) {
            if (isset(MarkHistoryQuery::LABELS[$row->event_type])) {
                preg_match_all('#(enrollment|subject|sheet):(\d+)#', (string) $row->entity_id, $m);
                $ids[$row->id] = array_combine($m[1], $m[2]);
            }
        }
        $sheets = MarkSheet::withoutGlobalScopes()->whereIn('id', array_column($ids, 'sheet'))->get(['id', 'subject_id', 'component'])->keyBy('id');
        $enrollments = StudentEnrollment::withoutGlobalScopes()->with(['student' => fn ($q) => $q->withoutGlobalScopes()])
            ->whereIn('id', array_column($ids, 'enrollment'))->get()->keyBy('id');
        $subjects = Subject::query()->whereIn('id', $sheets->pluck('subject_id')->merge(array_column($ids, 'subject')))->get()->keyBy('id');
        $statuses = ['EMPTY' => 'فارغة', 'ABSENT_EXCUSED' => 'غياب بعذر', 'ABSENT_UNEXCUSED' => 'غياب بدون عذر', 'CHEATING' => 'غش'];
        $value = function ($json) use ($statuses): ?string {
            $v = is_string($json) ? json_decode($json, true) : $json;

            return isset($v['value']) ? (string) (+$v['value']) : ($statuses[$v['status'] ?? ''] ?? null);
        };

        foreach ($rows as $row) {
            if (! isset($ids[$row->id])) {
                continue;
            }
            $sheet = $sheets[$ids[$row->id]['sheet'] ?? 0] ?? null;
            $enrollment = $enrollments[$ids[$row->id]['enrollment'] ?? 0] ?? null;
            $visible = $sheet !== null && ($sheet->component !== MarkSheet::COMPONENT_DIPLOMA_EXAM || $user->hasPermission('marks.enter_diploma'))
                && ($enrollment === null || $user->canSeeEnrollmentSection($enrollment->department_id === null ? null : (int) $enrollment->department_id));
            $row->setAttribute('mark', ['label' => MarkHistoryQuery::LABELS[$row->event_type]] + ($visible ? [
                'student' => $enrollment?->student?->full_name,
                'subject' => $subjects[$ids[$row->id]['subject'] ?? $sheet->subject_id]?->default_name ?? null,
                'old' => $enrollment ? $value($row->old_values) : null,
                'new' => $enrollment ? $value($row->new_values) : null,
            ] : []));
        }
    }

    public function getLiveNotificationsAndAlerts(Request $request): JsonResponse
    {
        $alerts = [];
        $unreadCount = 0;

        // 1. Pending Student Workflow Requests (طلبات الطلاب بانتظار موافقة رئيس قسم الدراسة والامتحانات)
        $pendingEnrollment = \App\Models\EnrollmentStatusRequest::with('student.branch')
            ->where('final_status', 'PENDING')
            ->orderBy('id', 'desc')
            ->limit(5)
            ->get();

        foreach ($pendingEnrollment as $req) {
            $studentName = $req->student ? ($req->student->first_name . ' ' . $req->student->family_name) : 'طالب';
            $branchName = $req->student?->branch?->name ?? 'الفرع';
            $typeLabel = $req->getTypeLabel();

            $alerts[] = [
                'id' => 'wf_status_' . $req->id,
                'title' => "طلب {$typeLabel} بانتظار الاعتماد المركزي",
                'description' => "مقدم بتأييد مدير {$branchName} للطالب {$studentName}",
                'time_ago' => $req->created_at ? $req->created_at->diffForHumans() : 'حديثاً',
                'badge_color' => 'bg-amber-500',
                'target_section' => 'student_workflow',
                'type' => 'WORKFLOW',
            ];
            $unreadCount++;
        }

        // 2. Pending Study Type Change Requests
        $pendingSystem = \App\Models\StudyTypeChangeRequest::with('student.branch')
            ->where('final_status', 'PENDING')
            ->orderBy('id', 'desc')
            ->limit(3)
            ->get();

        foreach ($pendingSystem as $req) {
            $studentName = $req->student ? ($req->student->first_name . ' ' . $req->student->family_name) : 'طالب';
            $branchName = $req->student?->branch?->name ?? 'الفرع';

            $alerts[] = [
                'id' => 'wf_system_' . $req->id,
                'title' => "طلب تغيير صفة القيد (نظامي/انتساب)",
                'description' => "مقدم بتأييد مدير {$branchName} للطالب {$studentName}",
                'time_ago' => $req->created_at ? $req->created_at->diffForHumans() : 'حديثاً',
                'badge_color' => 'bg-indigo-500',
                'target_section' => 'student_workflow',
                'type' => 'WORKFLOW',
            ];
            $unreadCount++;
        }

        // 3. Pending Student Transfers
        $pendingTransfers = \App\Models\StudentTransfer::with(['student', 'fromBranch', 'toBranch'])
            ->where('status', 'PENDING')
            ->orderBy('id', 'desc')
            ->limit(3)
            ->get();

        foreach ($pendingTransfers as $req) {
            $studentName = $req->student ? ($req->student->first_name . ' ' . $req->student->family_name) : 'طالب';
            $fromName = $req->fromBranch?->name ?? 'الفرع المصدر';
            $toName = $req->toBranch?->name ?? 'الفرع المستقبل';

            $alerts[] = [
                'id' => 'wf_transfer_' . $req->id,
                'title' => "طلب نقل طالب بين الفروع ({$fromName} ➔ {$toName})",
                'description' => "مقدم بتأييد مدير الفرع للطالب {$studentName}",
                'time_ago' => $req->created_at ? $req->created_at->diffForHumans() : 'حديثاً',
                'badge_color' => 'bg-purple-500',
                'target_section' => 'student_workflow',
                'type' => 'TRANSFER',
            ];
            $unreadCount++;
        }

        // 4. Pending Grade Batches (دفعات الكنترول)
        // GradeBatch is scoped per branch/department/study year (there is no course relation)
        $pendingBatches = \App\Models\GradeBatch::with(['branch', 'department'])
            ->whereIn('status', ['SUBMITTED_TO_HQ', 'PENDING'])
            ->orderBy('id', 'desc')
            ->limit(3)
            ->get();

        foreach ($pendingBatches as $b) {
            $branchName = $b->branch?->name ?? 'الفرع';
            $departmentName = $b->department?->name ?? 'القسم';

            $alerts[] = [
                'id' => 'batch_' . $b->id,
                'title' => "دفعة درجات ورصد بانتظار الاعتماد المركزي",
                'description' => "مرفوعة من {$branchName} لقسم {$departmentName}",
                'time_ago' => $b->submitted_at ? \Carbon\Carbon::parse($b->submitted_at)->diffForHumans() : 'حديثاً',
                'badge_color' => 'bg-blue-500',
                'target_section' => 'study_and_exams',
                'type' => 'EXAM',
            ];
            $unreadCount++;
        }

        // 5. Recent Sensitive Audit Trails
        $recentAudits = SystemAuditTrail::with('user')
            ->orderBy('id', 'desc')
            ->limit(4)
            ->get();

        foreach ($recentAudits as $trail) {
            $userName = $trail->user?->name ?? 'النظام';
            $alerts[] = [
                'id' => 'audit_' . $trail->id,
                'title' => $trail->description ?: 'إجراء تدقيق وتعديل هيكلي/أكاديمي',
                'description' => "تم بواسطة {$userName} (" . ($trail->event_type ?: 'AUDIT') . ")",
                'time_ago' => $trail->created_at ? $trail->created_at->diffForHumans() : 'مؤخراً',
                'badge_color' => 'bg-emerald-500',
                'target_section' => 'audit',
                'type' => 'AUDIT',
            ];
        }

        return response()->json([
            'success' => true,
            'unread_count' => $unreadCount,
            'alerts' => $alerts,
        ]);
    }
}
