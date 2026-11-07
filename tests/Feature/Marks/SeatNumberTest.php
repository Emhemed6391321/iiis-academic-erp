<?php

namespace Tests\Feature\Marks;

use App\Services\Marks\SeatNumberGenerator;
use App\Services\Safety\SerialNumberAllocator;
use Closure;
use Illuminate\Support\Facades\DB;

/** T069: seat number generation (idempotent, per pattern, branch exam code, central diploma numbers, mirror, pattern lock). */
class SeatNumberTest extends MarksTestCase
{
    use BuildsSeats;
    use BuildsSheets;

    public function test_branch_generation_numbers_in_arabic_name_order_with_the_branch_exam_code(): void
    {
        $this->seatWorld();
        $b = $this->named($this->branchA, 'بكر');
        $a = $this->named($this->branchA, 'أحمد');
        $y = $this->named($this->branchA, 'ياسر');
        $other = $this->named($this->branchB, 'أمين');

        $r = $this->generateSeats($this->branchUser('branch_manager'))->assertOk();
        $this->assertSame(3, $r->json('data.issued'));

        $this->assertSame('2011001', $this->seatOf($a));
        $this->assertSame('2011002', $this->seatOf($b));
        $this->assertSame('2011003', $this->seatOf($y));
        $this->assertNull($this->seatOf($other), 'another branch is untouched');
        $this->assertSame('2011001', DB::table('student_enrollments')->where('id', $a->id)->value('seat_number'), 'mirror written by the generator');
        $this->assertNull(DB::table('student_enrollments')->where('id', $other->id)->value('seat_number'));
    }

    public function test_the_second_click_changes_nothing_and_a_new_student_gets_only_the_next_number(): void
    {
        $this->seatWorld();
        $m = $this->named($this->branchA, 'منصور');
        $s = $this->named($this->branchA, 'سالم');
        $user = $this->branchUser('branch_manager');
        $this->generateSeats($user)->assertOk();
        $before = DB::table('seat_numbers')->orderBy('id')->get()->all();
        $audit = $this->seatAuditCount();

        $again = $this->generateSeats($user)->assertOk();
        $this->assertSame(0, $again->json('data.issued'));
        $this->assertSame(2, $again->json('data.already_numbered'));
        $this->assertEquals($before, DB::table('seat_numbers')->orderBy('id')->get()->all());
        $this->assertSame($audit, $this->seatAuditCount(), 'no audit entry for a no-op');

        $early = $this->named($this->branchA, 'آدم'); // alphabetically first, but arrives later
        $this->generateSeats($user)->assertOk()->assertJsonPath('data.issued', 1);
        $this->assertSame('2011003', $this->seatOf($early));
        $this->assertSame('2011001', $this->seatOf($s));
        $this->assertSame('2011002', $this->seatOf($m));
    }

    public function test_audit_has_one_seat_issued_entry_per_number_and_the_pattern_gets_locked(): void
    {
        $this->seatWorld();
        $this->named($this->branchA, 'أحمد');
        $this->named($this->branchA, 'بلال');
        $this->assertSame(0, DB::table('seat_number_patterns')->where('academic_year_id', $this->yearId)->count(), 'a new year has no pattern yet');

        $this->generateSeats($this->branchUser('branch_manager'))->assertOk();

        $this->assertSame(2, $this->seatAuditCount());
        $pattern = DB::table('seat_number_patterns')->where('academic_year_id', $this->yearId)->where('scope', 'BRANCH')->first();
        $this->assertSame('{branch_code}{level}{seq:3}', $pattern->pattern, 'default pattern created lazily');
        $this->assertNotNull($pattern->locked_at);
    }

    public function test_a_branch_without_an_exam_code_fails_clearly_and_issues_nothing(): void
    {
        $this->seatWorld(false);
        DB::table('branches')->where('id', $this->branchA->id)->update(['exam_center_code' => null]);
        $e = $this->named($this->branchA, 'أحمد');

        $r = $this->generateSeats($this->branchUser('branch_manager'))->assertStatus(422);
        $this->assertStringContainsString('رمز مركز امتحان', $r->json('errors.branch.0'));
        $this->assertStringContainsString('دليل الفروع', $r->json('errors.branch.0'), 'M-11: the message points to the branches screen');
        $this->assertSame(0, DB::table('seat_numbers')->count());
        $this->assertNull($this->seatOf($e));
        $this->assertSame(0, $this->seatAuditCount());
    }

    public function test_generation_validates_input(): void
    {
        $this->seatWorld();
        $user = $this->branchUser('branch_manager');
        $this->actingAs($user)->postJson('/api/v1/marks/seats/generate', [])->assertStatus(422)->assertJsonValidationErrors(['year', 'level']);
    }

    public function test_a_collision_is_retried_through_the_allocator(): void
    {
        $this->seatWorld();
        $this->named($this->branchA, 'أحمد');
        $this->named($this->branchA, 'بلال');

        $flaky = new class extends SerialNumberAllocator
        {
            public int $inserts = 0;

            public function issueInt(Closure $scopedQuery, string $column, Closure $insert, int $attempts = 5): mixed
            {
                return parent::issueInt($scopedQuery, $column, function (int $next) use ($insert) {
                    $this->inserts++;
                    $insert($next);
                    if ($this->inserts === 1) {
                        $insert($next); // a genuine unique-index violation (same enrollment / same number)
                    }
                }, $attempts);
            }
        };
        $this->app->instance(SerialNumberAllocator::class, $flaky);

        $this->generateSeats($this->branchUser('branch_manager'))->assertOk()->assertJsonPath('data.issued', 2);

        $this->assertSame(3, $flaky->inserts, 'the first attempt collided and was replayed');
        $this->assertSame(['2011001', '2011002'], DB::table('seat_numbers')->orderBy('sequence')->pluck('seat_number')->all());
    }

    public function test_a_persistent_collision_stops_after_five_attempts_and_rolls_back(): void
    {
        $this->seatWorld();
        $e = $this->named($this->branchA, 'أحمد');
        $blocker = $this->named($this->branchB, 'بلال');
        // occupies the number the first sequence would produce, without being counted by the max-sequence lookup
        DB::table('seat_numbers')->insert([
            'academic_year_id' => $this->yearId, 'scope' => 'BRANCH', 'branch_id' => $this->branchA->id, 'branch_key' => $this->branchA->id,
            'study_level_id' => $this->level(1)->id, 'enrollment_id' => $blocker->id, 'sequence' => 0, 'seat_number' => '2011001',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $attempts = 0;
        DB::listen(function ($q) use (&$attempts) {
            if (str_contains($q->sql, 'select max("sequence")')) { // one per allocation attempt (a failed INSERT is not reported)
                $attempts++;
            }
        });

        $r = $this->generateSeats($this->branchUser('branch_manager'));
        $this->assertSame(500, $r->status(), substr($r->getContent(), 0, 600));

        $this->assertSame(5, $attempts);
        $this->assertNull($this->seatOf($e));
        $this->assertSame(1, DB::table('seat_numbers')->count());
    }

    public function test_two_branches_get_independent_unique_numbers(): void
    {
        $this->seatWorld();
        $a1 = $this->named($this->branchA, 'أحمد');
        $b1 = $this->named($this->branchB, 'أحمد');
        $a2 = $this->named($this->branchA, 'بلال');
        $b2 = $this->named($this->branchB, 'بلال');

        $this->generateSeats($this->branchUser('branch_manager'))->assertOk();
        $this->generateSeats($this->otherBranchManager())->assertOk();

        $this->assertSame(['2011001', '2011002'], [$this->seatOf($a1), $this->seatOf($a2)]);
        $this->assertSame(['2021001', '2021002'], [$this->seatOf($b1), $this->seatOf($b2)]);
        $all = DB::table('seat_numbers')->pluck('seat_number');
        $this->assertSame($all->count(), $all->unique()->count());
    }

    public function test_voided_and_non_enrolled_students_are_not_numbered(): void
    {
        $this->seatWorld();
        $ok = $this->named($this->branchA, 'أحمد');
        $void = $this->named($this->branchA, 'بلال');
        $this->voidEnrollment($void);

        $this->generateSeats($this->branchUser('branch_manager'))->assertOk()->assertJsonPath('data.issued', 1);
        $this->assertNotNull($this->seatOf($ok));
        $this->assertNull($this->seatOf($void));
    }

    public function test_year_and_section_tokens_render(): void
    {
        $this->seatWorld();
        $this->named($this->branchA, 'أحمد');
        $this->actingAs($this->hqDirector())->putJson('/api/v1/marks/seats/pattern', ['year' => $this->yearId, 'scope' => 'BRANCH', 'pattern' => '{year}-{branch_code}-{level}-{seq:4}'])->assertOk();

        $this->generateSeats($this->branchUser('branch_manager'))->assertOk();
        $this->assertSame('31-201-1-0001', DB::table('seat_numbers')->value('seat_number'));
    }

    public function test_central_numbers_are_unique_for_the_whole_year_and_reach_branches_only_after_send(): void
    {
        $this->seatWorld();
        $this->readyMarks();
        $a = $this->named($this->branchA, 'أحمد', 3);
        $b = $this->named($this->branchB, 'أمين', 3);
        $a2 = $this->named($this->branchA, 'بلال', 3);
        $this->named($this->branchA, 'سالم', 1); // not a diploma student
        $hq = $this->hqDirector();

        $r = $this->actingAs($hq)->postJson('/api/v1/marks/seats/generate-central', ['year' => $this->yearId])->assertOk();
        $this->assertSame(3, $r->json('data.issued'));
        $numbers = [$this->seatOf($a, 'CENTRAL'), $this->seatOf($b, 'CENTRAL'), $this->seatOf($a2, 'CENTRAL')];
        $this->assertSame(['300001', '300002', '300003'], $numbers);
        $this->assertSame(0, DB::table('seat_numbers')->where('scope', 'CENTRAL')->where('branch_key', '!=', 0)->count());
        $this->actingAs($hq)->postJson('/api/v1/marks/seats/generate-central', ['year' => $this->yearId])->assertOk()->assertJsonPath('data.issued', 0);

        $sheet = $this->sheetFor($this->branchUser('branch_manager'), $this->sheetPayload('P1_COURSEWORK', 3, 3101));
        $cell = fn () => collect($this->actingAs($this->branchUser('branch_manager'))->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk()->json('data.cells'))->firstWhere('enrollment_id', $a->id);
        $this->assertNull($cell()['seat_number'], 'not visible before send-central');

        $this->actingAs($hq)->postJson('/api/v1/marks/seats/send-central', ['year' => $this->yearId])->assertOk()->assertJsonPath('data.sent', 3);
        $this->assertSame('300001', $cell()['seat_number']);
        $this->actingAs($hq)->postJson('/api/v1/marks/seats/send-central', ['year' => $this->yearId])->assertOk()->assertJsonPath('data.sent', 0);
    }

    public function test_central_generation_is_refused_for_non_diploma_levels_and_for_branch_users(): void
    {
        $this->seatWorld();
        $this->actingAs($this->hqDirector())->postJson('/api/v1/marks/seats/generate-central', ['year' => $this->yearId, 'level' => $this->level(1)->id])->assertStatus(422);
        foreach (['branch_manager', 'branch_exams_officer'] as $role) {
            $this->actingAs($this->branchUser($role))->postJson('/api/v1/marks/seats/generate-central', ['year' => $this->yearId])->assertStatus(403);
        }
        $this->actingAs($this->userWithRole('hq_exams_director'))->postJson('/api/v1/marks/seats/generate-central', ['year' => $this->yearId])->assertStatus(403);
    }

    public function test_pattern_rules_default_validation_and_lock(): void
    {
        $this->seatWorld();
        $hq = $this->hqDirector();
        $url = '/api/v1/marks/seats/pattern';

        $get = $this->actingAs($hq)->getJson("{$url}?year={$this->yearId}&scope=CENTRAL")->assertOk();
        $this->assertTrue($get->json('data.is_default'));
        $this->assertSame('{level}{seq:5}', $get->json('data.pattern'));
        $this->assertSame(0, DB::table('seat_number_patterns')->where('academic_year_id', $this->yearId)->count(), 'reading never writes');

        foreach (['{branch_code}{level}', '{branch_code}{seq:3}{nope}', '{level}{seq:3}', '{branch_code}{seq:3}{seq:2}', '{branch_code} {seq:3}'] as $bad) {
            $this->actingAs($hq)->putJson($url, ['year' => $this->yearId, 'scope' => 'BRANCH', 'pattern' => $bad])->assertStatus(422)->assertJsonValidationErrors('pattern');
        }
        $this->actingAs($hq)->putJson($url, ['year' => $this->yearId, 'scope' => 'CENTRAL', 'pattern' => '{branch_code}{seq:5}'])->assertStatus(422);

        $this->actingAs($hq)->putJson($url, ['year' => $this->yearId, 'scope' => 'BRANCH', 'pattern' => 'S{branch_code}{level}{seq:4}'])->assertOk();
        $this->named($this->branchA, 'أحمد');
        $this->generateSeats($this->branchUser('branch_manager'))->assertOk();
        $this->assertSame('S20110001', DB::table('seat_numbers')->value('seat_number'));

        $this->actingAs($hq)->putJson($url, ['year' => $this->yearId, 'scope' => 'BRANCH', 'pattern' => '{branch_code}{level}{seq:3}'])->assertStatus(422);
        $this->assertSame('S{branch_code}{level}{seq:4}', DB::table('seat_number_patterns')->where('academic_year_id', $this->yearId)->where('scope', 'BRANCH')->value('pattern'));
        // the other scope is still editable
        $this->actingAs($hq)->putJson($url, ['year' => $this->yearId, 'scope' => 'CENTRAL', 'pattern' => 'D{seq:6}'])->assertOk();
    }

    public function test_the_generator_class_is_the_only_writer_of_the_enrollment_mirror(): void
    {
        $writers = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path())) as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.php')
                && preg_match("/update\(\[\s*'seat_number'/", (string) file_get_contents($file->getPathname()))) {
                $writers[] = $file->getFilename();
            }
        }
        $this->assertSame([basename((new \ReflectionClass(SeatNumberGenerator::class))->getFileName())], $writers);
    }

    public function test_central_diploma_numbers_use_level_three_and_a_two_digit_year(): void
    {
        // M-9: confirms the current implementation: level 3 and {year} = the last two digits of the year's start year
        $this->seatWorld();
        $a = $this->named($this->branchA, 'أحمد', 3);
        $hq = $this->hqDirector();
        $this->actingAs($hq)->putJson('/api/v1/marks/seats/pattern', ['year' => $this->yearId, 'scope' => 'CENTRAL', 'pattern' => '{level}{year}{seq:5}'])->assertOk();

        $this->actingAs($hq)->postJson('/api/v1/marks/seats/generate-central', ['year' => $this->yearId])->assertOk()->assertJsonPath('data.issued', 1);
        $this->assertSame('33100001', $this->seatOf($a, 'CENTRAL'));
    }
}
