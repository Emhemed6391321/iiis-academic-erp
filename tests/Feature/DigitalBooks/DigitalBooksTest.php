<?php

namespace Tests\Feature\DigitalBooks;

use App\Models\DigitalBook;
use App\Models\LibraryCategory;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Models\SystemAuditTrail;
use App\Models\User;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\AcademicTestCase;

class DigitalBooksTest extends AcademicTestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";

    private User $office;

    private User $approver;

    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        FeatureSwitch::set('digital_books', true);
        $this->office = $this->userWithRole('hq_studies_exams_office_director');
        $this->approver = $this->userWithRole('hq_educational_affairs');
        $this->reader = $this->userWithRole('branch_registrar', $this->branchA);
    }

    private function send(array $with = [], string $url = '/digital-books'): TestResponse
    {
        return $this->actingAs($this->office)->postJson($url, $with + [
            'kind' => 'note', 'title' => 'مذكرة الفقه', 'category_id' => LibraryCategory::query()->where('name', 'المذكرات')->value('id'), 'subject_id' => Subject::query()->where('kind', Subject::KIND_CURRENT)->value('id'),
            'file' => UploadedFile::fake()->createWithContent('a.pdf', self::PDF),
        ]);
    }

    private function decide(DigitalBook $book, string $status, ?int $version = null): TestResponse
    {
        return $this->actingAs($this->approver)->postJson("/digital-books/{$book->id}/status", ['status' => $status, 'version' => $version ?? $book->version]);
    }

    public function test_a_book_is_read_only_while_it_is_approved(): void
    {
        $this->send()->assertOk();
        $book = DigitalBook::firstOrFail();
        $url = "/digital-books/{$book->id}/file";
        $this->assertStringNotContainsString('%PDF', Storage::disk('local')->get($book->file_path)); // encrypted on the disk

        $this->actingAs($this->reader)->get($url)->assertNotFound();
        $this->get('/digital-books?status=waiting')->assertOk()->assertDontSee('مذكرة الفقه');
        $this->assertSame(self::PDF, $this->actingAs($this->approver)->get($url)->assertOk()->getContent());
        $this->get('/digital-books')->assertOk()->assertSee('ينتظر الاعتماد');

        $this->decide($book, 'approved')->assertOk();
        $this->actingAs($this->reader)->get('/digital-books')->assertOk()->assertSee('مذكرة الفقه');
        $this->assertSame(self::PDF, $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent());
        $this->assertSame([1, $this->approver->id], [$book->refresh()->opens, $book->approved_by]);

        // an edit without a file keeps the file and waits for approval again
        $this->send(['title' => 'مذكرة الفقه 2', 'file' => null], "/digital-books/{$book->id}")->assertOk();
        $this->assertSame(['waiting', null, 2, $book->file_path], array_values($book->refresh()->only(['status', 'approved_by', 'version', 'file_path'])));
        $this->actingAs($this->reader)->get($url)->assertNotFound();

        $this->decide($book, 'approved')->assertOk();
        $this->decide($book, 'stopped')->assertOk();
        $this->actingAs($this->reader)->get($url)->assertNotFound();
        $this->actingAs($this->approver);
        $this->assertSame(5, SystemAuditTrail::where('event_type', 'like', 'DIGITAL_BOOK_%')->count());
    }

    public function test_a_file_replaced_after_the_page_was_opened_is_not_approved(): void
    {
        $this->send();
        $book = DigitalBook::firstOrFail();
        $this->send([], "/digital-books/{$book->id}")->assertOk();
        $this->decide($book, 'approved', 1)->assertStatus(422);
        $this->assertSame('waiting', $book->refresh()->status);
    }

    public function test_only_a_pdf_is_accepted(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'dbk');
        file_put_contents($path, '<?php echo 1;');
        $this->send(['file' => new UploadedFile($path, 'a.pdf', null, null, true)])->assertStatus(422)->assertJsonValidationErrors('file');
        $this->send(['file' => null])->assertStatus(422);
        $this->assertSame(0, DigitalBook::count());
        @unlink($path);
    }

    public function test_each_action_needs_its_permission_and_an_open_module(): void
    {
        $this->send();
        $book = DigitalBook::firstOrFail();
        $this->get('/digital-books/new')->assertOk();
        $this->get("/digital-books/{$book->id}/edit")->assertOk()->assertSee('مذكرة الفقه');
        $this->postJson("/digital-books/{$book->id}/status", ['status' => 'approved', 'version' => 1])->assertForbidden(); // who uploads does not approve
        $this->actingAs($this->reader)->get('/digital-books/new')->assertForbidden();
        $this->postJson('/digital-books', [])->assertForbidden();
        $this->postJson("/digital-books/{$book->id}/status", [])->assertForbidden();

        FeatureSwitch::set('digital_books', false);
        $this->assertNotSame(200, $this->get('/digital-books')->status());
        $this->assertNotSame(200, $this->actingAs($this->approver)->get("/digital-books/{$book->id}/file")->status());
        auth()->logout();
        $this->get("/digital-books/{$book->id}/file")->assertRedirect();
    }

    private function titles(string $query = ''): array
    {
        return $this->get('/digital-books?' . $query)->assertOk()->viewData('books')->pluck('title')->all();
    }

    private function approved(array $with): DigitalBook
    {
        $this->send($with)->assertOk();
        $book = DigitalBook::query()->latest('id')->firstOrFail();
        $this->decide($book, 'approved')->assertOk();

        return $book;
    }

    public function test_the_library_is_searched_by_words_tree_year_kind_and_date(): void
    {
        $this->send(['subject_id' => null])->assertStatus(422)->assertJsonValidationErrors('subject_id'); // a note belongs to a subject
        $top = LibraryCategory::query()->where('name', 'القرارات واللوائح')->firstOrFail();
        $rules = LibraryCategory::query()->where('name', 'اللوائح')->firstOrFail();
        $this->postJson('/digital-books/categories', ['name' => 'لوائح الامتحانات', 'parent_id' => $rules->id])->assertOk();
        $third = LibraryCategory::query()->where('level', 3)->firstOrFail();
        $this->postJson('/digital-books/categories', ['name' => 'رابع', 'parent_id' => $third->id])->assertStatus(422);
        $this->postJson('/digital-books/categories', ['name' => 'لوائح الامتحانات', 'parent_id' => $rules->id])->assertStatus(422);

        $year = StudyYear::query()->whereKeyNot($this->approved([])->study_year_id)->firstOrFail()->id;
        $this->approved(['kind' => 'regulation', 'title' => 'لائِحة الدراسة والإمتحانات', 'subject_id' => null, 'category_id' => $third->id, 'reference_no' => '٥٠١', 'issued_on' => '2023-05-10', 'study_year_id' => $year]);

        $this->actingAs($this->reader);
        $rule = ['لائِحة الدراسة والإمتحانات'];
        $this->assertCount(2, $this->titles());
        $this->assertSame($rule, $this->titles(http_build_query(['q' => 'امتحانات لائحه']))); // no hamza, another order
        $this->assertSame($rule, $this->titles('q=501'));
        $this->assertSame($rule, $this->titles("category={$top->id}")); // two levels up
        $this->assertSame($rule, $this->titles("category={$third->id}"));
        $this->assertSame($rule, $this->titles('kind=regulation'));
        $this->assertSame($rule, $this->titles('class=y' . $year));
        $this->assertSame($rule, $this->titles('from=2023-05-10&to=2023-05-10'));
        $this->assertSame([], $this->titles('from=2023-05-11'));
        $this->get('/digital-books?category=99999')->assertNotFound();
        $this->get('/digital-books')->assertSee('لوائح الامتحانات')->assertDontSee('digital-books/usage');
        $this->get('/digital-books/categories')->assertForbidden();

        $this->actingAs($this->office)->postJson("/digital-books/categories/{$third->id}", ['name' => 'لوائح الامتحان'])->assertOk(); // no tick: stopped
        $this->assertFalse($third->refresh()->is_active);
        $this->get('/digital-books/new')->assertOk()->assertDontSee('لوائح الامتحان');
        $this->send(['category_id' => $third->id])->assertStatus(422)->assertJsonValidationErrors('category_id');
        $this->send(['category_id' => $third->id, 'file' => null], '/digital-books/' . DigitalBook::query()->latest('id')->value('id'))->assertOk(); // it stays where it is
        $this->get('/digital-books/categories')->assertOk()->assertSee('لوائح الامتحان');
    }

    public function test_reading_and_downloading_are_recorded_and_a_document_can_be_kept_to_the_administration(): void
    {
        $book = $this->approved([]);
        $this->actingAs($this->approver)->get("/digital-books/{$book->id}/file")->assertOk();
        $this->actingAs($this->reader)->get("/digital-books/{$book->id}/file")->assertOk();
        $this->assertStringStartsWith('attachment', $this->get("/digital-books/{$book->id}/file?dl=1")->assertOk()->headers->get('Content-Disposition'));
        $this->assertSame([2, 1], [$book->refresh()->opens, $book->downloads]);
        $this->assertSame(3, DB::table('digital_book_accesses')->where('digital_book_id', $book->id)->count());
        $this->get('/digital-books/usage')->assertForbidden();

        $usage = $this->actingAs($this->office)->get('/digital-books/usage')->assertOk();
        $this->assertEquals([2, 1, 2], [$usage->viewData('total')->opens, $usage->viewData('total')->downloads, $usage->viewData('total')->readers]);
        $this->get("/digital-books/usage?book={$book->id}")->assertOk()->assertSee($this->reader->name)->assertSee('تنزيل');

        $kept = $this->approved(['kind' => 'decision', 'title' => 'قرار داخلي', 'subject_id' => null, 'hq_only' => '1']);
        $this->actingAs($this->reader)->get("/digital-books/{$kept->id}/file")->assertNotFound();
        $this->assertSame(['مذكرة الفقه'], $this->titles());
        $auditor = $this->userWithRole('hq_internal_auditor'); // the administration, without a right to upload or approve
        $this->actingAs($auditor)->get("/digital-books/{$kept->id}/file")->assertOk();
    }
}
