<?php

namespace Tests\Feature\DigitalBooks;

use App\Models\DigitalBook;
use App\Models\Subject;
use App\Models\SystemAuditTrail;
use App\Models\User;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Http\UploadedFile;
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
            'kind' => 'note', 'title' => 'مذكرة الفقه', 'subject_id' => Subject::query()->where('kind', Subject::KIND_CURRENT)->value('id'),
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
}
