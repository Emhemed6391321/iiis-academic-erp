<?php

namespace Tests\Feature\Results;

use App\Models\Results\Appeal;
use App\Models\Results\EnrollmentChangeRequest;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Models\Results\RolloverItem;
use App\Models\Results\RolloverRun;
use App\Models\Results\RoundAssignment;
use App\Models\Results\SubjectResult;
use App\Models\Results\YearClosingEvent;
use App\Models\Traits\BelongsToBranch;
use App\Services\Safety\DeletionGuard;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/** T009: append-only closing events, branch ownership of the 005 models and the deletion registry rows. */
class ResultsModelGuardsTest extends ResultsTestCase
{
    private function closingEvent(): YearClosingEvent
    {
        return YearClosingEvent::create([
            'academic_year_id' => $this->yearId, 'action' => 'CLOSE', 'basis' => 'CENTRAL_DECISION',
            'actor_id' => $this->superAdmin()->id, 'reason' => 'إغلاق تجريبي',
        ]);
    }

    public function test_year_closing_events_cannot_be_updated_or_deleted_through_the_model(): void
    {
        $event = $this->closingEvent();

        try {
            $event->update(['reason' => 'تعديل']);
            $this->fail('update must be refused');
        } catch (LogicException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        try {
            $event->delete();
            $this->fail('delete must be refused');
        } catch (LogicException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        $this->assertSame('إغلاق تجريبي', DB::table('year_closing_events')->where('id', $event->id)->value('reason'));
    }

    public function test_year_closing_events_cannot_be_changed_by_the_query_builder_or_raw_sql(): void
    {
        $event = $this->closingEvent();

        foreach ([
            fn () => YearClosingEvent::query()->where('id', $event->id)->update(['reason' => 'x']),
            fn () => YearClosingEvent::query()->where('id', $event->id)->delete(),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('the query builder path must be refused');
            } catch (Throwable $e) {
                $this->assertTrue($e instanceof LogicException || $e instanceof \RuntimeException || $e instanceof QueryException, get_class($e));
            }
        }
        foreach (['UPDATE year_closing_events SET reason = ?', 'DELETE FROM year_closing_events WHERE reason <> ?'] as $sql) {
            try {
                DB::statement($sql, ['خام']);
                $this->fail('the database trigger must refuse raw SQL');
            } catch (QueryException $e) {
                $this->assertStringContainsString('YEAR_CLOSING_APPEND_ONLY', $e->getMessage());
            }
        }
        $this->assertSame(1, DB::table('year_closing_events')->count());
    }

    public function test_branch_owned_models_use_the_branch_scope(): void
    {
        foreach ([
            SubjectResult::class, EnrollmentResult::class, RoundAssignment::class, ResultRelease::class,
            Appeal::class, EnrollmentChangeRequest::class, RolloverRun::class, RolloverItem::class,
        ] as $model) {
            $this->assertContains(BelongsToBranch::class, class_uses_recursive($model), $model);
        }
        $this->assertNotContains(BelongsToBranch::class, class_uses_recursive(YearClosingEvent::class), 'closing events are central');
    }

    public function test_the_deletion_registry_names_the_005_tables(): void
    {
        $blockers = collect(config('deletion_guard.entities'))->flatMap(fn ($e) => collect($e['blockers'])->pluck('table'))->unique()->all();
        foreach (['enrollment_results', 'subject_results', 'rollover_items', 'appeals'] as $table) {
            $this->assertContains($table, $blockers, "{$table} must be a deletion blocker (T022)");
        }
    }

    public function test_an_enrollment_that_owns_results_cannot_be_deleted(): void
    {
        $this->publishRules();
        $enrollment = $this->enrollmentFor($this->branchA);
        EnrollmentResult::withoutGlobalScopes()->create([
            'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId, 'enrollment_id' => $enrollment->id,
            'round' => 'FIRST', 'state' => 'COMPUTED', 'outcome' => 'PROMOTED', 'unexcused_absences' => 0, 'computed_at' => now(),
        ]);

        $this->expectException(\App\Exceptions\DeletionBlockedException::class);
        app(DeletionGuard::class)->assertDeletable('student_enrollments', $enrollment->id);
    }
}
