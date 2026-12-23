<?php

namespace Tests\Feature\Teachers;

use App\Models\AcademicYear;
use App\Models\Teachers\ReserveDuty;
use App\Models\Teachers\Teacher;
use App\Models\Teachers\TeacherAttendance;
use App\Models\Teachers\TeacherDocument;
use App\Models\Teachers\TeacherNote;
use App\Models\Teachers\TeacherPosting;
use App\Models\Teachers\TeacherQualification;
use App\Models\Teachers\TimetableEntry;
use App\Services\Teachers\TeacherPostingService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Slice A of feature 010: the teacher's file. */
class TeacherFilesTest extends TeachersTestCase
{
    private const URL = '/api/v1/teachers';

    private function payload(array $extra = []): array
    {
        return $extra + [
            'full_name' => '  سالم   علي ', 'gender' => 'MALE', 'nationality' => 'ليبي', 'identity_number' => '١١٩٨٠٠٠٠ ٠٠٠١', 'phone' => '091-234 5678',
            'birth_date' => '1980-01-01', 'job_title' => 'TEACHER', 'contract_type' => 'APPOINTED',
        ];
    }

    private function version(Teacher $teacher): string
    {
        return Teacher::withoutGlobalScopes()->findOrFail($teacher->id)->updated_at->format('Y-m-d H:i:s');
    }

    private function audited(string $event, int $teacherId): void
    {
        $this->assertDatabaseHas('system_audit_trails', ['event_type' => $event, 'entity_type' => 'teacher', 'entity_id' => (string) $teacherId]);
    }

    public function test_create_normalises_numbers_opens_the_primary_posting_and_is_audited(): void
    {
        $response = $this->actingAs($this->staff())->postJson(self::URL, $this->payload(['branch_id' => $this->branchB->id]))->assertCreated();
        $teacher = Teacher::query()->findOrFail($response->json('data.id'));

        $this->assertSame('T-00001', $teacher->file_number);
        $this->assertSame('سالم علي', $teacher->full_name);
        $this->assertSame('119800000001', $teacher->identity_number);
        $this->assertSame('0912345678', $teacher->phone);
        $this->assertSame((int) $this->branchA->id, (int) $teacher->branch_id, 'a branch user cannot choose another branch');
        $this->assertSame(1, TeacherPosting::query()->where('teacher_id', $teacher->id)->where('primary_slot', 1)->count());
        $this->audited('TEACHER_CREATED', $teacher->id);
        $this->actingAs($this->hq())->postJson(self::URL, $this->payload(['identity_number' => '119800000002']))->assertStatus(422)->assertJson(['code' => 'branch_required']);
    }

    public function test_bad_input_and_a_second_file_are_refused_without_naming_another_branchs_teacher(): void
    {
        $other = $this->teacher($this->branchB, ['identity_number' => '119800000009', 'full_name' => 'اسم في فرع آخر']);
        $staff = $this->staff();

        $this->actingAs($staff)->postJson(self::URL, [])->assertStatus(422)->assertJsonValidationErrors(['full_name', 'gender', 'identity_number', 'phone', 'job_title', 'contract_type']);
        $this->actingAs($staff)->postJson(self::URL, $this->payload(['identity_number' => '319800000001']))->assertStatus(422)->assertJsonPath('errors.identity_number.0', 'الرقم الوطني 12 رقماً يبدأ بـ 1 أو 2.');
        $this->actingAs($staff)->postJson(self::URL, $this->payload(['nationality' => 'مصري', 'identity_number' => 'a12']))->assertStatus(422);
        $refused = $this->actingAs($staff)->postJson(self::URL, $this->payload(['identity_number' => '119800000009']))->assertStatus(422)->assertJson(['code' => 'duplicate_identity']);
        $this->assertStringNotContainsString($other->full_name, $refused->getContent());

        $check = $this->actingAs($staff)->getJson(self::URL . '/identity-check?nationality=ليبي&identity_number=119800000009&except=' . $other->id)->assertOk();
        $check->assertJsonPath('data.exists', true)->assertJsonPath('data.in_my_branch', false)->assertJsonPath('data.teacher_id', null)->assertJsonPath('data.full_name', null);
        $this->actingAs($this->hq())->getJson(self::URL . '/identity-check?identity_number=119800000009')->assertJsonPath('data.teacher_id', $other->id);
        $this->actingAs($staff)->getJson(self::URL . '/identity-check?nationality=مصري&identity_number=ab%20123456')
            ->assertJsonPath('data.normalized', 'AB123456')->assertJsonPath('data.valid', true)->assertJsonPath('data.exists', false);
    }

    public function test_the_list_filters_pages_and_hides_private_columns_without_the_view_permission(): void
    {
        $mine = $this->teacher($this->branchA, ['full_name' => 'أحمد منصور', 'job_title' => 'SUPERVISOR', 'contract_type' => 'CONTRACT']);
        $shared = $this->teacher($this->branchB, ['full_name' => 'بشير عمر']);
        $this->teacher($this->branchB);
        $this->teacher($this->branchA, ['status' => Teacher::ENDED, 'full_name' => 'منتهي الخدمة']);
        app(TeacherPostingService::class)->openAdditional($shared, (int) $this->branchA->id, null);
        $staff = $this->staff();

        $list = $this->actingAs($staff)->getJson(self::URL)->assertOk()->assertJsonPath('data.total', 2);
        $this->assertSame([$mine->id, $shared->id], array_column($list->json('data.items'), 'id'));
        $list->assertJsonPath('data.items.0.identity_number', $mine->identity_number)->assertJsonPath('data.items.1.is_primary_here', false)
            ->assertJsonPath('data.items.1.can_edit', false)->assertJsonPath('data.items.1.additional_branches', [$this->branchA->name]);
        $this->actingAs($staff)->getJson(self::URL . '?job_title=SUPERVISOR&contract_type=CONTRACT&gender=MALE&verified=0&q=منصور')->assertJsonPath('data.total', 1);
        $this->actingAs($staff)->getJson(self::URL . '?status=ENDED')->assertJsonPath('data.total', 1);
        $this->actingAs($staff)->getJson(self::URL . '?per_page=1&page=2')->assertJsonPath('data.pages', 2)->assertJsonPath('data.items.0.id', $shared->id);
        $this->actingAs($this->hq())->getJson(self::URL)->assertJsonPath('data.total', 3);

        $timetabler = $this->userWith(['teachers.timetable.manage'], $this->branchA);
        $this->assertArrayNotHasKey('phone', $this->actingAs($timetabler)->getJson(self::URL)->assertOk()->json('data.items.0'));
        $this->assertArrayNotHasKey('identity_number', $this->actingAs($timetabler)->getJson(self::URL)->json('data.items.0'));
        $pick = $this->actingAs($timetabler)->getJson(self::URL . '?mode=pick&branch_id=' . $this->branchB->id)->assertOk();
        $this->assertSame([$mine->id, $shared->id], array_column($pick->json('data.items'), 'id'));
    }

    public function test_update_needs_a_reason_and_a_core_change_unverifies_the_file(): void
    {
        $teacher = $this->teacher();
        $teacher->update(['is_verified' => true]);
        $staff = $this->staff();
        $body = $this->payload(['full_name' => $teacher->full_name, 'identity_number' => $teacher->identity_number, 'birth_date' => '1985-03-10', 'job_title' => 'DEPUTY', 'updated_at' => $this->version($teacher)]);

        $this->actingAs($staff)->putJson(self::URL . "/{$teacher->id}", $body)->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->actingAs($staff)->putJson(self::URL . "/{$teacher->id}", $body + ['reason' => 'تصحيح المسمى'])->assertOk();
        $this->assertTrue($teacher->fresh()->is_verified, 'a job title is not core data');
        $this->assertSame('DEPUTY', TeacherPosting::query()->where('teacher_id', $teacher->id)->value('job_title'));

        $this->actingAs($staff)->putJson(self::URL . "/{$teacher->id}", ['full_name' => 'اسم مصحح'] + $body + ['reason' => 'تصحيح الاسم'])->assertOk();
        $this->assertFalse($teacher->fresh()->is_verified);
        $this->audited('TEACHER_UPDATED', $teacher->id);

        $log = $this->actingAs($staff)->getJson(self::URL . "/{$teacher->id}/log")->assertOk()->assertJsonPath('data.items.0.reason', 'تصحيح الاسم');
        $this->assertContains('الاسم الكامل', array_column($log->json('data.items.0.changes'), 'label'));

        $second = $this->teacher();
        $this->actingAs($staff)->putJson(self::URL . "/{$teacher->id}", ['identity_number' => $second->identity_number] + $body + ['reason' => 'تصحيح الهوية'])
            ->assertStatus(422)->assertJson(['code' => 'duplicate_identity']);
    }

    public function test_an_additional_branch_reads_the_file_and_changes_nothing(): void
    {
        $teacher = $this->teacher($this->branchB);
        app(TeacherPostingService::class)->openAdditional($teacher, (int) $this->branchA->id, null);
        $staff = $this->staff();
        $url = self::URL . "/{$teacher->id}";

        $this->actingAs($staff)->getJson($url)->assertOk()->assertJsonPath('data.can.edit', false)->assertJsonPath('data.can.notes', false);
        $this->actingAs($staff)->putJson($url, $this->payload(['identity_number' => $teacher->identity_number, 'reason' => 'محاولة تعديل', 'updated_at' => $this->version($teacher)]))->assertForbidden();
        $this->actingAs($staff)->postJson("{$url}/notes", ['kind' => 'GENERAL', 'body' => 'ملاحظة'])->assertForbidden();
        $this->actingAs($staff)->postJson("{$url}/qualifications", ['kind' => 'COURSE', 'title' => 'دورة'])->assertForbidden();
        $this->actingAs($staff)->get("/teachers/{$teacher->id}/edit")->assertForbidden();
    }

    public function test_every_route_of_a_foreign_file_is_404(): void
    {
        $teacher = $this->teacher($this->branchB);
        $probe = $this->userWith(['teachers.view', 'teachers.manage', 'teachers.verify', 'teachers.archive', 'teachers.notes'], $this->branchA);
        $url = self::URL . "/{$teacher->id}";
        $this->actingAs($probe);

        foreach ([
            ['GET', ''], ['PUT', ''], ['POST', '/verify'], ['POST', '/end-service'], ['POST', '/reinstate'], ['GET', '/log'],
            ['POST', '/qualifications'], ['PUT', '/qualifications/1'], ['POST', '/qualifications/1/cancel'], ['POST', '/documents'],
            ['GET', '/documents/1'], ['POST', '/notes'], ['POST', '/notes/1/cancel'],
        ] as [$method, $path]) {
            $this->json($method, $url . $path)->assertNotFound();
        }
        foreach (['', '/edit', '/print'] as $page) {
            $this->get("/teachers/{$teacher->id}{$page}")->assertNotFound();
        }
    }

    public function test_the_permissions_of_each_action(): void
    {
        $teacher = $this->teacher();
        $url = self::URL . "/{$teacher->id}";
        $this->actingAs($this->userWith(['teachers.view'], $this->branchA));
        foreach ([['POST', self::URL], ['PUT', $url], ['POST', "{$url}/verify"], ['POST', "{$url}/end-service"], ['POST', "{$url}/reinstate"],
            ['POST', "{$url}/qualifications"], ['POST', "{$url}/documents"], ['POST', "{$url}/notes"], ['GET', self::URL . '/identity-check']] as [$method, $path]) {
            $this->json($method, $path)->assertForbidden();
        }
        $this->getJson($url)->assertOk()->assertJsonPath('data.notes', null);
        $this->actingAs($this->userWithRole('branch_registrar', $this->branchA))->getJson($url)->assertForbidden();
        $this->actingAs($this->userWithRole('branch_registrar', $this->branchA))->getJson(self::URL)->assertForbidden();
    }

    public function test_verify_end_service_and_reinstate(): void
    {
        $teacher = $this->teacher();
        $lesson = $this->lesson($this->assignment($teacher, $this->teachingClass()), 1, $this->periods()[1]);
        $hq = $this->hq();
        $url = self::URL . "/{$teacher->id}";

        $this->actingAs($hq)->postJson("{$url}/verify")->assertOk();
        $this->actingAs($hq)->postJson("{$url}/verify")->assertStatus(409);
        $this->audited('TEACHER_VERIFIED', $teacher->id);
        $this->actingAs($hq)->getJson($url)->assertJsonPath('data.open_lessons', 1)->assertJsonPath('data.timetable_count', 1)
            ->assertJsonPath('data.can.end', true)->assertJsonPath('data.teacher.effective_quota', 16)->assertJsonPath('data.assignments.0.scheduled', 1);

        $end = ['end_reason' => 'RESIGNATION', 'ended_on' => '2027-01-31', 'reason' => 'قدم استقالته'];
        $this->actingAs($hq)->postJson("{$url}/end-service", ['ended_on' => '2027-02-02'] + $end)->assertStatus(422)->assertJsonValidationErrors('ended_on');
        $this->actingAs($hq)->postJson("{$url}/end-service", ['reason' => ''] + $end)->assertStatus(422)->assertJsonValidationErrors('reason');
        DB::table('teacher_movements')->insert([
            'movement_number' => 'TM-1', 'teacher_id' => $teacher->id, 'type' => 'TRANSFER', 'from_branch_id' => $this->branchA->id,
            'to_branch_id' => $this->branchB->id, 'reason' => 'اختبار', 'status' => 'PENDING_CENTRAL', 'requested_by' => $hq->id, 'active_slot' => 1,
        ]);
        $this->actingAs($hq)->postJson("{$url}/end-service", $end)->assertStatus(422)->assertJson(['code' => 'movement_open']);
        DB::table('teacher_movements')->update(['active_slot' => null, 'status' => 'CANCELLED']);
        $this->actingAs($hq)->postJson("{$url}/reinstate", ['branch_id' => $this->branchA->id, 'job_title' => 'TEACHER', 'contract_type' => 'CONTRACT', 'start_date' => '2027-02-01', 'reason' => 'عاد للعمل'])->assertStatus(409);

        $this->actingAs($hq)->postJson("{$url}/end-service", $end)->assertOk();
        $this->assertSame(Teacher::ENDED, $teacher->fresh()->status);
        $this->assertNull($lesson->fresh()->active_slot);
        $this->assertSame(0, TeacherPosting::query()->where('teacher_id', $teacher->id)->where('active_slot', 1)->count());
        $this->audited('TEACHER_SERVICE_ENDED', $teacher->id);
        $this->actingAs($hq)->postJson("{$url}/end-service", $end)->assertStatus(409);
        $this->actingAs($hq)->getJson(self::URL . '?status=ENDED&job_title=TEACHER')->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.job_title', 'TEACHER');
        $this->actingAs($this->staff())->putJson($url, $this->payload(['identity_number' => $teacher->identity_number, 'reason' => 'بعد الإنهاء', 'updated_at' => $this->version($teacher)]))->assertStatus(422)->assertJson(['code' => 'service_ended']);

        $back = ['branch_id' => $this->branchB->id, 'job_title' => 'TEACHER', 'contract_type' => 'CONTRACT', 'start_date' => '2027-02-01', 'reason' => 'عاد للعمل'];
        $this->actingAs($hq)->postJson("{$url}/reinstate", ['start_date' => '2027-01-01'] + $back)->assertStatus(422);
        $this->actingAs($hq)->postJson("{$url}/reinstate", $back)->assertOk();
        $this->assertSame((int) $this->branchB->id, (int) $teacher->fresh()->branch_id);
        $this->assertTrue($teacher->fresh()->isActive());
        $this->audited('TEACHER_REINSTATED', $teacher->id);
        $this->assertSame(1, TimetableEntry::query()->count());
    }

    public function test_qualifications_and_notes_are_cancelled_not_deleted(): void
    {
        $teacher = $this->teacher();
        $staff = $this->staff();
        $url = self::URL . "/{$teacher->id}";

        $this->actingAs($staff)->postJson("{$url}/qualifications", ['kind' => 'DEGREE', 'title' => 'ليسانس'])->assertStatus(422)->assertJsonValidationErrors('degree_level');
        $id = $this->actingAs($staff)->postJson("{$url}/qualifications", ['kind' => 'DEGREE', 'degree_level' => 'BACHELOR', 'title' => 'ليسانس', 'year' => 2005])->assertCreated()->json('data.id');
        $this->actingAs($staff)->putJson("{$url}/qualifications/{$id}", ['kind' => 'DEGREE', 'degree_level' => 'MASTER', 'title' => 'ماجستير'])->assertOk();
        $this->assertSame('MASTER', TeacherQualification::query()->find($id)->degree_level);
        $this->actingAs($staff)->postJson("{$url}/qualifications/{$id}/cancel", [])->assertStatus(422);
        $this->actingAs($staff)->postJson("{$url}/qualifications/{$id}/cancel", ['reason' => 'أدخل خطأ'])->assertOk();
        $this->actingAs($staff)->postJson("{$url}/qualifications/{$id}/cancel", ['reason' => 'أدخل خطأ'])->assertStatus(409);
        $this->actingAs($staff)->putJson("{$url}/qualifications/{$id}", ['kind' => 'DEGREE', 'degree_level' => 'MASTER', 'title' => 'ماجستير'])->assertStatus(409);
        $this->assertSame(1, TeacherQualification::query()->count());

        $note = $this->actingAs($staff)->postJson("{$url}/notes", ['kind' => 'NEGATIVE', 'body' => 'نص سري'])->assertCreated()->json('data.id');
        $this->actingAs($staff)->postJson("{$url}/notes/{$note}/cancel", ['reason' => 'خطأ'])->assertStatus(422);
        $this->actingAs($staff)->postJson("{$url}/notes/{$note}/cancel", ['reason' => 'كتبت خطأ'])->assertOk();
        $this->actingAs($staff)->postJson("{$url}/notes/{$note}/cancel", ['reason' => 'كتبت خطأ'])->assertStatus(409);
        $this->assertNotNull(TeacherNote::query()->find($note)->cancelled_at);
        $this->audited('TEACHER_NOTE_ADDED', $teacher->id);
        $this->audited('TEACHER_NOTE_CANCELLED', $teacher->id);
        $this->actingAs($staff)->getJson($url)->assertJsonPath('data.notes.0.body', 'نص سري')->assertJsonPath('data.qualifications.0.cancelled_by', $staff->name);

        $viewer = $this->userWith(['teachers.view'], $this->branchA);
        $log = $this->actingAs($viewer)->getJson("{$url}/log")->assertOk()->getContent();
        $this->assertStringNotContainsString('كتبت خطأ', $log);

        // an item of another teacher is not reachable through this one
        $second = $this->teacher();
        $this->actingAs($staff)->postJson(self::URL . "/{$second->id}/notes/{$note}/cancel", ['reason' => 'ملاحظة غيره'])->assertNotFound();
    }

    public function test_documents_are_encrypted_streamed_and_the_read_is_audited(): void
    {
        Storage::fake('local');
        $teacher = $this->teacher();
        $staff = $this->staff();
        $url = self::URL . "/{$teacher->id}/documents";
        $send = fn (UploadedFile $file) => $this->actingAs($staff)->post($url, ['file' => $file, 'doc_type' => 'CV'], ['Accept' => 'application/json']);

        $send(UploadedFile::fake()->createWithContent('cv.pdf', 'not a pdf'))->assertStatus(422)->assertJson(['code' => 'file_refused']);
        $id = $send(UploadedFile::fake()->createWithContent('cv.pdf', "%PDF-1.4\nhello"))->assertCreated()->json('data.id');
        $path = TeacherDocument::query()->find($id)->vault_path;
        $this->assertStringContainsString("secure_vault/teachers/documents/branch_{$this->branchA->id}/", $path);
        $this->assertStringNotContainsString('hello', Storage::disk('local')->get($path));
        $this->audited('TEACHER_DOCUMENT_ADDED', $teacher->id);

        $read = $this->actingAs($staff)->get("{$url}/{$id}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame("%PDF-1.4\nhello", $read->getContent());
        $this->assertStringContainsString('no-store', $read->headers->get('Cache-Control'));
        $this->assertDatabaseHas('system_audit_trails', ['event_type' => 'SECURE_FILE_ACCESSED', 'entity_type' => 'teacher_document', 'entity_id' => (string) $id]);
        $this->actingAs($staff)->get(self::URL . '/' . $this->teacher()->id . "/documents/{$id}")->assertNotFound();
    }

    public function test_export_is_filtered_audited_and_keeps_text_as_text(): void
    {
        $this->teacher($this->branchA, ['full_name' => '=HYPERLINK("x")']);
        $this->teacher($this->branchB, ['full_name' => 'معلم الفرع الآخر']);

        $response = $this->actingAs($this->staff())->get(self::URL . '/export')->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($file, $response->getContent());
        $rows = \Shuchkin\SimpleXLSX::parse($file)->rows();
        unlink($file);

        $this->assertCount(2, $rows);
        $this->assertSame('=HYPERLINK("x")', $rows[1][1]);
        $this->assertDatabaseHas('system_audit_trails', ['event_type' => 'TEACHERS_LIST_EXPORTED']);
    }

    public function test_a_backdated_end_of_service_closes_everything_on_that_date(): void
    {
        $teacher = $this->teacher();
        $periods = $this->periods();
        $assignment = $this->assignment($teacher, $this->teachingClass());
        $lesson = $this->lesson($assignment, 1, $periods[1]);
        // changed after the service ended but before anyone recorded it
        $changed = $this->lesson($assignment, 2, $periods[2]);
        $changed->update(['active_slot' => null, 'valid_to' => '2027-01-28']);
        $reserve = ReserveDuty::create([
            'branch_id' => $this->branchA->id, 'academic_year_id' => $this->year->id, 'teacher_id' => $teacher->id,
            'weekday' => 3, 'teaching_period_id' => $periods[3]->id, 'started_on' => '2027-01-25',
        ]);
        $hq = $this->hq();
        $url = self::URL . "/{$teacher->id}/end-service";
        $end = ['end_reason' => 'RESIGNATION', 'ended_on' => '2027-01-20', 'reason' => 'قدم استقالته'];

        $present = TeacherAttendance::create([
            'branch_id' => $this->branchA->id, 'academic_year_id' => $this->year->id, 'teacher_id' => $teacher->id,
            'record_date' => '2027-01-21', 'status' => 'PRESENT', 'recorded_by' => $hq->id,
        ]);
        $this->actingAs($hq)->postJson($url, $end)->assertStatus(422)->assertJsonPath('code', 'work_after_end');
        $this->assertTrue($teacher->fresh()->isActive());
        $this->assertSame(1, $lesson->fresh()->active_slot);
        $present->update(['status' => 'ABSENT']);

        $this->actingAs($hq)->postJson($url, $end)->assertOk();
        $this->assertSame('2027-01-20', TeacherPosting::query()->where('teacher_id', $teacher->id)->sole()->end_date->toDateString());
        $this->assertSame('2027-01-20', $lesson->fresh()->valid_to->toDateString());
        $this->assertSame('2027-01-20', $changed->fresh()->valid_to->toDateString());
        $this->assertSame('2027-01-20', $assignment->fresh()->ended_on->toDateString());
        $this->assertSame('2027-01-25', $reserve->fresh()->ended_on->toDateString(), 'never before its own start');
    }

    public function test_lessons_of_a_locked_year_are_neither_counted_nor_rewritten(): void
    {
        $teacher = $this->teacher();
        $periods = $this->periods();
        $past = AcademicYear::query()->create(['code' => '1999-2000', 'name' => '1999-2000', 'start_date' => '2025-09-01', 'end_date' => '2026-06-30', 'is_current' => false]);
        $past->forceFill(['is_locked' => true])->save();
        $old = $this->lesson($this->assignment($teacher, $this->teachingClass(null, ['academic_year_id' => $past->id])), 1, $periods[1]);
        $this->lesson($this->assignment($teacher, $this->teachingClass()), 1, $periods[1]);
        $hq = $this->hq();

        $this->actingAs($hq)->getJson(self::URL . "/{$teacher->id}")->assertJsonPath('data.open_lessons', 1);
        $this->postJson(self::URL . "/{$teacher->id}/end-service", ['end_reason' => 'RESIGNATION', 'ended_on' => '2027-01-31', 'reason' => 'قدم استقالته'])->assertOk();
        $this->assertSame(1, $old->fresh()->active_slot);
        $this->assertNull($old->fresh()->valid_to);
    }

    public function test_a_corrected_start_of_work_moves_the_only_posting_with_it(): void
    {
        $teacher = $this->teacher();
        $staff = $this->staff();
        $body = fn (string $start) => $this->payload([
            'identity_number' => $teacher->identity_number, 'service_start_date' => $start, 'reason' => 'تصحيح التاريخ', 'updated_at' => $this->version($teacher),
        ]);
        $start = fn () => TeacherPosting::query()->where('teacher_id', $teacher->id)->where('primary_slot', 1)->sole()->start_date->toDateString();

        $this->actingAs($staff)->putJson(self::URL . "/{$teacher->id}", $body('2016-09-01'))->assertOk();
        $this->assertSame('2016-09-01', $start());

        // an additional branch changes nothing about that
        $postings = app(TeacherPostingService::class);
        $postings->openAdditional($teacher, (int) $this->branchB->id, null);
        $this->actingAs($staff)->putJson(self::URL . "/{$teacher->id}", $body('2017-09-01'))->assertOk();
        $this->assertSame('2017-09-01', $start());

        // after a second primary posting (transfer or return to work) the dates are facts of their own
        $postings->endAll($teacher, 'اختبار', $staff);
        $postings->openPrimary($teacher, (int) $this->branchA->id, 'TEACHER', 'APPOINTED', '2027-02-01', null);
        $this->actingAs($staff)->putJson(self::URL . "/{$teacher->id}", $body('2018-09-01'))->assertOk();
        $this->assertSame('2027-02-01', $start());
    }

    public function test_an_older_copy_of_the_file_cannot_overwrite_a_newer_one(): void
    {
        $teacher = $this->teacher();
        $staff = $this->staff();
        $url = self::URL . "/{$teacher->id}";
        $seen = $this->actingAs($staff)->getJson($url)->json('data.teacher.updated_at');
        $this->assertSame('2027-02-01 09:00:00', $seen);
        $body = $this->payload(['identity_number' => $teacher->identity_number, 'reason' => 'تعديل المسمى', 'updated_at' => $seen]);

        $this->putJson($url, ['updated_at' => ''] + $body)->assertStatus(422)->assertJsonValidationErrors('updated_at');
        Carbon::setTestNow('2027-02-01 09:05:00');
        // a change of the posting alone also makes the other copy old
        $this->putJson($url, ['job_title' => 'DEPUTY'] + $body)->assertOk();
        $this->putJson($url, $body)->assertStatus(409)->assertJsonPath('code', 'state_conflict')
            ->assertJsonPath('message', 'عُدّل الملف من مستخدم آخر. حدّث الصفحة ثم أعد التعديل.');
        $this->assertSame('DEPUTY', TeacherPosting::query()->where('teacher_id', $teacher->id)->value('job_title'));
    }

    public function test_the_holder_of_a_number_whose_service_ended_is_reinstated_not_assigned(): void
    {
        $gone = $this->teacher($this->branchB, ['status' => Teacher::ENDED, 'full_name' => 'اسم في فرع آخر']);

        $refused = $this->actingAs($this->staff())->postJson(self::URL, $this->payload(['identity_number' => $gone->identity_number]))
            ->assertStatus(422)->assertJsonPath('code', 'duplicate_identity');
        $this->assertStringContainsString('لإعادته إلى العمل', $refused->json('message'));
        $this->assertStringNotContainsString($gone->full_name, $refused->getContent());
    }

    public function test_the_printed_file_shows_the_end_of_service_and_names_the_year(): void
    {
        $teacher = $this->teacher();
        $this->assignment($teacher, $this->teachingClass());
        $this->actingAs($this->hq());

        $this->get("/teachers/{$teacher->id}/print")->assertOk()->assertSee('الإسناد في العام الدراسي ' . $this->year->name)
            ->assertSee('<span dir="ltr">2015-09-01</span>', false)->assertSee('غير موثق')->assertDontSee('تاريخ انتهاء الخدمة');
        $this->postJson(self::URL . "/{$teacher->id}/verify")->assertOk()->assertJsonPath('message', 'وُثّق الملف.');
        $this->postJson(self::URL . "/{$teacher->id}/end-service", ['end_reason' => 'RETIREMENT', 'ended_on' => '2027-01-31', 'reason' => 'بلغ سن التقاعد'])->assertOk();
        $this->get("/teachers/{$teacher->id}/print")->assertOk()->assertSee('تاريخ انتهاء الخدمة')->assertSee('<span dir="ltr">2027-01-31</span>', false)
            ->assertSee('تقاعد')->assertDontSee('معتمد');
    }

    public function test_the_pages_render(): void
    {
        $teacher = $this->teacher();
        $this->actingAs($this->staff());

        $this->get('/teachers/list')->assertOk()->assertSee('تصدير Excel');
        $this->get('/teachers/new')->assertOk()->assertSee('البيانات الشخصية');
        $this->get('/teachers/import')->assertOk()->assertSee('تنزيل القالب');
        $this->get("/teachers/{$teacher->id}")->assertOk()->assertSee('المؤهلات والدورات');
        $this->get("/teachers/{$teacher->id}/edit")->assertOk()->assertSee('سبب التعديل');
        $this->get("/teachers/{$teacher->id}/print")->assertOk()->assertSee('ملف معلم')->assertSee($teacher->full_name);
        $this->actingAs($this->hq())->get('/teachers/new')->assertOk()->assertSee($this->branchB->name);
    }
}
