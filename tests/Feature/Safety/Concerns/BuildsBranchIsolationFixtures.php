<?php

namespace Tests\Feature\Safety\Concerns;

use App\Models\AcademicYear;
use App\Models\AdministrativeRequest;
use App\Models\Branch;
use App\Models\Department;
use App\Models\EnrollmentStatusRequest;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\StudentTransfer;
use App\Models\StudyTypeChangeRequest;
use App\Models\StudyYear;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Two-branch fixture for the US6 isolation tests: managerA (branch 01), managerB (branch 02),
 * a third branch 03, central admin (GLOBAL scope) and an HQ non-super user.
 * All rows are created through forceCreate with no authenticated user, i.e. unscoped.
 */
trait BuildsBranchIsolationFixtures
{
    protected User $managerA;
    protected User $managerB;
    protected User $central;
    protected User $hqUser;
    protected Branch $branchA;
    protected Branch $branchB;
    protected Branch $branchC;
    protected Student $studentA;
    protected Student $studentB;

    protected function bootBranchFixtures(): void
    {
        $this->seed(\Database\Seeders\AcademicSystemSeeder::class);
        User::query()->update(['must_change_password' => false]);

        $this->branchA = Branch::where('code', '01')->firstOrFail();
        $this->branchB = Branch::where('code', '02')->firstOrFail();
        $this->branchC = Branch::where('code', '03')->firstOrFail();

        $this->managerA = User::where('email', 'manager.tip@iiis.sch.ly')->firstOrFail();
        $this->central = User::where('email', 'admin@iiis.sch.ly')->firstOrFail();
        $this->hqUser = User::where('email', 'students.hq@iiis.sch.ly')->firstOrFail();

        $this->managerB = $this->cloneManager('b', $this->branchB);

        $this->studentA = $this->makeStudent($this->branchA, '100000000001');
        $this->studentB = $this->makeStudent($this->branchB, '200000000002');
    }

    protected function cloneManager(string $tag, Branch $branch): User
    {
        $u = $this->managerA->replicate();
        $u->email = "manager.{$tag}@iiis.sch.ly";
        foreach (['national_id', 'employee_number', 'phone', 'username'] as $col) {
            if (array_key_exists($col, $u->getAttributes()) && $u->{$col} !== null) {
                $u->{$col} = $u->{$col} . $tag;
            }
        }
        $u->branch_id = $branch->id;
        $u->save();
        $u->forceFill(['must_change_password' => false])->save();

        return $u;
    }

    protected function makeStudent(Branch $branch, string $nid): Student
    {
        $year = AcademicYear::where('is_current', true)->first()
            ?? AcademicYear::create(['name' => '2026/2027', 'code' => 'AY-ISO', 'start_date' => '2026-09-01', 'end_date' => '2027-06-30', 'is_current' => true]);
        $studyYear = StudyYear::first() ?? StudyYear::create(['name' => 'السنة الأولى', 'level_order' => 1]);
        $department = Department::first() ?? Department::create(['name' => 'الشريعة', 'code' => 'SHR-ISO']);

        return Student::create([
            'first_name' => 'طالب', 'father_name' => 'أب', 'grandfather_name' => 'جد', 'family_name' => 'ع' . $nid,
            'mother_name' => 'أم', 'national_id' => $nid, 'birth_date' => '2005-01-01', 'birth_place' => 'طرابلس',
            'gender' => 'MALE', 'nationality' => 'ليبي', 'nationality_category' => 'LIBYAN',
            'phone' => '091' . substr($nid, 3, 7), 'guardian_phone' => '092' . substr($nid, 3, 7),
            'branch_id' => $branch->id, 'current_study_year_id' => $studyYear->id,
            'enrolled_academic_year_id' => $year->id, 'academic_year_id' => $year->id, 'department_id' => $department->id,
            'academic_status' => 'ENROLLED_ACTIVE', 'study_type' => 'REGULAR', 'is_archived' => false,
            'academic_number' => 'ACN-' . $nid,
        ]);
    }

    protected function makeAdminRequest(Branch $branch, string $nid = '9990000001'): AdministrativeRequest
    {
        return AdministrativeRequest::forceCreate([
            'request_type' => AdministrativeRequest::TYPE_GRADE_LEVEL, 'status' => AdministrativeRequest::STATUS_PENDING,
            'branch_id' => $branch->id, 'requested_by' => $this->central->id, 'subject_name' => 'مقدم ' . $nid,
            'national_id' => $nid, 'justification' => 'سبب',
            'study_year_id' => StudyYear::first()?->id,
        ]);
    }

    protected function makeTransfer(Student $student, Branch $from, Branch $to): StudentTransfer
    {
        return StudentTransfer::forceCreate([
            'student_id' => $student->id, 'from_branch_id' => $from->id, 'to_branch_id' => $to->id,
            'status' => 'PENDING', 'transfer_stage' => 'PENDING', 'reason' => 'نقل', 'requested_by' => $this->central->id,
        ]);
    }

    protected function makeStatusRequest(Student $student): EnrollmentStatusRequest
    {
        return EnrollmentStatusRequest::forceCreate([
            'student_id' => $student->id, 'request_type' => 'PAUSE', 'reason' => 'سبب',
            'branch_status' => 'PENDING', 'hq_status' => 'PENDING', 'final_status' => 'PENDING', 'created_by' => $this->central->id,
        ]);
    }

    protected function makeSystemRequest(Student $student): StudyTypeChangeRequest
    {
        return StudyTypeChangeRequest::forceCreate([
            'student_id' => $student->id, 'old_type' => 'REGULAR', 'new_type' => 'INTISAB', 'reason' => 'سبب',
            'branch_status' => 'PENDING', 'hq_status' => 'PENDING', 'board_status' => 'PENDING', 'final_status' => 'PENDING',
            'created_by' => $this->central->id,
        ]);
    }

    protected function makeDocument(Student $student, string $type = 'NATIONAL_ID_CARD'): StudentDocument
    {
        return StudentDocument::forceCreate([
            'student_id' => $student->id, 'document_type' => $type, 'original_name' => 'x.pdf',
            'file_size' => 10, 'mime_type' => 'application/pdf', 'is_required' => true,
            'file_path' => 'secure_vault/students/x' . $student->id . $type . '.pdf', 'file_hash' => str_repeat('a', 64),
            'uploaded_by' => $this->central->id,
        ]);
    }

    protected function grant(User $user, string $code): void
    {
        $perm = \App\Models\Permission::where('code', $code)->firstOrFail();
        $user->directPermissions()->syncWithoutDetaching([$perm->id => ['is_granted' => true]]);
        $user->unsetRelation('directPermissions');
    }

    /** Run a closure as a user and always log out afterwards (no leakage between assertions). */
    protected function asUser(User $user, \Closure $fn): mixed
    {
        $this->actingAs($user);
        try {
            return $fn();
        } finally {
            Auth::forgetGuards();
        }
    }
}
