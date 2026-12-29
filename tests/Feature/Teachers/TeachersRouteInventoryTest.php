<?php

namespace Tests\Feature\Teachers;

use App\Models\Branch;
use App\Models\Permission;
use App\Models\Teachers\ReserveDuty;
use App\Models\Teachers\TeacherAttendance;
use App\Models\Teachers\TeacherDocument;
use App\Models\Teachers\TeacherMovement;
use App\Models\Teachers\TeacherNote;
use App\Models\Teachers\TeacherQualification;
use App\Models\Teachers\TeacherSubstitution;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Constitution III for feature 010. Walks EVERY route of /api/v1/teachers and /teachers: a user of another branch who holds all the
 * department's permissions neither reads nor changes anything of branch A; a user without the permission gets 403; a closed module 423.
 * A new route fails here until it is listed in requests().
 */
class TeachersRouteInventoryTest extends TeachersTestCase
{
    private const TABLES = [
        'teachers', 'teacher_postings', 'teacher_movements', 'teacher_qualifications', 'teacher_documents', 'teacher_notes', 'teaching_periods', 'teaching_classes',
        'teaching_assignments', 'timetable_entries', 'teacher_reserve_duties', 'teacher_attendance', 'teacher_substitutions', 'teacher_visits',
    ];

    /** @var array<string, mixed> ids of branch A's records */
    private array $a = [];

    protected function setUp(): void
    {
        parent::setUp();
        $user = $this->hq();
        $periods = $this->periods();
        $teacher = $this->teacher(null, ['full_name' => 'سالم المحجوب', 'identity_number' => '119850777777', 'phone' => '0917777777']);
        $other = $this->teacher(null, ['full_name' => 'خالد المحجوب']);
        $class = $this->teachingClass(null, ['name' => 'فصل المحجوب']);
        $assignment = $this->assignment($teacher, $class);
        $lesson = $this->lesson($assignment, 1, $periods[1]);
        $scope = ['branch_id' => $this->branchA->id, 'academic_year_id' => $this->year->id];
        TeacherAttendance::create($scope + ['teacher_id' => $teacher->id, 'record_date' => '2027-02-01', 'status' => 'ABSENT', 'recorded_by' => $user->id]);
        $this->a = [
            'teacher' => $teacher->id, 'other' => $other->id, 'class' => $class->id, 'assignment' => $assignment->id, 'lesson' => $lesson->id, 'period' => $periods[2]->id,
            'reserve' => ReserveDuty::create($scope + ['teacher_id' => $other->id, 'weekday' => 1, 'teaching_period_id' => $periods[1]->id, 'started_on' => '2026-09-01'])->id,
            'substitution' => TeacherSubstitution::create($scope + [
                'record_date' => '2027-02-01', 'timetable_entry_id' => $lesson->id, 'teaching_period_id' => $periods[1]->id,
                'absent_teacher_id' => $teacher->id, 'substitute_teacher_id' => $other->id, 'created_by' => $user->id,
            ])->id,
            'qualification' => TeacherQualification::create(['teacher_id' => $teacher->id, 'kind' => 'DEGREE', 'degree_level' => 'MASTER', 'title' => 'ماجستير المحجوب'])->id,
            'document' => TeacherDocument::create(['teacher_id' => $teacher->id, 'doc_type' => 'CV', 'vault_path' => 'secure/none.enc', 'mime' => 'application/pdf', 'uploaded_by' => $user->id])->id,
            'note' => TeacherNote::create(['teacher_id' => $teacher->id, 'kind' => 'GENERAL', 'body' => 'ملاحظة المحجوب', 'author_id' => $user->id])->id,
        ];
        $this->a['visit'] = \App\Models\Teachers\TeacherVisit::create(['kind' => 'TECHNICAL', 'branch_id' => $this->branchA->id, 'teacher_id' => $teacher->id, 'visit_date' => '2027-01-20', 'supervisor_name' => 'موجه المحجوب',
            'rating' => 'GOOD', 'findings' => 'ملاحظات المحجوب', 'created_by' => $user->id])->id;
        $third = Branch::create(['name' => 'فرع ثالث', 'code' => '77', 'city' => 'سبها']);
        $this->a['movement'] = TeacherMovement::create([
            'movement_number' => 'TM-90001', 'teacher_id' => $teacher->id, 'type' => 'TRANSFER', 'from_branch_id' => $this->branchA->id, 'to_branch_id' => $third->id,
            'reason' => 'سبب المحجوب', 'status' => 'PENDING_CENTRAL', 'requested_by' => $user->id, 'requesting_branch_id' => $this->branchA->id,
        ])->id;
    }

    /** "METHOD uri" => [values of the uri's parameters, body or query]. A route with parameters must answer 404 to another branch. */
    private function requests(): array
    {
        $a = $this->a;
        $t = ['id' => $a['teacher']];
        $branch = ['branch_id' => $this->branchA->id];
        $day = $branch + ['date' => '2027-02-01'];
        $why = ['reason' => 'محاولة من فرع آخر'];
        $decision = ['decision' => 'approve', 'notes' => 'محاولة من فرع آخر'];
        $teacher = [
            'full_name' => 'اسم آخر تماماً', 'gender' => 'MALE', 'birth_date' => '1985-03-10', 'nationality' => 'ليبي', 'identity_number' => '119850888888', 'phone' => '0911111111',
            'job_title' => 'TEACHER', 'contract_type' => 'APPOINTED', 'service_start_date' => '2015-09-01',
        ];
        $api = [
            'GET overview' => [[], $branch], 'GET reports/{key}' => [['key' => 'teachers'], $branch], 'GET reports/{key}/export' => [['key' => 'teachers'], $branch],
            'GET settings' => [[], []], 'PUT settings' => [[], []],
            'GET movements' => [[], ['box' => 'all'] + $branch], 'GET movements/lookup' => [[], ['identity_number' => '119850777777']],
            'POST movements' => [[], ['type' => 'TRANSFER', 'teacher_id' => $a['other'], 'to_branch_id' => $this->branchB->id] + $why],
            'POST movements/{id}/decide' => [['id' => $a['movement']], $decision], 'POST movements/{id}/receive' => [['id' => $a['movement']], $decision],
            'POST movements/{id}/cancel' => [['id' => $a['movement']], $why],
            'GET periods' => [[], $branch], 'PUT periods' => [[], $branch + ['items' => [['period_no' => 1, 'start_time' => '07:00', 'end_time' => '07:30', 'is_active' => true]]]],
            'GET classes' => [[], $branch], 'POST classes' => [[], $branch + ['study_year_id' => $this->level()->id, 'name' => 'فصل دخيل', 'gender_type' => 'MALE']],
            'PUT classes/{id}' => [['id' => $a['class']], ['study_year_id' => $this->level()->id, 'name' => 'فصل دخيل', 'gender_type' => 'MALE', 'is_active' => true]],
            'GET assignments' => [[], $branch],
            'POST assignments' => [[], ['teaching_class_id' => $a['class'], 'course_id' => $this->course()->id, 'teacher_id' => $a['other'], 'weekly_periods' => 2]],
            'PUT assignments/{id}' => [['id' => $a['assignment']], ['weekly_periods' => 5]], 'POST assignments/{id}/end' => [['id' => $a['assignment']], $why],
            'POST assignments/{id}/replace' => [['id' => $a['assignment']], ['teacher_id' => $a['other']] + $why],
            'GET timetable' => [[], $branch + ['view' => 'class', 'id' => $a['class']]],
            'GET timetable/slot-options' => [[], ['class_id' => $a['class'], 'weekday' => 2, 'period_id' => $a['period']]],
            'POST timetable' => [[], ['assignment_id' => $a['assignment'], 'weekday' => 2, 'period_id' => $a['period']]],
            'POST timetable/{id}/end' => [['id' => $a['lesson']], $why],
            'GET reserves' => [[], $branch], 'POST reserves' => [[], $branch + ['teacher_id' => $a['other'], 'weekday' => 2, 'period_id' => $a['period']]],
            'POST reserves/{id}/end' => [['id' => $a['reserve']], []],
            'GET attendance' => [[], $day], 'POST attendance' => [[], $day + ['items' => [['teacher_id' => $a['teacher'], 'status' => 'PRESENT']]]],
            'GET attendance/month' => [[], $branch + ['month' => '2027-02']],
            'GET substitutions' => [[], $day], 'GET substitutions/candidates' => [[], ['entry_id' => $a['lesson'], 'date' => '2027-02-01']],
            'POST substitutions' => [[], ['entry_id' => $a['lesson'], 'date' => '2027-02-01', 'teacher_id' => $a['other']]],
            'PUT substitutions/{id}' => [['id' => $a['substitution']], ['status' => 'DONE']],
            'GET import/template' => [[], []], 'POST import/check' => [[], []], 'POST import' => [[], []],
            'GET export' => [[], $branch], 'GET identity-check' => [[], ['nationality' => 'ليبي', 'identity_number' => '119850777777']],
            'GET ' => [[], $branch], 'POST ' => [[], ['identity_number' => '119850777777'] + $teacher + $branch],
            'GET {id}' => [$t, []], 'PUT {id}' => [$t, $teacher + $why], 'POST {id}/verify' => [$t, []],
            'POST {id}/end-service' => [$t, ['end_reason' => 'RESIGNATION', 'ended_on' => '2027-02-01'] + $why],
            'POST {id}/reinstate' => [$t, ['branch_id' => $this->branchB->id, 'job_title' => 'TEACHER', 'contract_type' => 'APPOINTED', 'start_date' => '2027-02-01'] + $why],
            'GET {id}/log' => [$t, []],
            'POST {id}/qualifications' => [$t, ['kind' => 'DEGREE', 'degree_level' => 'MASTER', 'title' => 'دخيل']],
            'PUT {id}/qualifications/{item}' => [$t + ['item' => $a['qualification']], ['kind' => 'DEGREE', 'degree_level' => 'MASTER', 'title' => 'دخيل']],
            'POST {id}/qualifications/{item}/cancel' => [$t + ['item' => $a['qualification']], $why],
            'POST {id}/documents' => [$t, []], 'GET {id}/documents/{item}' => [$t + ['item' => $a['document']], []],
            'POST {id}/notes' => [$t, ['kind' => 'GENERAL', 'body' => 'دخيل']], 'POST {id}/notes/{item}/cancel' => [$t + ['item' => $a['note']], $why],
        ];
        $pages = [
            'GET ' => [[], $branch], 'GET reports' => [[], []], 'GET reports/{key}' => [['key' => 'teachers'], $branch], 'GET reports/{key}/print' => [['key' => 'teachers'], $branch],
            'GET settings' => [[], $branch], 'GET list' => [[], $branch], 'GET new' => [[], []], 'GET import' => [[], []],
            'GET {id}' => [$t, []], 'GET {id}/edit' => [$t, []], 'GET {id}/print' => [$t, []], 'GET {id}/card' => [$t, []], 'POST {id}/card/photo' => [$t, []],
            'GET movements' => [[], ['teacher_id' => $a['teacher'], 'type' => 'TRANSFER']], 'GET movements/{id}/print' => [['id' => $a['movement']], []],
            'GET visits' => [[], $branch], 'GET visits/new' => [[], $branch], 'GET visits/{id}' => [['id' => $a['visit']], []], 'GET visits/{id}/print' => [['id' => $a['visit']], []], 'GET visits/{id}/file' => [['id' => $a['visit']], []],
            'POST visits' => [[], $branch + ['kind' => 'TECHNICAL', 'teacher_id' => $a['teacher'], 'visit_date' => '2027-01-20', 'supervisor_name' => 'دخيل', 'rating' => 'GOOD', 'findings' => 'دخيل']],
            'POST visits/{id}/cancel' => [['id' => $a['visit']], $why],
            'GET classes' => [[], $branch], 'GET timetable' => [[], $branch + ['view' => 'class', 'id' => $a['class']]],
            'GET timetable/print' => [[], $branch + ['view' => 'class', 'id' => $a['class']]],
            'GET reserves' => [[], $branch], 'GET reserves/print' => [[], $branch], 'GET attendance' => [[], $day], 'GET attendance/print' => [[], $branch + ['month' => '2027-02']],
            'GET substitutions' => [[], $day], 'GET substitutions/print' => [[], $day],
        ];
        $out = [];
        foreach (['api/v1/teachers' => $api, 'teachers' => $pages] as $prefix => $list) {
            foreach ($list as $key => $request) {
                [$method, $uri] = explode(' ', $key, 2);
                $out[$method . ' ' . rtrim($prefix . '/' . $uri, '/')] = $request;
            }
        }

        return $out;
    }

    /** @return array<string, LaravelRoute> */
    private function departmentRoutes(): array
    {
        $out = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (preg_match('#^(api/v1/)?teachers(/|$)#', $route->uri())) {
                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $out[$method . ' ' . $route->uri()] = $route;
                }
            }
        }

        return $out;
    }

    private function send(string $key, array $request)
    {
        [$method, $uri] = explode(' ', $key, 2);
        [$parameters, $data] = $request;
        foreach ($parameters as $name => $value) {
            $uri = str_replace('{' . $name . '}', (string) $value, $uri);
        }
        $this->app['cache']->flush(); // the rate limits of the group are not what is tested here

        return $method === 'GET' ? $this->getJson('/' . $uri . '?' . http_build_query($data)) : $this->json($method, '/' . $uri, $data);
    }

    /** Everything stored about branch A's teachers, as text. */
    private function stored(): string
    {
        return json_encode(array_map(fn ($t) => DB::table($t)->orderBy('id')->get(), array_combine(self::TABLES, self::TABLES)));
    }

    public function test_every_route_is_listed_and_carries_the_module_lock_and_a_permission(): void
    {
        $routes = $this->departmentRoutes();
        $this->assertEqualsCanonicalizing(array_keys($routes), array_keys($this->requests()));
        foreach ($routes as $key => $route) {
            $middleware = $route->gatherMiddleware();
            $this->assertContains('module.closed:teachers_affairs', $middleware, $key);
            $this->assertContains('auth', array_map(fn ($m) => is_string($m) ? explode(':', $m)[0] : '', $middleware), $key);
            $this->assertNotEmpty(preg_grep('/^permission:teachers\./', array_filter($middleware, 'is_string')), $key);
            $this->assertStringNotContainsString('DELETE', $key);
            $this->assertTrue(method_exists($route->getControllerClass(), $route->getActionMethod()), $key . ' has no controller method');
        }
    }

    public function test_another_branch_with_every_permission_reads_and_changes_nothing(): void
    {
        $before = $this->stored();
        $this->actingAs($this->userWith(Permission::query()->where('module', 'teachers')->where('code', '!=', 'teachers.settings')->pluck('code')->all(), $this->branchB));
        $problems = [];
        foreach ($this->requests() as $key => $request) {
            $response = $this->send($key, $request);
            $status = $response->getStatusCode();
            $body = $response->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
            if ($status >= 500) {
                $problems[] = "$key: $status " . mb_substr($body, 0, 200);
            }
            if ($request[0] !== [] && ! isset($request[0]['key']) && $status !== 404) {
                $problems[] = "$key: $status instead of 404 " . mb_substr($body, 0, 200);
            }
            $text = json_encode(json_decode($body), JSON_UNESCAPED_UNICODE) . $body;
            foreach (['المحجوب', '0917777777'] as $secret) {
                if (str_contains($text, $secret)) {
                    $problems[] = "$key: shows «{$secret}» of the other branch";
                }
            }
            $after = $this->stored();
            if ($after !== $before && ! in_array($key, ['PUT api/v1/teachers/periods', 'POST api/v1/teachers/classes'], true)) {
                $problems[] = "$key: changed a record";
            }
            $before = $after;
        }
        $this->assertSame([], $problems, implode("\n", $problems));

        // The two writes that carry a branch id work on the user's own branch whatever the request says.
        $this->assertSame('08:00', DB::table('teaching_periods')->where('branch_id', $this->branchA->id)->where('period_no', 1)->value('start_time'));
        $this->assertSame(0, DB::table('teaching_classes')->where('branch_id', $this->branchA->id)->where('name', 'فصل دخيل')->count());
    }

    public function test_a_user_without_the_permission_is_refused_everywhere_and_a_closed_module_locks_everything(): void
    {
        $this->actingAs($this->userWithRole('branch_registrar', $this->branchA));
        foreach ($this->requests() as $key => $request) {
            $this->assertSame(403, $this->send($key, $request)->getStatusCode(), $key);
        }

        FeatureSwitch::set('teachers_affairs', false);
        $this->actingAs($this->staff());
        foreach ($this->requests() as $key => $request) {
            $this->assertSame(423, $this->send($key, $request)->getStatusCode(), $key);
        }
    }
}
