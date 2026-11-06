<?php

namespace Tests\Feature\Safety;

use App\Models\AdministrativeRequest;
use App\Models\EnrollmentStatusRequest;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\StudentTransfer;
use App\Models\StudyTypeChangeRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Feature\Safety\Concerns\BuildsBranchIsolationFixtures;
use Tests\TestCase;

/** FR-027: with no authenticated user (queue, scheduler, console) the new scopes read exactly what they read before. */
class BranchScopeConsoleContextTest extends TestCase
{
    use RefreshDatabase, BuildsBranchIsolationFixtures;

    public function test_no_user_context_is_unscoped_for_every_new_scope(): void
    {
        $this->bootBranchFixtures();
        $this->makeAdminRequest($this->branchA, '9990000001');
        $this->makeAdminRequest($this->branchB, '9990000002');
        $this->makeTransfer($this->studentA, $this->branchA, $this->branchB);
        $this->makeTransfer($this->studentB, $this->branchB, $this->branchC);
        $this->makeStatusRequest($this->studentA);
        $this->makeStatusRequest($this->studentB);
        $this->makeSystemRequest($this->studentA);
        $this->makeSystemRequest($this->studentB);
        $this->makeDocument($this->studentA);
        $this->makeDocument($this->studentB);

        Auth::forgetGuards();
        $this->assertFalse(Auth::check());

        $this->assertSame(2, AdministrativeRequest::count());
        $this->assertSame(2, StudentTransfer::count());
        $this->assertSame(2, EnrollmentStatusRequest::count());
        $this->assertSame(2, StudyTypeChangeRequest::count());
        $this->assertSame(2, StudentDocument::count());
        $this->assertGreaterThanOrEqual(2, Student::count());
    }

    public function test_artisan_context_reads_all_rows(): void
    {
        $this->bootBranchFixtures();
        $this->makeStatusRequest($this->studentA);
        $this->makeStatusRequest($this->studentB);
        $this->makeDocument($this->studentB);

        $this->artisan('schedule:list')->assertExitCode(0);
        $this->assertSame(2, EnrollmentStatusRequest::count());
        $this->assertSame(1, StudentDocument::count());
    }
}
