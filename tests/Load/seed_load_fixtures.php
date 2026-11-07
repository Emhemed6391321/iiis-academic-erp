<?php

/**
 * Feature 004 / T092: builds the load-test fixtures inside a DEDICATED database file.
 *
 *   php tests/Load/seed_load_fixtures.php --db=<path-with-"load"-in-name> [--branches=23] [--per-level=500]
 *        [--subjects=12] [--i-know-this-is-a-copy] [--fresh]
 *
 * What it creates (all through the real services where it matters, so the data is what production code would build):
 *  - migrated schema + base seed when the file is new (or --fresh); on a restored COPY it only runs pending migrations;
 *  - module switch marks_entry opened for THIS database only, a fixture academic year 2031-2032 with the golden rule pack,
 *    and the periods S1_COURSEWORK, P1_COURSEWORK, S1_EXAM, S2_EXAM open for everybody;
 *  - N branches (existing ones first, then LDxx), per-level students and ENROLLED enrollments,
 *    2 branch users per branch, 1 studies-and-exams director, 1 central exams director (password printed at the end);
 *  - for every branch and level up to --subjects entry sheets (S1_COURSEWORK for levels 1-2, P1_COURSEWORK for level 3);
 *  - the "ops" sheets used by scenario S3: S1_EXAM (every branch), S2_EXAM and S1_EXAM-unlock (first 5 branches).
 * It never opens any other database: the path is checked by LoadGuard before the framework boots.
 */

require_once __DIR__ . '/LoadGuard.php';

use Tests\Load\LoadGuard;

$opts = getopt('', ['db:', 'branches::', 'per-level::', 'subjects::', 'i-know-this-is-a-copy', 'fresh']);
$copyFlag = array_key_exists('i-know-this-is-a-copy', $opts);
try {
    $dbPath = LoadGuard::check($opts['db'] ?? getenv('LOAD_DB') ?: '', $copyFlag);
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(2);
}
$nBranches = (int) ($opts['branches'] ?? 23);
$perLevel = (int) ($opts['per-level'] ?? 500);
$nSubjects = (int) ($opts['subjects'] ?? 12);
$fresh = array_key_exists('fresh', $opts);

$root = dirname(__DIR__, 2);
if ($fresh && is_file($dbPath)) {
    foreach (['', '-wal', '-shm'] as $suffix) {
        @unlink($dbPath . $suffix);
    }
}
$isNew = ! is_file($dbPath);
if ($isNew) {
    touch($dbPath);
}

// the framework must see ONLY this database: environment variables win over .env
foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $dbPath] as $k => $v) {
    putenv("{$k}={$v}");
    $_ENV[$k] = $v;
    $_SERVER[$k] = $v;
}
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Department;
use App\Models\OperationalWindow;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Models\User;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Academic\EnrollmentLedger;
use App\Services\Academic\RuleSetVersionService;
use App\Services\Marks\SheetFactory;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$connected = str_replace('\\', '/', (string) DB::connection()->getDatabaseName());
if (strtolower($connected) !== strtolower($dbPath)) {
    fwrite(STDERR, "Refusing to continue: the framework connected to {$connected}, not {$dbPath}." . PHP_EOL);
    exit(2);
}
$say = static fn (string $m) => fwrite(STDOUT, '[seed] ' . $m . PHP_EOL);
$say("database: {$dbPath}");
$t0 = microtime(true);

Artisan::call('migrate', ['--force' => true]);
if (! StudyYear::query()->exists() || ! Role::where("name", "super_admin")->exists()) {
    Artisan::call('db:seed', ['--class' => Database\Seeders\AcademicSystemSeeder::class, '--force' => true]);
}
DB::statement('PRAGMA busy_timeout = 60000');

$password = 'LoadTest#2026';
$hash = Hash::make($password);

// ---- super admin used only inside this script (lifecycle service needs a signed-in actor) -------------------------------
$sa = User::withoutGlobalScopes()->where('email', 'load.root@load.test')->first() ?? User::factory()->create([
    'email' => 'load.root@load.test', 'role_id' => Role::where('name', 'super_admin')->value('id'), 'branch_id' => null,
    'must_change_password' => false, 'password' => $hash,
]);
Auth::login($sa);

// ---- module switch (this database only) ----------------------------------------------------------------------------------
FeatureSwitch::set('marks_entry', true, $sa->id);

// ---- fixture year, rules and periods -----------------------------------------------------------------------------------
$year = AcademicYear::where('code', '2031-2032')->first()
    ?? app(AcademicYearLifecycleService::class)->create(['code' => '2031-2032', 'name' => 'عام 2031-2032', 'start_date' => '2031-09-01', 'end_date' => '2032-06-30']);
$yearId = (int) $year->id;

$builder = new class
{
    use Tests\Support\BuildsRuleSets;

    public function draft(int $yearId): int
    {
        return $this->draftFromFixture($yearId);
    }
};
if (! DB::table('rule_set_versions')->join('rule_sets', 'rule_sets.id', '=', 'rule_set_versions.rule_set_id')->where('rule_sets.academic_year_id', $yearId)->where('rule_set_versions.status', 'PUBLISHED')->exists()) {
    app(RuleSetVersionService::class)->publish(App\Models\RuleSetVersion::findOrFail($builder->draft($yearId)));
}
foreach (['S1_COURSEWORK', 'P1_COURSEWORK', 'S1_EXAM', 'S2_EXAM'] as $period) {
    OperationalWindow::where('academic_year_id', $yearId)->where('period_key', $period)->firstOrFail()
        ->forceFill(['is_active' => true, 'start_at' => now()->subDay(), 'end_at' => now()->addDays(60), 'level_scope' => 'ALL'])->save();
}
$say('year, rules, periods ready');

// ---- branches -----------------------------------------------------------------------------------------------------------
$branches = Branch::query()->orderBy('id')->limit($nBranches)->get()->all();
for ($i = count($branches) + 1; count($branches) < $nBranches; $i++) {
    $code = sprintf('LD%02d', $i);
    $branches[] = Branch::firstOrCreate(['code' => $code], ['name' => "فرع حمل {$i}", 'city' => 'اختبار', 'address' => 'اختبار الحمل', 'phone' => '000', 'email' => "ld{$i}@load.test"]);
}
// seat numbers need an exam-center code (201..320, unique) on every branch
$usedCodes = Branch::query()->whereNotNull('exam_center_code')->pluck('exam_center_code')->all();
$nextCode = 201;
foreach ($branches as $b) {
    if ($b->exam_center_code === null) {
        while (in_array($nextCode, $usedCodes, true)) {
            $nextCode++;
        }
        $b->forceFill(['exam_center_code' => $nextCode])->save();
        $usedCodes[] = $nextCode;
    }
}
$say(count($branches) . ' branches');

// ---- users --------------------------------------------------------------------------------------------------------------
$roleId = fn (string $n) => (int) Role::where('name', $n)->value('id');
$mkUser = function (string $email, string $role, ?int $branchId) use ($hash, $roleId): User {
    return User::withoutGlobalScopes()->where('email', $email)->first() ?? User::factory()->create([
        'email' => $email, 'role_id' => $roleId($role), 'branch_id' => $branchId, 'must_change_password' => false, 'password' => $hash, 'is_active' => true,
    ]);
};
$branchUsers = [];
foreach ($branches as $i => $b) {
    $n = sprintf('%02d', $i + 1);
    $branchUsers[$b->id] = [$mkUser("load.b{$n}.a@load.test", 'branch_manager', $b->id), $mkUser("load.b{$n}.b@load.test", 'branch_exams_officer', $b->id)];
}
$mkUser('load.hq.director@load.test', 'hq_studies_exams_office_director', null);
$mkUser('load.hq.exams@load.test', 'hq_exams_director', null);
$say('users ready');

// ---- students and enrollments -------------------------------------------------------------------------------------------
$levels = StudyYear::orderBy('level_order')->get()->all();
$dept = Department::first() ?? Department::create(['name' => 'الشريعة', 'code' => 'SHR-LD']);
$ledger = app(EnrollmentLedger::class);
$seq = (int) DB::table('students')->where('academic_number', 'like', 'LDACN-%')->count();
$have = DB::table('student_enrollments')->where('academic_year_id', $yearId)->selectRaw('branch_id, study_year_id, count(*) c')->groupBy('branch_id', 'study_year_id')->get()
    ->mapWithKeys(fn ($r) => [$r->branch_id . ':' . $r->study_year_id => (int) $r->c])->all();
$created = 0;
foreach ($branches as $b) {
    foreach ($levels as $lvl) {
        $missing = $perLevel - ($have[$b->id . ':' . $lvl->id] ?? 0);
        if ($missing <= 0) {
            continue;
        }
        DB::transaction(function () use ($missing, $b, $lvl, $dept, $yearId, $ledger, &$seq, &$created): void {
            for ($k = 0; $k < $missing; $k++) {
                $seq++;
                $nid = '9' . str_pad((string) $seq, 11, '0', STR_PAD_LEFT);
                $student = Student::create([
                    'first_name' => 'طالب', 'father_name' => 'أب', 'grandfather_name' => 'جد', 'family_name' => 'ح' . $seq,
                    'mother_name' => 'أم', 'national_id' => $nid, 'birth_date' => '2005-01-01', 'birth_place' => 'طرابلس',
                    'gender' => 'MALE', 'nationality' => 'ليبي', 'nationality_category' => 'LIBYAN',
                    'phone' => '091' . substr($nid, 4, 7), 'guardian_phone' => '092' . substr($nid, 4, 7),
                    'branch_id' => $b->id, 'current_study_year_id' => $lvl->id, 'enrolled_academic_year_id' => $yearId, 'academic_year_id' => $yearId,
                    'department_id' => $dept->id, 'academic_status' => 'ENROLLED_ACTIVE', 'study_type' => $seq % 20 === 0 ? 'INTISAB' : 'REGULAR',
                    'is_archived' => false, 'academic_number' => 'LDACN-' . $nid,
                ]);
                $ledger->create([
                    'student_id' => $student->id, 'academic_year_id' => $yearId, 'study_year_id' => $lvl->id, 'branch_id' => $b->id,
                    'enrollment_type' => $seq % 20 === 0 ? 'INTISAB' : 'REGULAR', 'source' => 'MANUAL', 'department_id' => $dept->id,
                ], false);
                $created++;
            }
        });
    }
    $say("branch {$b->code}: enrollments done (total created so far {$created})");
}

// ---- sheets -------------------------------------------------------------------------------------------------------------
$factory = app(SheetFactory::class);
$subjectsByLevel = [];
foreach ($levels as $lvl) {
    $subjectsByLevel[$lvl->id] = Subject::where('study_year_id', $lvl->id)->whereNotNull('official_code')->orderBy('id')->limit($nSubjects)->pluck('id')->all();
}
$sheets = 0;
foreach ($branches as $bi => $b) {
    $actor = $branchUsers[$b->id][0];
    Auth::login($actor);
    foreach ($levels as $lvl) {
        $period = $lvl->level_order >= 3 ? 'P1_COURSEWORK' : 'S1_COURSEWORK';
        foreach ($subjectsByLevel[$lvl->id] as $subjectId) {
            $factory->open($actor, $b->id, ['academic_year_id' => $yearId, 'study_level_id' => $lvl->id, 'subject_id' => $subjectId, 'period_key' => $period, 'round' => 'FIRST']);
            $sheets++;
        }
    }
    $l1 = $levels[0]->id;
    $s = $subjectsByLevel[$l1];
    $ops = [['S1_EXAM', $s[0] ?? null]];
    if ($bi < 5) {
        $ops[] = ['S2_EXAM', $s[1] ?? null];
        $ops[] = ['S1_EXAM', $s[2] ?? null];
    }
    foreach ($ops as [$period, $subjectId]) {
        if ($subjectId) {
            $factory->open($actor, $b->id, ['academic_year_id' => $yearId, 'study_level_id' => $l1, 'subject_id' => $subjectId, 'period_key' => $period, 'round' => 'FIRST']);
            $sheets++;
        }
    }
    $say("branch {$b->code}: sheets done ({$sheets})");
}
Auth::logout();

DB::statement('PRAGMA wal_checkpoint(TRUNCATE)');
$say(sprintf('done in %.1fs: %d marks, %d sheets, %d enrollments, year id %d, password for every load.* user: %s',
    microtime(true) - $t0, DB::table('marks')->count(), DB::table('mark_sheets')->count(), DB::table('student_enrollments')->where('academic_year_id', $yearId)->count(), $yearId, $password));
