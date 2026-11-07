<?php

namespace App\Services;

use App\Exceptions\DeletionBlockedException;
use App\Models\AcademicYear;
use App\Services\Academic\AcademicAudit;
use App\Services\Academic\AcademicAuditEvent;
use App\Services\Safety\DeletionGuard;
use App\Services\Safety\GuardResult;
use App\Models\Course;
use App\Models\GradeBatch;
use App\Models\StudentGrade;
use App\Models\StudentAttendance;
use App\Models\Student;
use App\Models\OperationalWindow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;

class StudyYearDeletionService
{
    /**
     * Inspect study year relationships and compile a detailed dependencies report.
     */
    public function inspectDependencies(AcademicYear $year): array
    {
        $report = [];
        $totalRecords = 0;

        // 1. Current Active Year Check
        if ($year->is_current) {
            $report['is_current'] = [
                'count' => 1,
                'label' => 'العام الدراسي هو العام النشط حالياً والمعتمد لكافة العمليات',
                'critical' => true,
            ];
            $totalRecords++;
        }

        // 2. Locked / Archived Year Check
        if ($year->is_locked || strtoupper($year->status ?? '') === 'ARCHIVED') {
            $report['is_locked'] = [
                'count' => 1,
                'label' => 'العام الدراسي مقفل أو مؤرشف نهائياً في السجلات الرسمية',
                'critical' => true,
            ];
            $totalRecords++;
        }

        // 3. Student Grades & Grade Batches
        $gradeBatchesCount = GradeBatch::where('academic_year_id', $year->id)->count();
        $studentGradesCount = 0;
        if ($gradeBatchesCount > 0) {
            $studentGradesCount = StudentGrade::whereIn(
                'grade_batch_id',
                GradeBatch::where('academic_year_id', $year->id)->pluck('id')
            )->count();
        }
        if ($gradeBatchesCount > 0 || $studentGradesCount > 0) {
            $report['grades'] = [
                'count' => $studentGradesCount + $gradeBatchesCount,
                'label' => "سجلات درجات وامتحانات ({$studentGradesCount} درجة فردية و{$gradeBatchesCount} كشف رصد)",
                'critical' => true,
            ];
            $totalRecords += ($studentGradesCount + $gradeBatchesCount);
        }

        // 4. Student Attendance Records
        if (Schema::hasTable('student_attendance')) {
            $attendanceCount = StudentAttendance::where('academic_year_id', $year->id)->count();
            if ($attendanceCount > 0) {
                $report['attendance'] = [
                    'count' => $attendanceCount,
                    'label' => "سجلات حضور وغياب الطلاب ({$attendanceCount} سجل حضور)",
                    'critical' => true,
                ];
                $totalRecords += $attendanceCount;
            }
        }

        // 5. Enrolled Students
        $studentsCount = Student::where('enrolled_academic_year_id', $year->id)->count();
        if ($studentsCount > 0) {
            $report['students'] = [
                'count' => $studentsCount,
                'label' => "طلاب مقيدون رسمياً تحت قيد هذا العام ({$studentsCount} طالب)",
                'critical' => true,
            ];
            $totalRecords += $studentsCount;
        }

        // 6. Classes & Sections
        if (Schema::hasTable('academic_classes')) {
            $classesCount = DB::table('academic_classes')->where('academic_year_id', $year->id)->count();
            if ($classesCount > 0) {
                $report['classes'] = [
                    'count' => $classesCount,
                    'label' => "شعب وفصول دراسية ({$classesCount} شعبة)",
                    'critical' => true,
                ];
                $totalRecords += $classesCount;
            }
        }

        // 7. Rollover / Progression Logs
        if (Schema::hasTable('academic_year_rollover_logs')) {
            $rolloverCount = DB::table('academic_year_rollover_logs')
                ->where('source_academic_year_id', $year->id)
                ->orWhere('target_academic_year_id', $year->id)
                ->count();
            if ($rolloverCount > 0) {
                $report['rollover_logs'] = [
                    'count' => $rolloverCount,
                    'label' => "سجلات ترحيل وترقية دراسية ({$rolloverCount} عملية ترحيل)",
                    'critical' => true,
                ];
                $totalRecords += $rolloverCount;
            }
        }

        // 8. Workflow Requests
        if (Schema::hasTable('enrollment_status_requests')) {
            $requestsCount = DB::table('enrollment_status_requests')
                ->where('target_academic_year_id', $year->id)
                ->count();
            if ($requestsCount > 0) {
                $report['requests'] = [
                    'count' => $requestsCount,
                    'label' => "طلبات إيقاف وتجديد قيد طلابية ({$requestsCount} طلب)",
                    'critical' => true,
                ];
                $totalRecords += $requestsCount;
            }
        }

        // 9. Courses assigned to this year
        $coursesCount = Course::where('academic_year_id', $year->id)->count();
        if ($coursesCount > 0) {
            $report['courses'] = [
                'count' => $coursesCount,
                'label' => "مقررات دراسية مخصصة للعام ({$coursesCount} مقرر)",
                'critical' => false,
            ];
        }

        return [
            'can_delete' => ($totalRecords === 0),
            'total_blocking_records' => $totalRecords,
            'dependencies' => $report,
            'summary_message' => $totalRecords > 0
                ? "لا يمكن إزالة العام الدراسي «{$year->name}» لوجود ({$totalRecords}) سجلاً تشغيلياً وأكاديمياً مرتبطاً به."
                : "العام الدراسي «{$year->name}» خالٍ تماماً من أي ارتباطات تشغيلية أو دراسية، ويمكن إزالته بأمان.",
        ];
    }

    /**
     * Combine the detailed year inspection with the DeletionGuard registry; blocked => DeletionBlockedException (HTTP 409).
     *
     * @throws DeletionBlockedException
     */
    public function assertDeletable(AcademicYear $year): void
    {
        $inspection = $this->inspectDependencies($year);
        $guarded = app(DeletionGuard::class)->check('academic_years', $year->id);

        if ($inspection['can_delete'] && $guarded->allowed) {
            return;
        }

        $blockers = [];
        foreach ($inspection['dependencies'] as $key => $dep) {
            if (!empty($dep['critical'])) {
                $blockers[] = ['key' => $key, 'table' => $key, 'label' => $dep['label'], 'count' => (int) $dep['count']];
            }
        }
        if ($blockers === []) {
            $blockers = $guarded->blockers;
        }

        $message = $inspection['can_delete']
            ? app(DeletionGuard::class)->message($guarded, $year->name)
            : $inspection['summary_message'];

        throw new DeletionBlockedException(
            new GuardResult('academic_years', $year->id, false, $blockers, $guarded->alternative),
            $message
        );
    }

    /**
     * Safely delete the study year inside a Database Transaction if and only if no blocking records exist.
     */
    public function safeDelete(AcademicYear $year, ?int $userId = null, ?string $ip = null): array
    {
        $this->assertDeletable($year);

        $yearId = $year->id;
        $yearName = $year->name;
        $yearCode = $year->code;

        DB::transaction(function () use ($year, $yearId, $yearName, $yearCode, $userId, $ip) {
            // Re-check inside the transaction (a concurrent insert must not slip through).
            $this->assertDeletable($year);

            // Remove safe ancillary records
            Course::where('academic_year_id', $yearId)->delete();
            if (Schema::hasTable('academic_calendar_events')) {
                DB::table('academic_calendar_events')->where('academic_year_id', $yearId)->delete();
            }
            if (Schema::hasTable('academic_schedules')) {
                DB::table('academic_schedules')->where('academic_year_id', $yearId)->delete();
            }
            if (Schema::hasTable('operational_windows')) {
                OperationalWindow::where('academic_year_id', $yearId)->delete();
            }

            // Feature 004 ancillary rows that exist only because the year exists (the blockers above already refuse a
            // year with sheets or issued seat numbers, so only the default pattern and system rows are left here).
            if (Schema::hasTable('seat_number_patterns')) {
                DB::table('seat_number_patterns')->where('academic_year_id', $yearId)->delete();
            }
            if (Schema::hasTable('academic_year_grade_systems')) {
                DB::table('academic_year_grade_systems')->where('academic_year_id', $yearId)->delete();
            }

            // Delete the study year
            $year->delete();

            // Forensic audit through the throwing 001 ledger (Constitution IV): when it cannot write, the delete rolls back.
            app(AcademicAudit::class)->record(new AcademicAuditEvent(
                eventType: 'ACADEMIC_YEAR_SAFE_DELETED',
                entityType: 'academic_year',
                entityId: $yearId,
                old: ['name' => $yearName, 'code' => $yearCode],
                description: "حذف آمن للعام الدراسي «{$yearName}» (رمز: {$yearCode}) بعد التحقق من خلوه التام من الارتباطات.",
                actorId: $userId,
                payload: ['year_id' => $yearId, 'name' => $yearName, 'code' => $yearCode, 'ip' => $ip],
            ));
        });

        return [
            'success' => true,
            'message' => "تم حذف العام الدراسي «{$yearName}» بأمان وتوثيق العملية في سجل التدقيق.",
        ];
    }
}
