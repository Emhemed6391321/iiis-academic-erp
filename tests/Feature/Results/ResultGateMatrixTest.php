<?php

namespace Tests\Feature\Results;

use App\Exceptions\Results\GateDenied;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Services\Results\ResultGate;
use Illuminate\Support\Carbon;

/**
 * T047 (SC-003): 6 capabilities x 4 release states x own / foreign branch. Every cell allows or denies exactly as
 * data-model.md says; the denial carries {capability, release_state, required_state}; APPEAL_FILING closes at the deadline;
 * 006 / 008 call ResultGate::allows / assert (stub consumer below).
 */
class ResultGateMatrixTest extends ResultsTestCase
{
    /** capability => lowest state that opens it */
    private const MATRIX = [
        'GENERAL_SHEET' => 'BRANCH_READY',
        'PASS_FAIL_LISTS' => 'CENTRAL_APPROVED',
        'SUCCESS_SHEETS' => 'CENTRAL_APPROVED',
        'OFFICIAL_DOCUMENTS' => 'CENTRAL_APPROVED',
        'ROLLOVER' => 'CENTRAL_APPROVED',
        'APPEAL_FILING' => 'ANNOUNCED',
    ];

    private const ORDER = ['NONE', 'BRANCH_READY', 'CENTRAL_APPROVED', 'ANNOUNCED'];

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function setState(string $state, int $branchId, ?Carbon $deadline = null): void
    {
        ResultRelease::withoutGlobalScopes()->updateOrCreate(
            ['branch_id' => $branchId, 'academic_year_id' => $this->yearId, 'round' => 'FIRST'],
            ['state' => $state, 'announced_at' => $state === 'ANNOUNCED' ? now() : null, 'appeal_deadline_at' => $state === 'ANNOUNCED' ? ($deadline ?? now()->addDays(3)) : null],
        );
    }

    public function test_every_capability_state_cell_follows_the_matrix_for_the_own_branch(): void
    {
        $gate = app(ResultGate::class);
        foreach (self::ORDER as $state) {
            $this->setState($state, $this->branchA->id);
            foreach (self::MATRIX as $capability => $required) {
                $expected = array_search($state, self::ORDER, true) >= array_search($required, self::ORDER, true);
                $this->assertSame($expected, $gate->allows($this->branchA->id, $this->yearId, 'FIRST', $capability), "{$capability} @ {$state}");
            }
        }
    }

    public function test_a_foreign_branch_never_borrows_the_state_of_another_branch(): void
    {
        $gate = app(ResultGate::class);
        $this->setState('ANNOUNCED', $this->branchA->id);
        foreach (array_keys(self::MATRIX) as $capability) {
            $this->assertTrue($gate->allows($this->branchA->id, $this->yearId, 'FIRST', $capability), $capability);
            $this->assertFalse($gate->allows($this->branchB->id, $this->yearId, 'FIRST', $capability), "foreign {$capability}");
        }
        $this->assertSame('NONE', $gate->stateOf($this->branchB->id, $this->yearId, 'FIRST'));
    }

    public function test_the_denial_carries_capability_state_and_required_state(): void
    {
        $this->setState('BRANCH_READY', $this->branchA->id);
        try {
            app(ResultGate::class)->assert($this->branchA->id, $this->yearId, 'FIRST', 'PASS_FAIL_LISTS');
            $this->fail('expected a denial');
        } catch (GateDenied $e) {
            $this->assertSame('gate_denied', $e->errorCode);
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame(['capability' => 'PASS_FAIL_LISTS', 'release_state' => 'BRANCH_READY', 'required_state' => 'CENTRAL_APPROVED'], $e->errors);
        }
        app(ResultGate::class)->assert($this->branchA->id, $this->yearId, 'FIRST', 'GENERAL_SHEET'); // allowed: no throw
        $this->assertTrue(true);
    }

    public function test_appeal_filing_closes_at_the_stored_deadline(): void
    {
        $gate = app(ResultGate::class);
        $this->setState('ANNOUNCED', $this->branchA->id, Carbon::parse('2030-03-10 23:59:59'));
        $this->assertTrue($gate->allows($this->branchA->id, $this->yearId, 'FIRST', 'APPEAL_FILING', Carbon::parse('2030-03-10 23:59:00')));
        $this->assertFalse($gate->allows($this->branchA->id, $this->yearId, 'FIRST', 'APPEAL_FILING', Carbon::parse('2030-03-11 00:00:01')));
        // the other capabilities stay open after the deadline
        $this->assertTrue($gate->allows($this->branchA->id, $this->yearId, 'FIRST', 'OFFICIAL_DOCUMENTS', Carbon::parse('2030-03-11 00:00:01')));
        try {
            $gate->assert($this->branchA->id, $this->yearId, 'FIRST', 'APPEAL_FILING', Carbon::parse('2030-03-11 00:00:01'));
            $this->fail('expected a denial');
        } catch (GateDenied $e) {
            $this->assertSame('deadline_passed', $e->errorCode);
            $this->assertSame('ANNOUNCED', $e->errors['required_state']);
        }
    }

    public function test_an_unknown_capability_is_a_programming_error(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(ResultGate::class)->allows($this->branchA->id, $this->yearId, 'FIRST', 'SOMETHING_ELSE');
    }

    public function test_the_gate_can_be_asked_by_enrollment_as_documents_and_reports_do(): void
    {
        $this->publishBothYears();
        $e = $this->enrollIn($this->yearId, $this->branchA);
        $gate = app(ResultGate::class);
        $this->assertFalse($gate->allowsEnrollment($e->id, 'FIRST', 'OFFICIAL_DOCUMENTS'));
        $this->setState('CENTRAL_APPROVED', $this->branchA->id);
        $this->assertTrue($gate->allowsEnrollment($e->id, 'FIRST', 'OFFICIAL_DOCUMENTS'));
        $this->assertFalse($gate->allowsEnrollment($this->enrollIn($this->yearId, $this->branchB)->id, 'FIRST', 'OFFICIAL_DOCUMENTS'));
    }

    public function test_a_stub_consumer_of_006_uses_only_the_public_gate_api(): void
    {
        $consumer = new class(app(ResultGate::class))
        {
            public function __construct(private readonly ResultGate $gate) {}

            public function issueDocument(int $branchId, int $yearId): string
            {
                $this->gate->assert($branchId, $yearId, 'FIRST', ResultGate::OFFICIAL_DOCUMENTS);

                return 'issued';
            }
        };
        $this->setState('BRANCH_READY', $this->branchA->id);
        try {
            $consumer->issueDocument($this->branchA->id, $this->yearId);
            $this->fail('a document must not be issued before central approval');
        } catch (GateDenied $e) {
            $this->assertSame('OFFICIAL_DOCUMENTS', $e->errors['capability']);
        }
        $this->setState('CENTRAL_APPROVED', $this->branchA->id);
        $this->assertSame('issued', $consumer->issueDocument($this->branchA->id, $this->yearId));
    }

    public function test_the_http_middleware_answers_422_gate_denied_with_the_payload(): void
    {
        $this->openResultsModule();
        $this->publishBothYears();
        $e = $this->enrollIn($this->yearId, $this->branchA);
        EnrollmentResult::factory()->create(['enrollment_id' => $e->id, 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId]);
        $manager = $this->resultsUser('branch_manager', $this->branchA);

        $this->actingAs($manager)->getJson("/api/v1/releases/general-sheet?year={$this->yearId}&round=FIRST")
            ->assertStatus(422)->assertJsonPath('code', 'gate_denied')
            ->assertJsonPath('errors.capability', 'GENERAL_SHEET')->assertJsonPath('errors.release_state', 'NONE')->assertJsonPath('errors.required_state', 'BRANCH_READY');

        $this->setState('BRANCH_READY', $this->branchA->id);
        $this->actingAs($manager)->getJson("/api/v1/releases/general-sheet?year={$this->yearId}&round=FIRST")->assertOk();
        $this->actingAs($manager)->getJson("/api/v1/releases/lists?year={$this->yearId}&round=FIRST")
            ->assertStatus(422)->assertJsonPath('errors.capability', 'PASS_FAIL_LISTS')->assertJsonPath('errors.required_state', 'CENTRAL_APPROVED');
        $this->actingAs($manager)->getJson("/api/v1/releases/success-sheets?year={$this->yearId}&round=FIRST")
            ->assertStatus(422)->assertJsonPath('errors.capability', 'SUCCESS_SHEETS');

        $this->setState('CENTRAL_APPROVED', $this->branchA->id);
        $this->actingAs($manager)->getJson("/api/v1/releases/lists?year={$this->yearId}&round=FIRST")->assertOk();
        $this->actingAs($manager)->getJson("/api/v1/releases/success-sheets?year={$this->yearId}&round=FIRST")->assertOk();
    }
}
