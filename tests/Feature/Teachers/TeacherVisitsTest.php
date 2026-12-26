<?php

namespace Tests\Feature\Teachers;

use App\Models\Teachers\TeacherVisit;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Contract item 3: the reports of the technical supervision (a teacher) and the field supervision (an institute). */
class TeacherVisitsTest extends TeachersTestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";

    private User $guide;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->guide = $this->userWithRole('hq_educational_guidance');
    }

    private function send(array $with = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->guide)->postJson('/teachers/visits', $with + [
            'branch_id' => $this->branchA->id, 'kind' => 'TECHNICAL', 'visit_date' => '2027-01-20', 'supervisor_name' => 'الموجه الأول', 'topic' => 'الفقه', 'rating' => 'GOOD',
            'findings' => 'شرح واضح', 'recommendations' => 'زيادة التطبيق',
        ]);
    }

    public function test_a_technical_visit_is_recorded_read_and_printed_and_its_branch_reads_it(): void
    {
        $teacher = $this->teacher(null, ['full_name' => 'سالم الموجَّه']);
        $this->get('/teachers/visits/new')->assertRedirect(); // guest
        $this->actingAs($this->guide)->get('/teachers/visits/new?branch_id=' . $this->branchA->id)->assertOk()->assertSee('سالم الموجَّه');
        $this->send(['teacher_id' => $teacher->id, 'file' => UploadedFile::fake()->createWithContent('a.pdf', self::PDF)])->assertOk();
        $visit = TeacherVisit::firstOrFail();
        $this->assertStringNotContainsString('%PDF', Storage::disk('local')->get($visit->file_path)); // encrypted on the disk

        $manager = $this->userWithRole('branch_manager', $this->branchA);
        $this->actingAs($manager)->get('/teachers/visits')->assertOk()->assertSee('سالم الموجَّه')->assertDontSee('/teachers/visits/new');
        $this->get("/teachers/visits/{$visit->id}")->assertOk()->assertSee('شرح واضح')->assertDontSee('إلغاء التقرير');
        $this->get("/teachers/visits/{$visit->id}/print")->assertOk()->assertSee('تقرير توجيه فني')->assertSeeInOrder(['زيادة التطبيق', 'الموجه', 'مدير المعهد']);
        $this->assertSame(self::PDF, $this->get("/teachers/visits/{$visit->id}/file")->assertOk()->getContent());
        $this->send(['teacher_id' => $teacher->id], $manager)->assertForbidden();
        $this->postJson("/teachers/visits/{$visit->id}/cancel", ['reason' => 'سبب كاف'])->assertForbidden();
        $this->actingAs($this->userWithRole('branch_manager', $this->branchB))->get("/teachers/visits/{$visit->id}/file")->assertNotFound();

        // the teacher moves: the report stays with the branch of the visit, name included
        DB::table('teacher_postings')->where('teacher_id', $teacher->id)->update(['branch_id' => $this->branchB->id]);
        DB::table('teachers')->where('id', $teacher->id)->update(['branch_id' => $this->branchB->id]);
        $this->actingAs($manager)->get("/teachers/visits/{$visit->id}")->assertOk()->assertSee('سالم الموجَّه');
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'TEACHER_VISIT_RECORDED')->count());
    }

    public function test_a_field_visit_carries_no_teacher_and_no_rating(): void
    {
        $this->send(['kind' => 'FIELD', 'teacher_id' => $this->teacher()->id])->assertOk();
        $visit = TeacherVisit::firstOrFail();
        $this->assertSame([null, null], [$visit->teacher_id, $visit->rating]);
        $this->get("/teachers/visits/{$visit->id}")->assertOk()->assertSee('غرض الزيارة');
        $this->get("/teachers/visits/{$visit->id}/print")->assertOk()->assertSee('تقرير توجيه ميداني');
        $this->get("/teachers/visits/{$visit->id}/file")->assertNotFound();
    }

    public function test_wrong_entries_are_refused(): void
    {
        $mine = $this->teacher();
        $path = tempnam(sys_get_temp_dir(), 'vis');
        file_put_contents($path, '<?php echo 1;');
        foreach ([
            'teacher_id' => [[], ['teacher_id' => $this->teacher($this->branchB)->id]],
            'rating' => [['teacher_id' => $mine->id, 'rating' => null]],
            'visit_date' => [['teacher_id' => $mine->id, 'visit_date' => '2027-02-02']],
            'findings' => [['teacher_id' => $mine->id, 'findings' => '']],
            'file' => [['teacher_id' => $mine->id, 'file' => new UploadedFile($path, 'a.pdf', null, null, true)]],
        ] as $field => $cases) {
            foreach ($cases as $with) {
                $this->send($with)->assertStatus(422)->assertJsonValidationErrors($field);
            }
        }
        @unlink($path);
        $this->assertSame(0, TeacherVisit::count());
    }

    public function test_a_cancelled_report_stays_visible_and_leaves_the_totals(): void
    {
        $this->send(['kind' => 'FIELD', 'visit_date' => '2027-02-01']);
        $this->send(['teacher_id' => $this->teacher()->id, 'visit_date' => '2027-02-01']);
        $url = '/api/v1/teachers/reports/visits?month=2027-02';
        $this->assertSame(['عدد الزيارات' => 2, 'توجيه ميداني' => 1, 'توجيه فني' => 1, 'جيد' => 1], array_column($this->getJson($url)->assertOk()->json('data.summary'), 'value', 'label'));

        $id = TeacherVisit::where('kind', 'FIELD')->value('id');
        $this->postJson("/teachers/visits/{$id}/cancel", ['reason' => 'لا'])->assertStatus(422);
        $this->postJson("/teachers/visits/{$id}/cancel", ['reason' => 'سُجل بالخطأ'])->assertOk();
        $this->postJson("/teachers/visits/{$id}/cancel", ['reason' => 'سُجل بالخطأ'])->assertStatus(422);
        $this->get("/teachers/visits/{$id}")->assertOk()->assertSee('سُجل بالخطأ');
        $this->assertCount(1, $this->getJson($url)->json('data.rows'));
        $this->assertSame([], $this->getJson('/api/v1/teachers/reports/visits?month=2027-01')->json('data.rows'));
    }
}
