<?php

namespace Tests\Feature\Marks;

/** The entry screen and the review print list students in Arabic alphabetical order, whatever order they were enrolled in. */
class SheetNameOrderTest extends MarksTestCase
{
    use BuildsSheets;

    public function test_cells_come_in_alphabetical_order_with_gender(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['first_name' => 'يوسف', 'gender' => 'MALE']);
        $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['first_name' => 'أحمد', 'gender' => 'MALE']);
        $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['first_name' => 'خديجة', 'gender' => 'FEMALE']);
        $user = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($user, $this->sheetPayload());

        $cells = $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk()->json('data.cells');
        $this->assertSame(['أحمد', 'خديجة', 'يوسف'], array_map(fn ($c) => mb_substr($c['student_name'], 0, mb_strpos($c['student_name'], ' ') ?: null), $cells));
        $this->assertSame(['MALE', 'FEMALE', 'MALE'], array_column($cells, 'gender'));
    }
}
