<?php

namespace Tests\Feature\Teachers;

use App\Models\Branch;
use App\Models\Teachers\ReserveDuty;
use App\Models\Teachers\Teacher;
use App\Models\Teachers\TeacherMovement;
use App\Models\Teachers\TeacherPosting;
use App\Models\Teachers\TeachingAssignment;
use App\Models\Teachers\TimetableEntry;
use App\Services\Teachers\TeacherPostingService;
use App\Services\Teachers\TeachersSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** Feature 010, slice B: transfers and additional branches. */
class TeacherMovementsTest extends TeachersTestCase
{
    private const URL = '/api/v1/teachers/movements';

    private function ask(array $body): TestResponse
    {
        return $this->postJson(self::URL, $body + ['reason' => 'حاجة العمل في الفرع']);
    }

    private function transfer(Teacher $teacher): TestResponse
    {
        return $this->ask(['type' => 'TRANSFER', 'teacher_id' => $teacher->id, 'to_branch_id' => $this->branchB->id]);
    }

    private function thirdBranch(): Branch
    {
        return Branch::query()->whereNotIn('id', [$this->branchA->id, $this->branchB->id])->first()
            ?? Branch::create(['code' => '93', 'name' => 'فرع ثالث', 'city' => 'طرابلس']);
    }

    /** A teacher of the branch with one weekly lesson and a reserve duty there. */
    private function busyTeacher(?Branch $branch = null): Teacher
    {
        $teacher = $this->teacher($branch);
        $periods = $this->periods($branch);
        $this->lesson($this->assignment($teacher, $this->teachingClass($branch)), 1, $periods[1]);
        ReserveDuty::create([
            'branch_id' => ($branch ?? $this->branchA)->id, 'academic_year_id' => $this->year->id, 'teacher_id' => $teacher->id,
            'weekday' => 2, 'teaching_period_id' => $periods[2]->id, 'started_on' => '2026-09-01',
        ]);

        return $teacher;
    }

    private function open(Teacher $teacher, int $branchId): ?TeacherPosting
    {
        return TeacherPosting::withoutGlobalScopes()->where('teacher_id', $teacher->id)->where('branch_id', $branchId)->where('active_slot', 1)->first();
    }

    private function assertAudited(string $event, int $id): void
    {
        $this->assertDatabaseHas('system_audit_trails', ['event_type' => $event, 'entity_type' => 'teacher_movement', 'entity_id' => (string) $id]);
    }

    private function lessonsOf(Teacher $teacher): int
    {
        return TimetableEntry::withoutGlobalScopes()->where('teacher_id', $teacher->id)->where('active_slot', 1)->count();
    }

    public function test_a_transfer_is_requested_approved_and_accepted_before_anything_changes(): void
    {
        $sender = $this->staff($this->branchA);
        $receiver = $this->staff($this->branchB);
        $hq = $this->hq();
        $teacher = $this->busyTeacher();

        $id = $this->actingAs($sender)->transfer($teacher)->assertCreated()
            ->assertJsonPath('data.number', 'TM-00001')->assertJsonPath('data.status', 'PENDING_CENTRAL')
            ->assertJsonPath('data.open_lessons', 1)->assertJsonPath('data.can.cancel', true)->assertJsonPath('data.can.decide', false)
            ->json('data.id');
        $this->assertAudited('TEACHER_MOVEMENT_REQUESTED', $id);
        $this->transfer($teacher)->assertStatus(409);
        // not yet the receiver's turn
        $this->actingAs($receiver)->postJson(self::URL . "/$id/receive", ['decision' => 'approve'])->assertStatus(409);
        $this->actingAs($receiver)->getJson(self::URL . '?box=todo')->assertOk()->assertJsonPath('data.total', 0);

        $this->actingAs($hq)->getJson(self::URL . '?box=todo')->assertJsonPath('data.items.0.can.decide', true)->assertJsonPath('data.total', 1);
        $this->postJson(self::URL . "/$id/decide", ['decision' => 'approve'])->assertOk()->assertJsonPath('data.status', 'PENDING_RECEIVER');
        $this->postJson(self::URL . "/$id/decide", ['decision' => 'approve'])->assertStatus(409);
        $this->assertAudited('TEACHER_MOVEMENT_DECIDED', $id);
        $this->assertSame((int) $this->branchA->id, (int) $teacher->fresh()->branch_id);
        $this->assertSame(1, $this->lessonsOf($teacher));
        // the requesting branch can no longer withdraw it, and cannot accept it for the other side
        $this->actingAs($sender)->postJson(self::URL . "/$id/cancel", ['reason' => 'عدلنا عن الطلب'])->assertStatus(409);
        $this->postJson(self::URL . "/$id/receive", ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($hq)->postJson(self::URL . "/$id/receive", ['decision' => 'approve'])->assertForbidden();

        $this->actingAs($receiver)->getJson(self::URL . '?box=todo')->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.teacher.full_name', $teacher->full_name)->assertJsonPath('data.items.0.can.receive', true);
        $this->postJson(self::URL . "/$id/receive", ['decision' => 'approve'])->assertOk()
            ->assertJsonPath('data.status', 'COMPLETED')->assertJsonPath('data.effective_on', '2027-02-01');
        $this->postJson(self::URL . "/$id/receive", ['decision' => 'approve'])->assertStatus(409);

        $this->assertAudited('TEACHER_MOVEMENT_COMPLETED', $id);
        $this->assertSame((int) $this->branchB->id, (int) Teacher::withoutGlobalScopes()->find($teacher->id)->branch_id);
        $this->assertNull($this->open($teacher, (int) $this->branchA->id));
        $this->assertTrue($this->open($teacher, (int) $this->branchB->id)->is_primary);
        $this->assertSame(2, TeacherPosting::withoutGlobalScopes()->where('teacher_id', $teacher->id)->count(), 'the old posting is kept');
        $this->assertSame(0, $this->lessonsOf($teacher));
        $this->assertSame(0, TeachingAssignment::withoutGlobalScopes()->where('teacher_id', $teacher->id)->where('active_slot', 1)->count());
        $this->assertSame(0, ReserveDuty::withoutGlobalScopes()->where('teacher_id', $teacher->id)->where('active_slot', 1)->count());
        // history stays visible to both sides
        $this->actingAs($sender)->getJson(self::URL . '?q=' . urlencode($teacher->full_name))->assertJsonPath('data.total', 1);
        $this->getJson(self::URL . '?q=TM-00001&status=COMPLETED&type=TRANSFER')->assertJsonPath('data.total', 1);
        $this->getJson(self::URL . '?box=open')->assertJsonPath('data.total', 0);
    }

    public function test_rejections_and_cancellations_change_nothing(): void
    {
        $sender = $this->staff($this->branchA);
        $receiver = $this->staff($this->branchB);
        $hq = $this->hq();
        $teacher = $this->busyTeacher();

        $first = $this->actingAs($sender)->transfer($teacher)->json('data.id');
        $this->actingAs($hq)->postJson(self::URL . "/$first/decide", ['decision' => 'reject'])->assertStatus(422)->assertJsonValidationErrors('notes');
        $this->postJson(self::URL . "/$first/decide", ['decision' => 'reject', 'notes' => 'لا توجد حاجة'])->assertOk()->assertJsonPath('data.status', 'REJECTED_CENTRAL');

        $second = $this->actingAs($sender)->transfer($teacher)->assertCreated()->assertJsonPath('data.number', 'TM-00002')->json('data.id');
        $this->actingAs($receiver)->postJson(self::URL . "/$second/cancel", ['reason' => 'ليس طلبنا'])->assertForbidden();
        $this->actingAs($sender)->postJson(self::URL . "/$second/cancel", [])->assertStatus(422);
        $this->postJson(self::URL . "/$second/cancel", ['reason' => 'عدلنا عن الطلب'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');
        $this->postJson(self::URL . "/$second/cancel", ['reason' => 'عدلنا عن الطلب'])->assertStatus(409);
        $this->assertAudited('TEACHER_MOVEMENT_CANCELLED', $second);

        $third = $this->transfer($teacher)->json('data.id');
        $this->actingAs($hq)->postJson(self::URL . "/$third/decide", ['decision' => 'approve'])->assertOk();
        $this->actingAs($receiver)->postJson(self::URL . "/$third/receive", ['decision' => 'reject', 'notes' => 'لا يوجد شاغر'])
            ->assertOk()->assertJsonPath('data.status', 'REJECTED_RECEIVER');

        // the general administration may still cancel after its own approval
        $fourth = $this->actingAs($sender)->transfer($teacher)->json('data.id');
        $this->actingAs($hq)->postJson(self::URL . "/$fourth/decide", ['decision' => 'approve'])->assertOk();
        $this->postJson(self::URL . "/$fourth/cancel", ['reason' => 'ألغته الإدارة'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');

        $this->assertSame((int) $this->branchA->id, (int) Teacher::withoutGlobalScopes()->find($teacher->id)->branch_id);
        $this->assertSame(1, $this->lessonsOf($teacher));
        $this->assertSame(4, TeacherMovement::withoutGlobalScopes()->count());
    }

    public function test_an_additional_branch_is_asked_for_by_identity_and_ended_by_either_side(): void
    {
        $home = $this->staff($this->branchA);
        $other = $this->staff($this->branchB);
        $hq = $this->hq();
        $teacher = $this->busyTeacher();
        $identity = $teacher->identity_number;

        $this->actingAs($other)->getJson(self::URL . '/lookup?identity_number=' . $identity)->assertOk()
            ->assertExactJson(['success' => true, 'status' => 'success', 'message' => '', 'data' => ['found' => true, 'already_here' => false, 'open_request' => false]]);
        $this->getJson(self::URL . '/lookup?identity_number=999999999999')->assertJsonPath('data.found', false);
        $this->getJson(self::URL . '/lookup')->assertStatus(422);
        $this->actingAs($home)->getJson(self::URL . '/lookup?identity_number=' . $identity)->assertJsonPath('data.already_here', true);
        $this->actingAs($hq)->getJson(self::URL . '/lookup?identity_number=' . $identity)
            ->assertJsonPath('data.teacher_id', $teacher->id)->assertJsonPath('data.full_name', $teacher->full_name)->assertJsonPath('data.branch_name', $this->branchA->name);

        $this->actingAs($other)->ask(['type' => 'ADDITIONAL', 'teacher_id' => $teacher->id])->assertStatus(422)->assertJsonPath('code', 'teacher_required');
        $this->ask(['type' => 'ADDITIONAL', 'identity_number' => '999999999999'])->assertStatus(422)->assertJsonPath('code', 'teacher_not_found');
        $this->ask(['type' => 'ADDITIONAL', 'identity_number' => $identity, 'to_branch_id' => $this->thirdBranch()->id])->assertForbidden();
        $id = $this->ask(['type' => 'ADDITIONAL', 'identity_number' => $identity])->assertCreated()
            ->assertJsonPath('data.to_branch_id', (int) $this->branchB->id)->assertJsonPath('data.open_lessons', 0)->json('data.id');
        $this->getJson(self::URL . '/lookup?identity_number=' . $identity)->assertJsonPath('data.open_request', true);

        $this->actingAs($hq)->postJson(self::URL . "/$id/decide", ['decision' => 'approve'])->assertOk()->assertJsonPath('data.status', 'COMPLETED');
        $this->assertFalse($this->open($teacher, (int) $this->branchB->id)->is_primary);
        $this->assertSame(1, $this->lessonsOf($teacher), 'an additional posting stops nothing');
        $this->actingAs($other)->ask(['type' => 'ADDITIONAL', 'identity_number' => $identity])->assertStatus(409);
        // the additional branch cannot ask to transfer a teacher it does not own
        $this->ask(['type' => 'TRANSFER', 'teacher_id' => $teacher->id, 'to_branch_id' => $this->thirdBranch()->id])->assertForbidden();

        // a lesson in the additional branch stops when the posting there ends
        $this->lesson($this->assignment($teacher, $this->teachingClass($this->branchB)), 3, $this->periods($this->branchB)[3]);
        $this->actingAs($home)->ask(['type' => 'END_ADDITIONAL', 'teacher_id' => $teacher->id])->assertStatus(422);
        $this->ask(['type' => 'END_ADDITIONAL', 'teacher_id' => $teacher->id, 'from_branch_id' => $this->branchA->id])->assertStatus(409);
        $end = $this->ask(['type' => 'END_ADDITIONAL', 'teacher_id' => $teacher->id, 'from_branch_id' => $this->branchB->id])->assertCreated()
            ->assertJsonPath('data.to_branch_id', (int) $this->branchA->id)->assertJsonPath('data.open_lessons', 1)->json('data.id');
        $this->actingAs($hq)->postJson(self::URL . "/$end/decide", ['decision' => 'approve'])->assertOk()->assertJsonPath('data.status', 'COMPLETED');
        $this->assertNull($this->open($teacher, (int) $this->branchB->id));
        $this->assertNotNull($this->open($teacher, (int) $this->branchA->id));
        $this->assertSame(1, $this->lessonsOf($teacher), 'the lesson of the primary branch stays');

        // the additional branch itself may ask to end it
        app(TeacherPostingService::class)->openAdditional(Teacher::withoutGlobalScopes()->find($teacher->id), (int) $this->branchB->id, null);
        $this->actingAs($other)->ask(['type' => 'END_ADDITIONAL', 'teacher_id' => $teacher->id, 'from_branch_id' => $this->branchB->id])->assertCreated();
    }

    public function test_the_general_administration_completes_at_once(): void
    {
        $hq = $this->hq();
        $teacher = $this->busyTeacher();
        TeachersSettings::save(16, false, (int) $hq->id); // the closed window does not stop the administration

        $id = $this->actingAs($hq)->ask(['type' => 'ADDITIONAL', 'teacher_id' => $teacher->id, 'to_branch_id' => $this->branchB->id])
            ->assertCreated()->assertJsonPath('data.status', 'COMPLETED')->assertJsonPath('data.is_direct', true)->json('data.id');
        $this->assertAudited('TEACHER_MOVEMENT_COMPLETED', $id);
        $this->ask(['type' => 'ADDITIONAL', 'teacher_id' => $teacher->id, 'to_branch_id' => $this->branchB->id])->assertStatus(409);

        // a transfer to the additional branch ends that posting and opens a primary one; its lessons go on
        $there = $this->lesson($this->assignment($teacher, $this->teachingClass($this->branchB)), 3, $this->periods($this->branchB)[3]);
        TeacherPosting::query()->where('teacher_id', $teacher->id)->where('is_primary', true)->update(['job_title' => 'SUPERVISOR', 'contract_type' => 'CONTRACT']);
        $this->transfer($teacher)->assertCreated()->assertJsonPath('data.status', 'COMPLETED');
        $this->transfer($teacher)->assertStatus(409);
        $this->assertTrue($this->open($teacher, (int) $this->branchB->id)->is_primary);
        $this->assertNull($this->open($teacher, (int) $this->branchA->id));
        $this->assertSame(3, TeacherPosting::withoutGlobalScopes()->where('teacher_id', $teacher->id)->count(), 'the additional period stays in the history');
        $this->assertSame(['SUPERVISOR', 'CONTRACT'], array_values($this->open($teacher, (int) $this->branchB->id)->only(['job_title', 'contract_type'])));
        $this->assertSame(1, $this->lessonsOf($teacher));
        $this->assertSame(1, $there->fresh()->active_slot);

        $this->ask(['type' => 'ADDITIONAL', 'identity_number' => $teacher->identity_number, 'to_branch_id' => $this->branchA->id])->assertCreated();
        $this->ask(['type' => 'END_ADDITIONAL', 'teacher_id' => $teacher->id, 'from_branch_id' => $this->branchA->id])->assertCreated();
        $this->ask(['type' => 'END_ADDITIONAL', 'teacher_id' => $teacher->id, 'from_branch_id' => $this->branchA->id])->assertStatus(409);
        $this->ask(['type' => 'TRANSFER', 'teacher_id' => $teacher->id])->assertStatus(422)->assertJsonPath('code', 'branch_required');
    }

    public function test_asking_for_an_additional_teacher_does_not_tell_who_he_is_before_approval(): void
    {
        $other = $this->staff($this->branchB);
        $hq = $this->hq();
        $teacher = $this->teacher($this->branchA, ['specialization' => 'تخصص نادر']);
        $hidden = fn (string $at) => [$at . '.full_name' => 'معلم من فرع آخر', $at . '.file_number' => ''];
        $search = fn (string $q) => $this->getJson(self::URL . '?q=' . urlencode($q))->assertOk()->json('data.total');
        $secrets = function (string $body) use ($teacher) {
            foreach ([$teacher->full_name, $teacher->file_number, $teacher->specialization] as $secret) {
                $this->assertStringNotContainsString($secret, $body);
            }
        };

        $created = $this->actingAs($other)->ask(['type' => 'ADDITIONAL', 'identity_number' => $teacher->identity_number])->assertCreated();
        foreach ($hidden('data.teacher') as $path => $value) {
            $created->assertJsonPath($path, $value);
        }
        $id = $created->json('data.id');
        $this->getJson(self::URL)->assertJsonPath('data.items.0.teacher.full_name', 'معلم من فرع آخر');
        $this->assertSame(0, $search($teacher->full_name));
        $this->assertSame(0, $search($teacher->file_number));
        $this->assertSame(1, $search('TM-00001'));
        $secrets($this->get("/teachers/movements/$id/print")->assertOk()->getContent());

        $this->postJson(self::URL . "/$id/cancel", ['reason' => 'عدلنا عن الطلب'])->assertOk()->assertJsonPath('data.teacher.full_name', 'معلم من فرع آخر');
        $secrets($this->get("/teachers/movements/$id/print")->assertOk()->getContent());
        $this->actingAs($hq)->getJson(self::URL)->assertJsonPath('data.items.0.teacher.full_name', $teacher->full_name);

        $second = $this->actingAs($other)->ask(['type' => 'ADDITIONAL', 'identity_number' => $teacher->identity_number])->json('data.id');
        $this->actingAs($hq)->postJson(self::URL . "/$second/decide", ['decision' => 'approve'])->assertOk();
        $this->actingAs($other)->getJson(self::URL . '?status=COMPLETED')->assertJsonPath('data.items.0.teacher.full_name', $teacher->full_name);
        $this->assertSame(1, $this->getJson(self::URL . '?status=COMPLETED&q=' . urlencode($teacher->full_name))->json('data.total'));
    }

    public function test_the_list_narrows_to_a_branch_on_either_side(): void
    {
        $teacher = $this->teacher();
        $third = $this->thirdBranch();
        $this->actingAs($this->hq());
        $this->transfer($teacher)->assertCreated();

        $this->getJson(self::URL . '?branch_id=' . $this->branchA->id)->assertJsonPath('data.total', 1);
        $this->getJson(self::URL . '?branch_id=' . $this->branchB->id)->assertJsonPath('data.total', 1);
        $this->getJson(self::URL . '?branch_id=' . $third->id)->assertJsonPath('data.total', 0);
        $this->get('/teachers/movements?box=open&branch_id=' . $third->id)->assertOk();
    }

    public function test_refusals_of_a_request(): void
    {
        $staff = $this->staff($this->branchA);
        $teacher = $this->teacher();
        $ended = $this->teacher($this->branchA, ['status' => Teacher::ENDED]);
        $this->actingAs($staff);

        $this->ask([])->assertStatus(422)->assertJsonValidationErrors('type');
        $this->postJson(self::URL, ['type' => 'TRANSFER', 'teacher_id' => $teacher->id, 'to_branch_id' => $this->branchB->id, 'reason' => 'لا'])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->ask(['type' => 'TRANSFER', 'teacher_id' => $teacher->id, 'to_branch_id' => 999999])->assertStatus(422)->assertJsonValidationErrors('to_branch_id');
        $this->transfer($ended)->assertStatus(422)->assertJsonPath('code', 'service_ended');
        $this->ask(['type' => 'TRANSFER', 'teacher_id' => $teacher->id, 'to_branch_id' => $this->branchA->id])->assertStatus(409);
        TeachersSettings::save(16, false, (int) $staff->id);
        $this->transfer($teacher)->assertStatus(422)->assertJsonPath('code', 'window_closed');
        $this->assertSame(0, TeacherMovement::withoutGlobalScopes()->count());
        $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'like', 'TEACHER_MOVEMENT%')->count());
    }

    public function test_permissions_and_a_third_branch(): void
    {
        $teacher = $this->teacher();
        $id = $this->actingAs($this->staff())->transfer($teacher)->json('data.id');

        $this->actingAs($this->userWith(['teachers.view'], $this->branchA));
        $this->getJson(self::URL)->assertForbidden();
        $this->getJson(self::URL . '/lookup?identity_number=1')->assertForbidden();
        $this->transfer($teacher)->assertForbidden();
        $this->postJson(self::URL . "/$id/decide", ['decision' => 'approve'])->assertForbidden();
        $this->postJson(self::URL . "/$id/receive", ['decision' => 'approve'])->assertForbidden();
        $this->postJson(self::URL . "/$id/cancel", ['reason' => 'لا صلاحية'])->assertForbidden();
        $this->get('/teachers/movements')->assertForbidden();
        $this->get("/teachers/movements/$id/print")->assertForbidden();
        // a branch never decides, even if granted the code; a central user without it never requests
        $this->actingAs($this->userWith(['teachers.transfers.decide'], $this->branchA))->postJson(self::URL . "/$id/decide", ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->userWith(['teachers.transfers.request']))->transfer($teacher)->assertForbidden();

        $third = $this->staff($this->thirdBranch());
        $this->actingAs($third)->getJson(self::URL)->assertOk()->assertJsonPath('data.total', 0);
        $this->transfer($teacher)->assertNotFound();
        $this->ask(['type' => 'END_ADDITIONAL', 'teacher_id' => $teacher->id, 'from_branch_id' => $this->branchB->id])->assertNotFound();
        $this->postJson(self::URL . "/$id/receive", ['decision' => 'approve'])->assertNotFound();
        $this->postJson(self::URL . "/$id/cancel", ['reason' => 'ليس لنا'])->assertNotFound();
        $this->get("/teachers/movements/$id/print")->assertNotFound();
    }

    public function test_the_pages_render(): void
    {
        $teacher = $this->busyTeacher();
        $staff = $this->staff();
        $this->actingAs($staff);
        $id = $this->transfer($teacher)->json('data.id');

        $this->get('/teachers/movements?teacher_id=' . $teacher->id . '&type=TRANSFER')->assertOk()->assertSee('النقل والتكليف الإضافي')->assertSee('طلب جديد');
        $this->get("/teachers/movements/$id/print")->assertOk()->assertSee('<span dir="ltr">TM-00001</span>', false)->assertSee('رقم الطلب')->assertSee($teacher->full_name)->assertSee('لم يصدر قرار بعد.');
        $this->actingAs($this->staff($this->branchB))->get("/teachers/movements/$id/print")->assertOk();
        $this->actingAs($this->hq())->get('/teachers/movements?box=todo')->assertOk();
        $this->postJson(self::URL . "/$id/decide", ['decision' => 'approve', 'notes' => 'موافق'])->assertOk();
        $this->get("/teachers/movements/$id/print")->assertOk()->assertSee('اعتماد')->assertSee('موافق');
    }
}
