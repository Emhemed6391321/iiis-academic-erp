<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicReviewItem;
use App\Services\Academic\ReviewItemRecorder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AcademicTestCase;

/** T012 / data-model 2.1: unified review items; idempotent logical key; never deleted. */
class AcademicReviewItemTest extends AcademicTestCase
{
    private const KINDS = [
        'YEAR_LABEL_INVALID', 'AMBIGUOUS_YEAR_STATE', 'COURSE_SUBJECT_UNMATCHED', 'COURSE_SUBJECT_AMBIGUOUS',
        'BRANCH_CODE_UNMATCHED', 'BACKFILL_EXCEPTION', 'SEED_ASSUMPTION', 'WINDOW_KEY_CONFLICT',
    ];

    public function test_recording_the_same_logical_item_twice_creates_one_row(): void
    {
        $recorder = app(ReviewItemRecorder::class);

        $first = $recorder->record('SEED_ASSUMPTION', 'rule_set_version', 11, ['field' => 'raise_scope']);
        $second = $recorder->record('SEED_ASSUMPTION', 'rule_set_version', 11, ['field' => 'raise_scope']);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, AcademicReviewItem::where('kind', 'SEED_ASSUMPTION')->where('entity_type', 'rule_set_version')->where('entity_id', 11)->count());
    }

    public function test_all_eight_kinds_are_accepted_and_unknown_kinds_are_refused(): void
    {
        $recorder = app(ReviewItemRecorder::class);
        foreach (self::KINDS as $i => $kind) {
            $recorder->record($kind, 'test', $i + 1, []);
        }
        // count only this test's rows: migrations seed review items of their own (feature 003 batch 2)
        $this->assertSame(count(self::KINDS), AcademicReviewItem::where('entity_type', 'test')->count());

        $this->expectException(InvalidArgumentException::class);
        $recorder->record('SOMETHING_ELSE', 'test', 1, []);
    }

    public function test_deleting_a_review_item_is_refused(): void
    {
        $item = app(ReviewItemRecorder::class)->record('BACKFILL_EXCEPTION', 'student', 5, ['reason' => 'no branch']);

        $this->expectException(\Throwable::class);
        $item->delete();
    }

    public function test_resolve_sets_resolved_fields_and_keeps_the_row(): void
    {
        $user = $this->superAdmin();
        $item = app(ReviewItemRecorder::class)->record('BRANCH_CODE_UNMATCHED', 'branch', 3, []);

        $item->resolve($user->id, 'لا يوجد رمز امتحاني للفرع في الكشوف الرسمية');

        $row = DB::table('academic_review_items')->where('id', $item->id)->first();
        $this->assertNotNull($row->resolved_at);
        $this->assertSame($user->id, (int) $row->resolved_by);
        $this->assertSame('لا يوجد رمز امتحاني للفرع في الكشوف الرسمية', $row->resolution_note);
    }
}
