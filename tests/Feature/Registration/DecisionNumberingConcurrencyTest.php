<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\User;
use App\Services\AdministrativeRequestService;
use App\Services\Safety\SerialNumberAllocator;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Safety\Concerns\UsesFileSqlite;
use Tests\TestCase;

/** T006 - FR-025 / SC-005: decision and request numbers are unique and gap-free under contention. */
class DecisionNumberingConcurrencyTest extends TestCase
{
    use UsesFileSqlite;

    private User $gm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFileSqlite();
        $this->seed(\Database\Seeders\AcademicSystemSeeder::class);
        $this->gm = User::where('email', 'admin@iiis.sch.ly')->firstOrFail();
        $this->actingAs($this->gm);
    }

    protected function tearDown(): void
    {
        Auth::forgetGuards();
        $this->tearDownFileSqlite();
        parent::tearDown();
    }

    private function service(): AdministrativeRequestService
    {
        return app(AdministrativeRequestService::class);
    }

    private function submit(int $i): AdministrativeRequest
    {
        return $this->service()->submit([
            'request_type' => 'GRADE_LEVEL_ENROLLMENT',
            'subject_name' => "مقدم {$i}",
            'national_id' => sprintf('77%010d', $i),
            'justification' => 'سبب كافٍ للطلب',
        ], 1, $this->gm);
    }

    public function test_one_hundred_decisions_across_two_connections_are_unique_and_gap_free(): void
    {
        $year = now()->format('Y');
        $pdo = $this->openSecondConnection();
        $requests = [];
        for ($i = 1; $i <= 100; $i++) {
            $requests[] = $this->submit($i);
        }

        foreach ($requests as $i => $req) {
            if ($i % 2 === 0) {
                $this->service()->decide($req, $this->gm, 'APPROVED', 'موافقة');
                continue;
            }
            // a second writer (independent PDO connection) allocates the next number with the same max+1 rule
            $pdo->exec('BEGIN IMMEDIATE');
            $max = $pdo->query("select max(decision_number) from administrative_decisions where decision_number like 'AD-{$year}-%'")->fetchColumn();
            $next = $max ? ((int) substr($max, -6)) + 1 : 1;
            $stmt = $pdo->prepare('insert into administrative_decisions (decision_number, request_id, outcome, issued_at, created_at, updated_at) values (?,?,?,?,?,?)');
            $now = now()->toDateTimeString();
            $stmt->execute([sprintf('AD-%s-%06d', $year, $next), $req->id, 'APPROVED', $now, $now, $now]);
            $pdo->exec('COMMIT');
        }

        $numbers = DB::table('administrative_decisions')->orderBy('decision_number')->pluck('decision_number')->all();
        $this->assertCount(100, $numbers);
        $this->assertCount(100, array_unique($numbers));
        $expected = array_map(fn ($n) => sprintf('AD-%s-%06d', $year, $n), range(1, 100));
        $this->assertSame($expected, $numbers, 'gap-free sequence');
    }

    public function test_forced_collision_triggers_retry_and_still_yields_next_number(): void
    {
        $year = now()->format('Y');
        $this->service()->decide($this->submit(1), $this->gm, 'APPROVED', 'ok');

        // the allocator answers the first attempt with a stale candidate (another writer won the race)
        $counter = new \stdClass();
        $counter->calls = 0;
        $this->app->bind(SerialNumberAllocator::class, fn () => new class($counter) extends SerialNumberAllocator {
            public function __construct(public \stdClass $counter) {}

            public function issue(string $table, string $column, string $prefix, int $padding, Closure $insert, int $attempts = 5): mixed
            {
                return parent::issue($table, $column, $prefix, $padding, function (string $candidate) use ($insert, $table) {
                    if ($table === 'administrative_decisions') {
                        $this->counter->calls++;
                    }
                    if ($this->counter->calls === 1 && $table === 'administrative_decisions') {
                        throw new UniqueConstraintViolationException('sqlite', 'insert', [], new \Exception('UNIQUE constraint failed: administrative_decisions.decision_number'));
                    }

                    return $insert($candidate);
                }, $attempts);
            }
        });

        $d = $this->service()->decide($this->submit(2), $this->gm, 'APPROVED', 'ok');
        $this->assertSame(sprintf('AD-%s-000002', $year), $d->decision_number);
        $this->assertGreaterThanOrEqual(2, $counter->calls, 'the collision was retried');
        $this->assertSame(2, DB::table('administrative_decisions')->count());
    }

    public function test_a_failed_decision_transaction_leaves_no_hole(): void
    {
        $year = now()->format('Y');
        $this->service()->decide($this->submit(1), $this->gm, 'APPROVED', 'ok');

        config(['admin_requests.types.TEST_FAILING' => [
            'label' => 'اختبار', 'decide_permission' => 'students.approve_hq',
            'handler' => FailingHandlerForTest::class, 'requires_student' => false,
            'workflow_managed' => false, 'enabled_in_ui' => false, 'notice' => [],
        ]]);
        $bad = AdministrativeRequest::forceCreate([
            'request_type' => 'TEST_FAILING', 'status' => 'PENDING_HQ', 'branch_id' => 1,
            'subject_name' => 'x', 'justification' => 'x', 'national_id' => '7799999999',
        ]);
        try {
            $this->service()->decide($bad, $this->gm, 'APPROVED', 'ok');
            $this->fail('handler failure must propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('handler failed', $e->getMessage());
        }
        $this->assertSame('PENDING_HQ', $bad->fresh()->status, 'status rolled back');
        $this->assertSame(1, DB::table('administrative_decisions')->count(), 'no orphan decision');

        $d = $this->service()->decide($this->submit(3), $this->gm, 'APPROVED', 'ok');
        $this->assertSame(sprintf('AD-%s-000002', $year), $d->decision_number, 'the rolled-back number is reused, no hole');
    }

    public function test_request_numbers_are_unique_gap_free_and_formatted(): void
    {
        $year = now()->format('Y');
        $numbers = [];
        for ($i = 1; $i <= 100; $i++) {
            $numbers[] = $this->submit($i)->request_no;
        }
        $this->assertSame(array_map(fn ($n) => sprintf('REQ-%s-%06d', $year, $n), range(1, 100)), $numbers);
        $this->assertSame(100, DB::table('administrative_requests')->distinct()->count('request_no'));
        $this->assertInstanceOf(AdministrativeDecision::class, new AdministrativeDecision());
    }
}

class FailingHandlerForTest implements \App\Services\AdminRequests\Handlers\RequestHandler
{
    public function handle(AdministrativeRequest $request, AdministrativeDecision $decision, User $actor, array $input = []): void
    {
        throw new \RuntimeException('handler failed');
    }
}
