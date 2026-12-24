<?php

namespace Tests\Feature\Books;

use App\Models\Books\BookHandout;
use App\Models\Books\BookIssue;
use App\Models\Books\BookMovement;
use App\Models\Books\Textbook;
use App\Models\Branch;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\User;
use App\Services\Books\BookStore;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;

class TextbookStoreTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;

    private User $hq;

    private User $keeper;

    private Textbook $book;

    private BookStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearStudents();
        FeatureSwitch::set('textbook_store', true);
        $this->hq = $this->superAdmin();
        $this->keeper = $this->userWithRole('branch_manager', $this->branchA);
        $this->store = app(BookStore::class);
        $this->book = Textbook::create(['title' => 'كتاب التفسير', 'subject_id' => $this->subject(1)->id]);
    }

    private function subject(int $level, int $skip = 0): Subject
    {
        return Subject::query()->where('kind', Subject::KIND_CURRENT)->where('study_year_id', $this->level($level)->id)->orderBy('id')->skip($skip)->firstOrFail();
    }

    private function enrolled(Branch $branch, int $level = 1, string $status = 'ENROLLED'): StudentEnrollment
    {
        $student = $this->enrollStudent($branch, ['current_study_year_id' => $this->level($level)->id]);
        $key = ['student_id' => $student->id, 'academic_year_id' => $this->currentYear()->id];
        DB::table('student_enrollments')->updateOrInsert($key, [
            'study_year_id' => $this->level($level)->id, 'branch_id' => $branch->id, 'enrollment_type' => 'REGULAR', 'annual_status' => $status,
            'source' => 'MANUAL', 'active_slot' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return StudentEnrollment::withoutGlobalScopes()->where($key)->firstOrFail();
    }

    private function balance(?Branch $branch = null): int
    {
        return $this->store->balances()[$this->book->id][$branch?->id ?? 0] ?? 0;
    }

    private function stock(Branch $branch, int $copies): void
    {
        $this->store->supply([$this->book->id => $copies], 'المطبعة', $this->hq);
        $issue = $this->store->issue($branch->id, [$this->book->id => $copies], null, $this->hq);
        $this->store->receive($issue->id, [$this->book->id => $copies], [], $this->hq);
    }

    /** @param iterable<StudentEnrollment> $enrollments */
    private function give(User $user, iterable $enrollments, array $extra = []): TestResponse
    {
        $picks = collect($enrollments)->map(fn ($e) => $e->id . ':' . $this->book->id)->implode(',');

        return $this->actingAs($user)->post('/books/students', $extra + ['level_id' => $this->level(1)->id, 'picks' => $picks]);
    }

    public function test_the_whole_path_from_the_printer_to_the_students(): void
    {
        $id = $this->book->id;
        $this->actingAs($this->hq)->post('/books/supply', ['note' => 'مطبعة الجامعة - 15', 'qty' => [$id => 500]])->assertSessionHasNoErrors()->assertRedirect('/books');
        $this->actingAs($this->hq)->post('/books/issues', ['branch_id' => $this->branchA->id, 'qty' => [$id => 120]])->assertSessionHasNoErrors();
        $issue = BookIssue::query()->sole();
        $this->assertSame([380, 0], [$this->balance(), $this->balance($this->branchA)]);
        $this->assertSame(120, $this->store->onTheWay()[$id][$this->branchA->id]);

        // a shortage on the way needs its reason, and nothing enters the branch before it is written
        $this->actingAs($this->keeper)->post("/books/issues/{$issue->id}/receive", ['received' => [$id => 118]])->assertSessionHasErrors('books');
        $this->actingAs($this->keeper)->post("/books/issues/{$issue->id}/receive", ['received' => [$id => 121]])->assertSessionHasErrors('books');
        $this->assertSame(0, $this->balance($this->branchA));
        $this->actingAs($this->keeper)->post("/books/issues/{$issue->id}/receive", ['received' => [$id => 118], 'reason' => [$id => 'تلف في النقل']])->assertSessionHasNoErrors();
        $this->assertSame([380, 118], [$this->balance(), $this->balance($this->branchA)]);
        $this->assertSame([], $this->store->onTheWay());
        // confirming twice changes nothing
        $this->actingAs($this->keeper)->post("/books/issues/{$issue->id}/receive", ['received' => [$id => 118], 'reason' => [$id => 'تلف في النقل']])->assertSessionHasErrors('books');

        $students = collect(range(1, 94))->map(fn () => $this->enrolled($this->branchA));
        $this->give($this->keeper, $students)->assertSessionHasNoErrors();
        $this->assertSame([380, 24], [$this->balance(), $this->balance($this->branchA)]);
        // the same form sent again hands out nothing more
        $this->give($this->keeper, $students)->assertSessionHasNoErrors();
        $this->assertSame(24, $this->balance($this->branchA));
        $this->assertSame(94, BookHandout::query()->count());

        foreach (['BOOKS_SUPPLIED', 'BOOKS_ISSUED', 'BOOK_ISSUE_RECEIVED', 'BOOKS_HANDED_OUT'] as $event) {
            $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', $event)->count(), $event);
        }
    }

    public function test_a_form_sent_from_the_page_is_answered_with_its_message_or_its_refusal(): void
    {
        $send = fn (array $data) => $this->actingAs($this->hq)->postJson('/books/supply', $data);
        $send(['note' => 'المطبعة', 'qty' => [$this->book->id => 5]])->assertOk()->assertJson(['success' => true, 'message' => 'سُجل التوريد، عدد النسخ: 5.', 'url' => '/books']);
        $send(['note' => 'المطبعة', 'qty' => [$this->book->id => null]])->assertStatus(422)->assertJsonPath('errors.books.0', 'لم تكتب أي عدد.');
    }

    public function test_no_store_goes_below_zero(): void
    {
        $this->store->supply([$this->book->id => 5], 'المطبعة', $this->hq);
        $this->actingAs($this->hq)->post('/books/issues', ['branch_id' => $this->branchA->id, 'qty' => [$this->book->id => 6]])->assertSessionHasErrors('books');
        $this->assertSame(0, BookIssue::query()->count());
        $this->assertSame(5, $this->balance());

        $this->stock($this->branchA, 1);
        $this->give($this->keeper, [$this->enrolled($this->branchA), $this->enrolled($this->branchA)])->assertSessionHasErrors('books');
        $this->assertSame([0, 1], [BookHandout::query()->count(), $this->balance($this->branchA)]);
    }

    public function test_a_cancelled_issue_returns_to_the_central_store_and_a_received_one_is_final(): void
    {
        $this->store->supply([$this->book->id => 10], 'المطبعة', $this->hq);
        $issue = $this->store->issue($this->branchA->id, [$this->book->id => 4], null, $this->hq);
        $this->actingAs($this->hq)->post("/books/issues/{$issue->id}/cancel", ['cancel_reason' => 'فرع خطأ'])->assertSessionHasNoErrors();
        $this->assertSame(10, $this->balance());
        $this->actingAs($this->keeper)->post("/books/issues/{$issue->id}/receive", ['received' => [$this->book->id => 4]])->assertSessionHasErrors('books');
        $this->assertSame(0, $this->balance($this->branchA));

        $second = $this->store->issue($this->branchA->id, [$this->book->id => 4], null, $this->hq);
        $this->store->receive($second->id, [$this->book->id => 4], [], $this->keeper);
        $this->actingAs($this->hq)->post("/books/issues/{$second->id}/cancel", ['cancel_reason' => 'فرع خطأ'])->assertSessionHasErrors('books');
        $this->assertSame([6, 4], [$this->balance(), $this->balance($this->branchA)]);
    }

    public function test_a_wrong_tick_is_cancelled_and_the_student_can_receive_again(): void
    {
        $this->stock($this->branchA, 3);
        $enrollment = $this->enrolled($this->branchA);
        $this->give($this->keeper, [$enrollment]);
        $handout = BookHandout::query()->sole();
        $this->actingAs($this->keeper)->post("/books/students/{$handout->id}/cancel", ['cancel_reason' => 'تأشير خطأ'])->assertSessionHasNoErrors();
        $this->assertSame(3, $this->balance($this->branchA));
        $this->actingAs($this->keeper)->post("/books/students/{$handout->id}/cancel", ['cancel_reason' => 'تأشير خطأ'])->assertSessionHasErrors('books');
        $this->assertSame(3, $this->balance($this->branchA));
        $this->give($this->keeper, [$enrollment])->assertSessionHasNoErrors();
        $this->assertSame(2, $this->balance($this->branchA));
    }

    public function test_only_enrolled_students_of_the_branch_and_level_receive_and_a_closed_year_is_refused(): void
    {
        $this->stock($this->branchA, 9);
        foreach ([$this->enrolled($this->branchB), $this->enrolled($this->branchA, 2), $this->enrolled($this->branchA, 1, 'SUSPENDED')] as $enrollment) {
            $this->give($this->keeper, [$enrollment])->assertSessionHasErrors('books');
        }
        $mine = $this->enrolled($this->branchA);
        $this->currentYear()->forceFill(['is_locked' => true])->save();
        $this->give($this->keeper, [$mine])->assertSessionHasErrors('books');
        $this->actingAs($this->keeper)->post('/books/students', ['level_id' => $this->level(1)->id, 'picks' => '1:x'])->assertSessionHasErrors('picks');
        $this->assertSame(0, BookHandout::query()->count());
    }

    public function test_a_transferred_student_keeps_what_was_received_in_the_other_branch(): void
    {
        $this->stock($this->branchA, 2);
        $this->stock($this->branchB, 2);
        $enrollment = $this->enrolled($this->branchA);
        $this->give($this->keeper, [$enrollment]);
        $handout = BookHandout::query()->sole();
        DB::table('student_enrollments')->where('id', $enrollment->id)->update(['branch_id' => $this->branchB->id]);
        Student::withoutGlobalScopes()->whereKey($enrollment->student_id)->update(['branch_id' => $this->branchB->id]);

        $other = $this->userWithRole('branch_manager', $this->branchB);
        $this->give($other, [$enrollment])->assertSessionHasNoErrors();
        $this->assertSame(2, $this->balance($this->branchB), 'no second copy');
        $this->actingAs($other)->post("/books/students/{$handout->id}/cancel", ['cancel_reason' => 'تأشير خطأ'])->assertNotFound();
        $this->assertSame([$this->branchB->id => 1], $this->store->held($this->currentYear()->id)[$this->book->id]);
    }

    public function test_stocktaking_writes_the_difference_with_its_reason(): void
    {
        $id = $this->book->id;
        $this->stock($this->branchA, 24);
        $count = fn (array $data) => $this->actingAs($this->keeper)->post('/books/count', $data);

        $count(['counted' => [$id => 22], 'seen' => [$id => 24]])->assertSessionHasErrors('books');
        $count(['counted' => [$id => 22], 'seen' => [$id => 30], 'reason' => [$id => 'نسختان تالفتان']])->assertSessionHasErrors('books'); // the balance moved since the page was opened
        $this->assertSame(24, $this->balance($this->branchA));
        $count(['counted' => [$id => 22], 'seen' => [$id => 24], 'reason' => [$id => 'نسختان تالفتان']])->assertSessionHasNoErrors();
        $this->assertSame([0, 22], [$this->balance(), $this->balance($this->branchA)]);
        $count(['counted' => [$id => 22], 'seen' => [$id => 22]])->assertSessionHasNoErrors();
        $this->assertSame([-2, 0], BookMovement::query()->where('type', 'COUNT')->orderBy('id')->pluck('quantity')->all());

        $this->expectException(LogicException::class);
        BookMovement::query()->first()->update(['quantity' => 1]);
    }

    public function test_the_shortage_of_a_branch_is_not_covered_by_another_branch(): void
    {
        foreach (range(1, 5) as $_) {
            $enrollments[] = $this->enrolled($this->branchA);
        }
        $this->enrolled($this->branchB);
        $this->stock($this->branchA, 2);
        $this->stock($this->branchB, 4);
        $this->store->supply([$this->book->id => 1], 'المطبعة', $this->hq);
        $this->give($this->keeper, [$enrollments[0]]);
        $row = fn (...$args) => array_diff_key($this->store->shortage($this->currentYear()->id, ...$args)->firstWhere('book.id', $this->book->id), ['book' => 1]);

        $this->assertSame(['need' => 5, 'stock' => 5, 'short' => 3, 'central' => 1, 'print' => 2], $row());
        $this->assertSame(3, $row($this->branchA->id)['short']);
        $this->assertSame(['need' => 6, 'stock' => 5, 'short' => 4, 'central' => 1, 'print' => 3], $row(null, true));
    }

    public function test_the_list_of_books_comes_from_the_curriculum(): void
    {
        $this->actingAs($this->hq)->post('/books/titles/curriculum')->assertSessionHasNoErrors();
        $this->assertSame(Subject::query()->active()->where('kind', Subject::KIND_CURRENT)->count(), Textbook::query()->count());
        $this->actingAs($this->hq)->post('/books/titles/curriculum');
        $this->assertSame(36, Textbook::query()->count());

        $second = $this->subject(1, 1)->id;
        $this->actingAs($this->hq)->post("/books/titles/{$this->book->id}", ['title' => 'كتاب آخر', 'subject_id' => $second, 'is_active' => 1])->assertSessionHasNoErrors();
        $this->stock($this->branchA, 1);
        $this->actingAs($this->hq)->post("/books/titles/{$this->book->id}", ['title' => 'كتاب آخر', 'subject_id' => $this->subject(1)->id, 'is_active' => 1])->assertSessionHasErrors('books');
        $this->actingAs($this->hq)->post("/books/titles/{$this->book->id}", ['title' => 'كتاب آخر', 'subject_id' => $second])->assertSessionHasNoErrors();
        $this->actingAs($this->hq)->post('/books/supply', ['note' => 'المطبعة', 'qty' => [$this->book->id => 3]])->assertSessionHasErrors('books'); // switched off
    }

    public function test_every_page_and_sheet_opens_for_the_centre_and_the_branch(): void
    {
        $this->store->addCurriculumBooks($this->hq);
        $this->stock($this->branchA, 3);
        $enrollment = $this->enrolled($this->branchA);
        $this->give($this->keeper, [$enrollment]);
        $this->store->supply([$this->book->id => 1], 'المطبعة', $this->hq);
        $issue = $this->store->issue($this->branchA->id, [$this->book->id => 1], 'مع سيارة الإدارة', $this->hq);
        $shared = [
            '/books', '/books/movements', "/books/movements?book_id={$this->book->id}&branch_id={$this->branchA->id}", '/books/issues', "/books/issues/{$issue->id}", "/books/issues/{$issue->id}/print",
            '/books/students', '/books/students/print', '/books/count', '/books/reports', '/books/reports?report=missing', '/books/reports?report=shortage&next=1', '/books/reports/print?report=missing', '/books/reports/print?report=shortage',
        ];
        $central = ['/books/titles', '/books/supply', '/books/issues/new', "/books/count?branch_id={$this->branchA->id}", '/books/reports?report=branches', '/books/reports/print?report=branches'];
        foreach ([...$shared, ...$central] as $page) {
            $this->actingAs($this->hq)->get($page)->assertOk();
        }
        foreach ($shared as $page) {
            $this->actingAs($this->keeper)->get($page)->assertOk();
        }
        $this->actingAs($this->keeper)->get('/books/reports?report=branches')->assertSessionHasErrors('report');
        $name = Student::withoutGlobalScopes()->find($enrollment->student_id)->full_name;
        $this->actingAs($this->keeper)->get('/books/students')->assertSee($name)->assertSee('كتاب التفسير');
        $this->actingAs($this->keeper)->get('/books/students/print')->assertSee($name)->assertSee('✓')->assertSee('التوقيع');
        $this->actingAs($this->keeper)->get("/books/issues/{$issue->id}/print")->assertSee($issue->number)->assertSee('المستلم عن المعهد');
    }

    public function test_the_routes_carry_the_lock_and_a_permission_and_the_central_store_is_the_centres(): void
    {
        $routes = array_filter(Route::getRoutes()->getRoutes(), fn ($r) => preg_match('#^books(/|$)#', $r->uri()));
        $this->assertGreaterThan(20, count($routes));
        foreach ($routes as $route) {
            $middleware = array_filter($route->gatherMiddleware(), 'is_string');
            $this->assertContains('auth', $middleware, $route->uri());
            $this->assertContains('module.closed:textbook_store', $middleware, $route->uri());
            $this->assertNotEmpty(preg_grep('/^permission:books\./', $middleware), $route->uri());
            $this->assertNotContains('DELETE', $route->methods());
        }

        $this->store->supply([$this->book->id => 10], 'المطبعة', $this->hq);
        $mine = $this->store->issue($this->branchA->id, [$this->book->id => 3], null, $this->hq);
        $foreign = $this->store->issue($this->branchB->id, [$this->book->id => 3], null, $this->hq);

        // a branch account that was given every permission of the store still works on its own store only
        $role = Role::create(['name' => 'probe_books', 'display_name' => 'اختبار', 'scope_type' => 'BRANCH_SCOPE']);
        $role->permissions()->sync(Permission::query()->where('module', 'books')->pluck('id'));
        $probe = User::factory()->create(['role_id' => $role->id, 'branch_id' => $this->branchA->id, 'must_change_password' => false]);
        $this->actingAs($probe);
        foreach (['/books/titles', '/books/supply', '/books/issues/new'] as $page) {
            $this->get($page)->assertForbidden();
        }
        $this->post('/books/supply', ['note' => 'المطبعة', 'qty' => [$this->book->id => 5]])->assertForbidden();
        $this->post('/books/issues', ['branch_id' => $this->branchA->id, 'qty' => [$this->book->id => 5]])->assertForbidden();
        $this->post("/books/issues/{$mine->id}/cancel", ['cancel_reason' => 'محاولة'])->assertForbidden();
        $this->get("/books/issues/{$foreign->id}")->assertNotFound();
        $this->get("/books/issues/{$foreign->id}/print")->assertNotFound();
        $this->post("/books/issues/{$foreign->id}/receive", ['received' => [$this->book->id => 3]])->assertNotFound();
        $this->get('/books/issues?branch_id=' . $this->branchB->id)->assertOk()->assertSee($mine->number)->assertDontSee($foreign->number);
        $this->post('/books/count', ['branch_id' => $this->branchB->id, 'counted' => [$this->book->id => 9], 'seen' => [$this->book->id => 0], 'reason' => [$this->book->id => 'محاولة']]);
        $this->assertSame([4, 0], [$this->balance(), $this->balance($this->branchB)], 'the count went to the own store');

        $this->actingAs($this->userWithRole('branch_registrar', $this->branchA));
        $this->get('/books')->assertForbidden();
        $this->get('/')->assertOk()->assertDontSee('data-books-nav', false);
        $this->actingAs($this->keeper)->get('/')->assertOk()->assertSee('data-books-nav', false);
        FeatureSwitch::set('textbook_store', false);
        $this->actingAs($this->keeper)->get('/books')->assertStatus(423);
        $this->actingAs($this->keeper)->get('/')->assertOk()->assertDontSee('data-books-nav', false);
    }
}
