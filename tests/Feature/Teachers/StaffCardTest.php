<?php

namespace Tests\Feature\Teachers;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;

/** The identity card of a teacher and of an employee: what is printed, who may change the photo, and what its QR answers. */
class StaffCardTest extends TeachersTestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('photo.png', base64_decode(self::PNG));
    }

    private function scan(string $kind, int $id): TestResponse
    {
        return $this->get(URL::signedRoute('staff-card.check', ['kind' => $kind, 'id' => $id], null, false));
    }

    public function test_the_teacher_card_carries_the_file_and_its_code_stops_working_when_the_service_ends(): void
    {
        $teacher = $this->teacher(null, ['full_name' => 'سالم علي الورفلي', 'identity_number' => '119850777777']);
        $this->actingAs($this->staff());
        $this->get("/teachers/{$teacher->id}/card")->assertOk()
            ->assertSee('بطاقة معلم')->assertSee('سالم علي الورفلي')->assertSee('119850777777')->assertSee($teacher->file_number)->assertSee($this->branchA->name);

        $this->post("/teachers/{$teacher->id}/card/photo", ['photo' => $this->photo()])->assertRedirect()->assertSessionHasNoErrors();
        $this->get("/teachers/{$teacher->id}/card")->assertOk()->assertSee('alt="صورة صاحب البطاقة"', false);
        $this->assertDatabaseHas('system_audit_trails', ['event_type' => 'STAFF_PHOTO_CHANGED', 'entity_type' => 'teacher', 'entity_id' => (string) $teacher->id]);
        $this->getJson("/api/v1/teachers/{$teacher->id}")->assertOk()->assertDontSee('teachers\/photos', false);

        // a user of another branch scans it: the same answer as without a login, and never the national number
        $this->actingAs($this->staff($this->branchB));
        $this->scan('teacher', $teacher->id)->assertOk()->assertSee('البطاقة صحيحة')->assertSee('سالم علي الورفلي')->assertSee('معلم')->assertSee($this->branchA->name)->assertDontSee('119850777777');
        auth()->logout();
        $this->scan('teacher', $teacher->id)->assertOk();
        $this->get("/staff-card/teacher/{$teacher->id}")->assertNotFound()->assertDontSee('سالم علي الورفلي');
        $this->get("/staff-card/employee/{$teacher->id}?signature=" . str_repeat('a', 64))->assertNotFound();

        $teacher->forceFill(['status' => 'ENDED'])->save();
        $this->scan('teacher', $teacher->id)->assertNotFound()->assertSee('البطاقة غير صالحة')->assertDontSee('سالم علي الورفلي');
        $this->actingAs($this->staff())->get("/teachers/{$teacher->id}/card")->assertForbidden();
    }

    public function test_the_employee_card_stays_inside_the_branch_and_follows_the_account(): void
    {
        $employee = User::factory()->create(['name' => 'مريم خالد الفيتوري', 'national_id' => '219900123456', 'branch_id' => $this->branchA->id, 'role_id' => $this->userWithRole('branch_registrar')->role_id, 'is_active' => true]);
        $manager = $this->userWith(['users.view', 'users.manage'], $this->branchA);

        $this->actingAs($this->userWith(['users.view', 'users.manage'], $this->branchB));
        $this->get("/staff/{$employee->id}/card")->assertNotFound();
        $this->post("/staff/{$employee->id}/card/photo", ['photo' => $this->photo()])->assertNotFound();

        $this->actingAs($this->userWith(['users.view'], $this->branchA));
        $this->get("/staff/{$employee->id}/card")->assertOk()->assertSee('بطاقة موظف')->assertSee('219900123456')->assertSee($employee->role->display_name)->assertDontSee('إضافة الصورة');
        $this->post("/staff/{$employee->id}/card/photo", ['photo' => $this->photo()])->assertForbidden();
        $this->actingAs($this->userWith(['students.view'], $this->branchA))->get("/staff/{$employee->id}/card")->assertForbidden();

        $this->actingAs($manager);
        $this->post("/staff/{$employee->id}/card/photo", ['photo' => UploadedFile::fake()->createWithContent('photo.png', '%PDF-1.4 not a picture')])->assertSessionHasErrors('photo');
        $this->assertNull($employee->fresh()->photo_path);
        $this->post("/staff/{$employee->id}/card/photo", ['photo' => $this->photo()])->assertSessionHasNoErrors();
        $this->get("/staff/{$employee->id}/card")->assertOk()->assertSee('alt="صورة صاحب البطاقة"', false);
        $this->getJson('/api/v1/users')->assertOk()->assertDontSee('photo_path');

        $this->scan('employee', $employee->id)->assertOk()->assertSee('مريم خالد الفيتوري')->assertDontSee('219900123456');
        $employee->update(['is_active' => false]);
        $this->scan('employee', $employee->id)->assertNotFound()->assertDontSee('مريم خالد الفيتوري');
    }

    public function test_only_a_general_manager_changes_the_photo_of_a_general_manager(): void
    {
        $owner = $this->userWithRole('super_admin');
        $this->actingAs($this->userWith(['users.view', 'users.manage']));
        $this->get("/staff/{$owner->id}/card")->assertOk()->assertSee('الإدارة العامة')->assertDontSee('إضافة الصورة');
        $this->post("/staff/{$owner->id}/card/photo", ['photo' => $this->photo()])->assertForbidden();
        $this->actingAs($owner)->post("/staff/{$owner->id}/card/photo", ['photo' => $this->photo()])->assertSessionHasNoErrors();
        $this->assertNotNull($owner->fresh()->photo_path);
    }
}
