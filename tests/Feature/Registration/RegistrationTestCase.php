<?php

namespace Tests\Feature\Registration;

use App\Models\AcademicYear;
use App\Models\AdministrativeRequest;
use App\Models\Branch;
use App\Models\OperationalWindow;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Safety\Concerns\BuildsBranchIsolationFixtures;
use Tests\TestCase;

/**
 * Shared helpers for feature 002 (registration fixes).
 * Provides: branch manager (the seeded Tripoli QA account, not a new one), a second-branch manager,
 * the GM (super_admin), an hq_studies_exams_office_director user, and Student / request / window factories.
 * File-database (concurrency) tests add Tests\Feature\Safety\Concerns\UsesFileSqlite themselves.
 */
abstract class RegistrationTestCase extends TestCase
{
    use RefreshDatabase;
    use BuildsBranchIsolationFixtures;

    protected User $gm;
    protected User $director;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->bootBranchFixtures();   // managerA (Tripoli, branch 01), managerB (branch 02), central (GM), hqUser
        $this->gm = $this->central;
        $this->director = $this->makeDirector();
    }

    protected function makeDirector(): User
    {
        $role = Role::where('name', 'hq_studies_exams_office_director')->firstOrFail();
        $u = $this->gm->replicate();
        $u->email = 'studies.director@iiis.sch.ly';
        foreach (['national_id', 'employee_number', 'phone', 'username'] as $col) {
            if (array_key_exists($col, $u->getAttributes()) && $u->{$col} !== null) {
                $u->{$col} = $u->{$col} . 'd';
            }
        }
        $u->role_id = $role->id;
        $u->branch_id = null;
        $u->save();
        $u->forceFill(['must_change_password' => false])->save();

        return $u;
    }

    /** A GLOBAL user that passes the legacy route (students.approve_hq) but holds none of the 002 decide permissions. */
    protected function hqUserWithoutDecidePermission(): User
    {
        $role = Role::where('name', 'hq_documentation_info')->firstOrFail();
        $u = $this->gm->replicate();
        $u->email = 'hq.no.decide@iiis.sch.ly';
        foreach (['national_id', 'employee_number', 'phone', 'username'] as $col) {
            if (array_key_exists($col, $u->getAttributes()) && $u->{$col} !== null) {
                $u->{$col} = $u->{$col} . 'n';
            }
        }
        $u->role_id = $role->id;
        $u->branch_id = null;
        $u->save();
        $u->forceFill(['must_change_password' => false])->save();
        $this->grant($u, 'students.approve_hq');

        return $u->fresh();
    }

    protected function makeStudentIn(Branch $branch, string $nid, string $status = 'ENROLLED_ACTIVE'): Student
    {
        $s = $this->makeStudent($branch, $nid);
        if ($status !== 'ENROLLED_ACTIVE') {
            Student::withoutGlobalScopes()->whereKey($s->id)->update(['academic_status' => $status, 'academic_number' => null]);
            $s = Student::withoutGlobalScopes()->find($s->id);
        }

        return $s;
    }

    protected function makeWindow(string $type = 'REGISTRATION', bool $open = true): OperationalWindow
    {
        $year = AcademicYear::where('is_current', true)->first();

        return OperationalWindow::create([
            'academic_year_id' => $year?->id,
            'window_type' => $type,
            'title' => 'نافذة ' . $type,
            'start_at' => $open ? now()->subDay() : now()->addDays(10),
            'end_at' => $open ? now()->addDays(10) : now()->addDays(20),
            'is_active' => true,
            'created_by' => $this->gm->id,
        ]);
    }

    protected function makePendingRequest(Branch $branch, string $type = 'GRADE_LEVEL_ENROLLMENT', string $nid = '9990000001'): AdministrativeRequest
    {
        return AdministrativeRequest::forceCreate([
            'request_type' => $type, 'status' => AdministrativeRequest::STATUS_PENDING,
            'branch_id' => $branch->id, 'requested_by' => $this->gm->id, 'subject_name' => 'مقدم ' . $nid,
            'national_id' => $nid, 'justification' => 'سبب كافٍ للطلب',
        ]);
    }
}
