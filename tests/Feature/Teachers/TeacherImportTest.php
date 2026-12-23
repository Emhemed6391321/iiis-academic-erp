<?php

namespace Tests\Feature\Teachers;

use App\Models\Teachers\Teacher;
use Illuminate\Http\UploadedFile;
use Shuchkin\SimpleXLSX;
use Shuchkin\SimpleXLSXGen;

/** Slice A of feature 010: the teachers sheet. */
class TeacherImportTest extends TeachersTestCase
{
    private const HEADER = ['الاسم الكامل *', 'الجنس *', 'رقم الهوية *', 'الهاتف *', 'المسمى الوظيفي *', 'نوع التعاقد *', 'تاريخ الميلاد', 'الفرع'];

    private function row(string $identity, string $branch = '', string $name = 'معلم مستورد'): array
    {
        return ["\0{$name}", 'ذكر', "\0{$identity}", "\0 0912345678", 'معلم', 'عقد', "\0 05/03/1985", $branch];
    }

    private function upload(string $url, array $rows, array $header = self::HEADER)
    {
        $bytes = (string) SimpleXLSXGen::fromArray(array_merge([$header], $rows));

        return $this->post("/api/v1/teachers{$url}", ['file' => UploadedFile::fake()->createWithContent('t.xlsx', $bytes)], ['Accept' => 'application/json']);
    }

    public function test_the_template_has_the_columns_the_import_reads(): void
    {
        $response = $this->actingAs($this->staff())->get('/api/v1/teachers/import/template')->assertOk();
        $rows = SimpleXLSX::parseData($response->getContent())->rows();

        $this->assertSame('الاسم الكامل *', $rows[0][0]);
        $this->assertCount(20, $rows[0]);
        $this->actingAs($this->userWith(['teachers.view'], $this->branchA))->getJson('/api/v1/teachers/import/template')->assertForbidden();
    }

    public function test_check_reports_every_line_and_writes_nothing(): void
    {
        $this->teacher($this->branchB, ['identity_number' => '119850000777']);
        $this->actingAs($this->staff());

        $response = $this->upload('/import/check', [
            $this->row('119850000001'), $this->row('119850000001'), $this->row('119850000777'), $this->row('55'),
            $this->row('119850000002', $this->branchB->name),
        ])->assertOk()->assertJsonPath('data.valid', 1)->assertJsonPath('data.invalid', 4);

        $response->assertJsonPath('data.rows.0.line', 2)->assertJsonPath('data.rows.0.errors', [])
            ->assertJsonPath('data.rows.2.errors', ['رقم الهوية مسجل لمعلم من قبل.'])->assertJsonPath('data.rows.0.values.full_name', 'معلم مستورد');
        $this->assertSame(1, Teacher::query()->withoutGlobalScopes()->count());
    }

    public function test_import_is_all_or_nothing_and_audited(): void
    {
        $this->actingAs($this->staff());
        $this->upload('/import', [$this->row('119850000001'), $this->row('55')])->assertStatus(422)->assertJson(['code' => 'import_invalid']);
        $this->assertSame(0, Teacher::query()->count());

        $this->upload('/import', [$this->row('119850000001'), $this->row('219850000002', $this->branchA->code)])->assertCreated()->assertJsonPath('data.count', 2);
        $teacher = Teacher::query()->where('identity_number', '119850000001')->firstOrFail();
        $this->assertSame('1985-03-05', $teacher->birth_date->toDateString());
        $this->assertSame('0912345678', $teacher->phone);
        $this->assertSame((int) $this->branchA->id, (int) $teacher->branch_id);
        $this->assertDatabaseHas('system_audit_trails', ['event_type' => 'TEACHERS_IMPORTED']);
        $this->assertDatabaseHas('system_audit_trails', ['event_type' => 'TEACHER_CREATED', 'entity_id' => (string) $teacher->id]);
    }

    public function test_a_phone_typed_as_a_number_gets_its_zero_back_and_messages_speak_of_lines(): void
    {
        $this->actingAs($this->staff());
        $row = $this->row('119850000001');
        $row[3] = 912345678;

        $this->upload('/import/check', [$row])->assertOk()->assertJsonPath('data.rows.0.values.phone', '0912345678')->assertJsonPath('data.rows.0.errors', []);
        $this->upload('/import', [$this->row('55')])->assertStatus(422)->assertJsonPath('message', 'لم يُستورد أي سطر. صحّح الأخطاء ثم أعد المحاولة.');
        $this->upload('/import/check', [])->assertJsonPath('message', 'لا توجد أسطر معلمين في الملف.');
    }

    public function test_the_central_user_names_the_branch_and_bad_files_are_refused(): void
    {
        $this->actingAs($this->hq());
        $this->upload('/import/check', [$this->row('119850000001')])->assertJsonPath('data.rows.0.errors', ['الفرع مطلوب.']);
        $this->upload('/import', [$this->row('119850000001', $this->branchB->name)])->assertCreated();
        $this->assertSame((int) $this->branchB->id, (int) Teacher::query()->value('branch_id'));

        $this->upload('/import/check', [['x']], ['عمود آخر'])->assertStatus(422)->assertJson(['code' => 'file_columns']);
        $this->upload('/import/check', [])->assertStatus(422)->assertJson(['code' => 'file_empty']);
        $this->upload('/import/check', array_map(fn ($i) => $this->row((string) (119860000000 + $i)), range(1, 501)))->assertStatus(422)->assertJson(['code' => 'too_many_rows']);
        $this->post('/api/v1/teachers/import', ['file' => UploadedFile::fake()->createWithContent('t.csv', 'a')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->actingAs($this->userWith(['teachers.view'], $this->branchA));
        $this->upload('/import', [$this->row('119850000009')])->assertForbidden();
    }
}
