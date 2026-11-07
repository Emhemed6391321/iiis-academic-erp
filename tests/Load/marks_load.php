<?php

/**
 * Feature 004 / T092-T094: load harness and oracle for grade entry (release gate, research R6).
 *
 *   php tests/Load/marks_load.php --db=<dedicated "load" sqlite file> [--i-know-this-is-a-copy] [--gate]
 *        [--scenarios=S1,S2,S3,S4,S5] [--servers=4] [--port=8710] [--year=2031-2032]
 *        [--s1-seconds=600] [--s2-rounds=10] [--s3-seconds=600] [--s4-rounds=3] [--s5-rounds=10]
 *        [--s1-cells=40] [--s2-cells=60] [--users=46] [--report=<file.md>] [--no-servers --base-url=http://host:port]
 *
 * It starts N `php -S` workers (tests/Load/server_router.php) bound to the dedicated database, logs 2 users per branch in
 * through the real login form (real sessions), drives the API from fibers over curl_multi, keeps a client-side ledger of
 * every cell it changed, then runs the oracle (100% of cells, audit:verify-chain, audit entry count, seat uniqueness,
 * approval consistency) and writes the report. Fixtures come from seed_load_fixtures.php. See tests/Load/README.md.
 *
 * Exit code: 0 = every executed scenario passed its gate thresholds, 1 = a threshold or the oracle failed, 2 = refused/setup error.
 * Without --gate the run is a DEV RUN: the report says so and its numbers are not release evidence.
 */

require_once __DIR__ . '/LoadGuard.php';

use Tests\Load\LoadGuard;

// ===================================================================================================================
// options and safety guard (before anything is opened)
// ===================================================================================================================
$opts = getopt('', ['db:', 'i-know-this-is-a-copy', 'gate', 'scenarios::', 'servers::', 'port::', 'year::', 's1-seconds::', 's2-rounds::',
    's3-seconds::', 's4-rounds::', 's5-rounds::', 's1-cells::', 's2-cells::', 'users::', 'report::', 'no-servers', 'base-url::']);
$copyFlag = array_key_exists('i-know-this-is-a-copy', $opts);
try {
    $dbPath = LoadGuard::check($opts['db'] ?? getenv('LOAD_DB') ?: '', $copyFlag);
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(2);
}
if (! is_file($dbPath)) {
    fwrite(STDERR, "Database file not found: {$dbPath}. Run tests/Load/seed_load_fixtures.php first.\n");
    exit(2);
}
$root = dirname(__DIR__, 2);
$cfg = [
    'gate' => array_key_exists('gate', $opts),
    'scenarios' => array_map('strtoupper', array_filter(explode(',', (string) ($opts['scenarios'] ?? 'S1,S2,S3,S4,S5')))),
    'servers' => max(1, (int) ($opts['servers'] ?? 4)),
    'port' => (int) ($opts['port'] ?? 8710),
    'year' => (string) ($opts['year'] ?? '2031-2032'),
    's1_seconds' => (int) ($opts['s1-seconds'] ?? 600),
    's2_rounds' => (int) ($opts['s2-rounds'] ?? 10),
    's3_seconds' => (int) ($opts['s3-seconds'] ?? 600),
    's4_rounds' => (int) ($opts['s4-rounds'] ?? 3),
    's5_rounds' => (int) ($opts['s5-rounds'] ?? 10),
    's1_cells' => (int) ($opts['s1-cells'] ?? 40),
    's2_cells' => (int) ($opts['s2-cells'] ?? 60),
    'users' => (int) ($opts['users'] ?? 46),
    'no_servers' => array_key_exists('no-servers', $opts),
    'base_url' => (string) ($opts['base-url'] ?? ''),
];
if ($cfg['gate'] && ($cfg['s1_seconds'] < 600 || $cfg['s3_seconds'] < 600 || $cfg['s2_rounds'] < 10 || $cfg['users'] < 46 || $cfg['s1_cells'] < 40 || $cfg['s2_cells'] < 60 || count($cfg['scenarios']) < 5)) {
    fwrite(STDERR, "--gate requires the full profile: 46 users, S1/S3 600 s, S2 10 rounds, 40/60 cells, all five scenarios.\n");
    exit(2);
}
$stateDir = sys_get_temp_dir() . '/marks_load_state_' . getmypid();
@mkdir($stateDir, 0777, true);
$reportPath = (string) ($opts['report'] ?? $root . '/specs/004-grade-entry-approval/load-report-' . date('Y-m-d') . '.md');

// ===================================================================================================================
// small helpers
// ===================================================================================================================
function out(string $m): void
{
    fwrite(STDOUT, '[' . date('H:i:s') . '] ' . $m . PHP_EOL);
}

/** nearest-rank percentile of a list of seconds */
function pct(array $v, float $p): float
{
    if ($v === []) {
        return 0.0;
    }
    sort($v);
    $i = (int) max(0, min(count($v) - 1, ceil($p / 100 * count($v)) - 1));

    return (float) $v[$i];
}

function uuid4(): string
{
    $d = random_bytes(16);
    $d[6] = chr(ord($d[6]) & 0x0f | 0x40);
    $d[8] = chr(ord($d[8]) & 0x3f | 0x80);

    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
}

function money(float $v): string
{
    return number_format($v, 2, '.', '');
}

// ===================================================================================================================
// fiber scheduler over curl_multi
// ===================================================================================================================
final class Loop
{
    private static $mh = null;

    /** @var array<int, array{0: Fiber, 1: CurlHandle, 2: array}> */
    private static array $handles = [];

    private static array $ready = [];

    private static array $sleepers = [];

    public static int $requests = 0;

    /** @var array<int, array<string, string>> per-user cookie jar (user id => name => value) */
    public static array $jars = [];

    public static function spawn(Closure $fn): void
    {
        $f = new Fiber(function () use ($fn): void {
            try {
                $fn();
            } catch (Throwable $e) {
                Stats::crash($e);
            }
        });
        self::$ready[] = [$f, null, true];
    }

    /** @return array{status:int, json:?array, ms:float, err:string, body:string} */
    public static function http(array $user, string $method, string $path, ?array $json = null, array $form = null, float $timeout = 120.0): array
    {
        $ch = curl_init($user['base'] . $path);
        $headers = ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'];
        $opts = [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => (int) $timeout, CURLOPT_CONNECTTIMEOUT => 30, CURLOPT_ENCODING => '',
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HEADERFUNCTION => function ($c, string $h) use ($user): int {
                if (stripos($h, 'set-cookie:') === 0 && preg_match('/^set-cookie:\s*([^=;\s]+)=([^;]*)/i', $h, $m)) {
                    if ($m[2] === '' || $m[2] === 'deleted') {
                        unset(self::$jars[$user['id']][$m[1]]);
                    } else {
                        self::$jars[$user['id']][$m[1]] = $m[2];
                    }
                }

                return strlen($h);
            },
        ];
        $jar = self::$jars[$user['id']] ?? [];
        if ($jar) {
            $opts[CURLOPT_COOKIE] = implode('; ', array_map(fn ($k, $v) => $k . '=' . $v, array_keys($jar), $jar));
        }
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = json_encode($json);
        } elseif ($form !== null) {
            $opts[CURLOPT_POSTFIELDS] = http_build_query($form);
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        self::$requests++;

        return Fiber::suspend(['req' => $ch]);
    }

    public static function sleep(float $seconds): void
    {
        Fiber::suspend(['sleep' => microtime(true) + $seconds]);
    }

    public static function sleepUntil(float $t): void
    {
        Fiber::suspend(['sleep' => $t]);
    }

    public static function run(): void
    {
        self::$mh ??= curl_multi_init();
        while (self::$ready || self::$handles || self::$sleepers) {
            while ($item = array_shift(self::$ready)) {
                self::step($item[0], $item[1], $item[2]);
            }
            $now = microtime(true);
            foreach (self::$sleepers as $k => [$wake, $f]) {
                if ($wake <= $now) {
                    unset(self::$sleepers[$k]);
                    self::$ready[] = [$f, null, false];
                }
            }
            if (self::$ready) {
                continue;
            }
            if (self::$handles) {
                do {
                    $st = curl_multi_exec(self::$mh, $running);
                } while ($st === CURLM_CALL_MULTI_PERFORM);
                while ($info = curl_multi_info_read(self::$mh)) {
                    $ch = $info['handle'];
                    $id = (int) $ch;
                    [$fiber] = self::$handles[$id];
                    $body = (string) curl_multi_getcontent($ch);
                    $resp = [
                        'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'ms' => (float) curl_getinfo($ch, CURLINFO_TOTAL_TIME),
                        'err' => $info['result'] !== CURLE_OK ? curl_strerror($info['result']) : '', 'body' => $body,
                        'json' => ($j = json_decode($body, true)) && is_array($j) ? $j : null,
                    ];
                    curl_multi_remove_handle(self::$mh, $ch);
                    curl_close($ch);
                    unset(self::$handles[$id]);
                    self::$ready[] = [$fiber, $resp, false];
                }
                if (! self::$ready) {
                    curl_multi_select(self::$mh, 0.02);
                }
            } elseif (self::$sleepers) {
                $next = min(array_column(self::$sleepers, 0));
                usleep((int) max(1000, min(100000, ($next - microtime(true)) * 1e6)));
            }
        }
    }

    private static function step(Fiber $f, mixed $val, bool $start): void
    {
        $r = $start ? $f->start() : $f->resume($val);
        if ($f->isTerminated() || $r === null) {
            return;
        }
        if (isset($r['req'])) {
            self::$handles[(int) $r['req']] = [$f, $r['req']];
            curl_multi_add_handle(self::$mh, $r['req']);
        } elseif (isset($r['sleep'])) {
            self::$sleepers[] = [$r['sleep'], $f];
        }
    }
}

// ===================================================================================================================
// per-scenario statistics
// ===================================================================================================================
final class Stats
{
    public static array $crashes = [];

    public static function crash(Throwable $e): void
    {
        self::$crashes[] = get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine();
    }

    /** @var array<string, float[]> kind => latencies in seconds */
    public array $lat = [];

    /** @var array<string, int> "kind:status" => count */
    public array $codes = [];

    public array $notes = [];

    public int $requests = 0;

    public function add(string $kind, array $resp): void
    {
        $this->requests++;
        $this->lat[$kind][] = $resp['ms'];
        $k = $kind . ':' . ($resp['status'] ?: 'transport:' . $resp['err']);
        $this->codes[$k] = ($this->codes[$k] ?? 0) + 1;
        if (($resp['status'] < 200 || $resp['status'] >= 300) && ! isset($this->samples[$k])) {
            $this->samples[$k] = substr(preg_replace('/\s+/', ' ', $resp['body'] ?: $resp['err']), 0, 1200);
        }
    }

    /** @var array<string, string> first failing response body per kind:status */
    public array $samples = [];

    public function count(string $kind, int ...$statuses): int
    {
        $n = 0;
        foreach ($this->codes as $k => $c) {
            [$kk, $st] = explode(':', $k, 2);
            if ($kk === $kind && in_array((int) $st, $statuses, true)) {
                $n += $c;
            }
        }

        return $n;
    }

    public function total(string $kind): int
    {
        return count($this->lat[$kind] ?? []);
    }

    /** requests of this kind whose status is not one of the accepted ones */
    public function errors(string $kind, int ...$ok): int
    {
        $n = 0;
        foreach ($this->codes as $k => $c) {
            [$kk, $st] = explode(':', $k, 2);
            if ($kk === $kind && ! in_array((int) $st, $ok, true)) {
                $n += $c;
            }
        }

        return $n;
    }

    public function summary(string $kind): array
    {
        $v = $this->lat[$kind] ?? [];

        return ['n' => count($v), 'p50' => pct($v, 50), 'p95' => pct($v, 95), 'p99' => pct($v, 99), 'max' => $v ? max($v) : 0.0];
    }
}

// ===================================================================================================================
// client-side ledger
// ===================================================================================================================
final class Ledger
{
    /** @var array<int, array{0: ?string, 1: string, 2: int}> mark id => [value, status, version]; absent = pristine (null, EMPTY, 1) */
    public array $cells = [];

    /** @var array<int, array{old: array, new: array}> outcome unknown (transport error): either state is accepted */
    public array $uncertain = [];

    public int $changes = 0;

    public int $uncertainChanges = 0;

    public function get(int $id): array
    {
        return $this->cells[$id] ?? [null, 'EMPTY', 1];
    }

    public static function same(?string $a, ?string $b): bool
    {
        return ($a === null && $b === null) || ($a !== null && $b !== null && abs((float) $a - (float) $b) < 0.0001);
    }

    /** @param array<int, array{0:int,1:?string,2:string}> $sent [mark_id, value, status] */
    public function applySaved(array $sent, array $returned): void
    {
        $versions = [];
        foreach ($returned as $c) {
            $versions[(int) $c['mark_id']] = (int) $c['version'];
        }
        foreach ($sent as [$id, $value, $status]) {
            $old = $this->get($id);
            $wasUncertain = isset($this->uncertain[$id]);
            if (! self::same($old[0], $value) || $old[1] !== $status) {
                $wasUncertain ? $this->uncertainChanges++ : $this->changes++;
            }
            unset($this->uncertain[$id]);
            $this->cells[$id] = [$value, $status, $versions[$id] ?? ($old[2] + 1)];
        }
    }

    public function markUncertain(array $sent): void
    {
        foreach ($sent as [$id, $value, $status]) {
            $old = $this->get($id);
            $this->uncertain[$id] = ['old' => $old, 'new' => [$value, $status]];
        }
    }

    /** a read of the server state (409 body or GET) is authoritative for that cell */
    public function observe(int $id, ?string $value, string $status, int $version): void
    {
        unset($this->uncertain[$id]);
        $this->cells[$id] = [$value, $status, $version];
    }
}

// ===================================================================================================================
// setup: database (read only), servers, users and sessions
// ===================================================================================================================
$pdo = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA busy_timeout = 60000');
$q = static fn (string $sql, array $args = []): array => (function () use ($pdo, $sql, $args) {
    $st = $pdo->prepare($sql);
    $st->execute($args);

    return $st->fetchAll();
})();
$scalar = static fn (string $sql, array $args = []) => (function () use ($q, $sql, $args) {
    $r = $q($sql, $args);

    return $r ? array_values($r[0])[0] : null;
})();

$year = $q('select id from academic_years where code = ?', [$cfg['year']])[0]['id'] ?? null;
if (! $year) {
    fwrite(STDERR, "Fixture year {$cfg['year']} not found in the database; run seed_load_fixtures.php.\n");
    exit(2);
}
$year = (int) $year;
$level1 = (int) $scalar('select id from study_years where level_order = 1');
$branches = $q("select distinct b.id, b.code from branches b join users u on u.branch_id = b.id where u.email like 'load.b%@load.test' order by b.id");
$userRows = $q("select u.id, u.email, u.branch_id, r.name role from users u join roles r on r.id = u.role_id where u.email like 'load.%@load.test' and u.email != 'load.root@load.test' order by u.email");

$servers = [];
$baseUrls = [];
if ($cfg['no_servers']) {
    $baseUrls = [rtrim($cfg['base_url'], '/')];
    out('using an existing server at ' . $baseUrls[0] . ' (you are responsible for its database binding)');
} else {
    $env = getenv() + [];
    $env += ['LOAD_DB' => $dbPath];
    $env['LOAD_DB'] = $dbPath;
    $env['DB_DATABASE'] = $dbPath;
    $env['DB_CONNECTION'] = 'sqlite';
    $env['LOAD_STATE_DIR'] = $stateDir;
    $env['LOAD_COPY_FLAG'] = $copyFlag ? '1' : '0';
    $env['APP_ENV'] = $env['APP_ENV'] ?? 'local';
    for ($i = 0; $i < $cfg['servers']; $i++) {
        $port = $cfg['port'] + $i;
        $cmd = [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $root . '/public', __DIR__ . '/server_router.php'];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $stateDir . "/server{$port}.out", 'a'], 2 => ['file', $stateDir . "/server{$port}.err", 'a']], $pipes, $root, $env);
        if (! is_resource($proc)) {
            fwrite(STDERR, "cannot start php -S on {$port}\n");
            exit(2);
        }
        $servers[] = ['proc' => $proc, 'pipes' => $pipes, 'port' => $port];
        $baseUrls[] = "http://127.0.0.1:{$port}";
    }
}
$stopServers = static function () use (&$servers): void {
    foreach ($servers as $s) {
        foreach ($s['pipes'] as $p) {
            @fclose($p);
        }
        $status = proc_get_status($s['proc']);
        if ($status['running']) {
            if (PHP_OS_FAMILY === 'Windows') {
                @exec('taskkill /F /T /PID ' . (int) $status['pid'] . ' 2>NUL');
            } else {
                proc_terminate($s['proc']);
            }
        }
        @proc_close($s['proc']);
    }
    $servers = [];
};
register_shutdown_function($stopServers);

// wait until every server answers /up (this boots the framework, so the router's database-binding check has passed)
foreach ($baseUrls as $b) {
    $ok = false;
    for ($i = 0; $i < 60 && ! $ok; $i++) {
        $ch = curl_init($b . '/up');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
        curl_exec($ch);
        $ok = curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
        curl_close($ch);
        $ok || usleep(500000);
    }
    if (! $ok) {
        fwrite(STDERR, "server {$b} did not come up; see {$stateDir}\n");
        $stopServers();
        exit(2);
    }
}
out(count($baseUrls) . ' server(s) up, bound to ' . $dbPath);

// users: spread over the servers, one cookie jar each
$users = [];
$hq = [];
$n = 0;
foreach ($userRows as $r) {
    $u = ['id' => (int) $r['id'], 'email' => $r['email'], 'branch_id' => $r['branch_id'] ? (int) $r['branch_id'] : null, 'role' => $r['role'],
        'base' => $baseUrls[$n++ % count($baseUrls)], 'cookie' => $stateDir . '/cookie_' . (int) $r['id'] . '.txt'];
    if ($u['branch_id'] === null) {
        $hq[$u['role']] = $u;
    } else {
        $users[] = $u;
    }
}
$users = array_slice($users, 0, $cfg['users']);
$byBranch = [];
foreach ($users as $u) {
    $byBranch[$u['branch_id']][] = $u;
}
if (! isset($hq['hq_studies_exams_office_director'], $hq['hq_exams_director'])) {
    fwrite(STDERR, "HQ load users missing.\n");
    $stopServers();
    exit(2);
}

// real logins (form + CSRF token + session cookie)
$loginFailures = 0;
$allLogins = array_merge($users, array_values($hq));
foreach ($allLogins as $idx => $u) {
    Loop::spawn(function () use ($u, &$loginFailures): void {
        $page = Loop::http($u, 'GET', '/login');
        if (! preg_match('/name="_token"\s+value="([^"]+)"/', $page['body'], $m) && ! preg_match('/value="([^"]+)"\s+name="_token"/', $page['body'], $m)) {
            $loginFailures++;

            return;
        }
        $r = Loop::http($u, 'POST', '/login', null, ['email' => $u['email'], 'password' => 'LoadTest#2026', '_token' => $m[1]]);
        $chk = Loop::http($u, 'GET', '/api/v1/marks/sheets?year=' . $GLOBALS['year']);
        if ($r['status'] !== 302 || $chk['status'] !== 200) {
            $loginFailures++;
            fwrite(STDERR, "login failed for {$u['email']}: POST {$r['status']}, API {$chk['status']}\n");
        }
    });
}
Loop::run();
if ($loginFailures > 0) {
    fwrite(STDERR, "{$loginFailures} login(s) failed; aborting.\n");
    $stopServers();
    exit(2);
}
out(count($allLogins) . ' real sessions established');

// ===================================================================================================================
// fixture lookups
// ===================================================================================================================
$entrySheets = []; // branch => sheet ids (S1_COURSEWORK / P1_COURSEWORK), stable order
foreach ($q("select id, branch_id from mark_sheets where academic_year_id = ? and period_key in ('S1_COURSEWORK','P1_COURSEWORK') order by id", [$year]) as $r) {
    $entrySheets[(int) $r['branch_id']][] = (int) $r['id'];
}
$opsSheets = []; // [branch => ['approve' => id, 'central' => id|null, 'unlock' => id|null]]
foreach ($branches as $i => $b) {
    $rows = $q("select id, period_key from mark_sheets where branch_id = ? and academic_year_id = ? and study_level_id = ? and period_key in ('S1_EXAM','S2_EXAM') order by id", [$b['id'], $year, $level1]);
    $s1 = array_values(array_filter($rows, fn ($r) => $r['period_key'] === 'S1_EXAM'));
    $s2 = array_values(array_filter($rows, fn ($r) => $r['period_key'] === 'S2_EXAM'));
    $opsSheets[(int) $b['id']] = ['approve' => (int) ($s1[0]['id'] ?? 0), 'central' => isset($s2[0]) ? (int) $s2[0]['id'] : null, 'unlock' => isset($s1[1]) ? (int) $s1[1]['id'] : null];
}
$ledger = new Ledger;
foreach ($q("select id, raw_value, entry_status, version from marks where not (entry_status = 'EMPTY' and version = 1)") as $r) {
    $ledger->cells[(int) $r['id']] = [$r['raw_value'] === null ? null : money((float) $r['raw_value']), $r['entry_status'], (int) $r['version']];
}
$auditBase = (int) $scalar("select count(*) from system_audit_trails where entity_type = 'mark' and event_type in ('MARK_ENTERED','MARK_CHANGED')");
out(sprintf('fixtures: %d branches, %d users, %d entry sheets, %d marks, baseline audit entries %d', count($branches), count($users),
    array_sum(array_map('count', $entrySheets)), $scalar('select count(*) from marks'), $auditBase));

// ===================================================================================================================
// client behaviours
// ===================================================================================================================

/** @return array{sheet: array, cells: array}|null the sheet payload (cells as returned) */
function getSheet(array $u, int $sheetId, Stats $st, string $kind = 'get'): ?array
{
    $r = Loop::http($u, 'GET', "/api/v1/marks/sheets/{$sheetId}");
    $st->add($kind, $r);
    if ($r['status'] !== 200 || ! isset($r['json']['data']['cells'])) {
        return null;
    }

    return ['sheet' => $r['json']['data']['sheet'], 'cells' => $r['json']['data']['cells']];
}

/** random editable cells -> [mark_id, value|null, status, expected_version] */
function pickCells(array $cells, int $n): array
{
    $editable = array_values(array_filter($cells, fn ($c) => ($c['editable'] ?? false) && ($c['roster_state'] ?? 'ACTIVE') === 'ACTIVE'));
    shuffle($editable);
    $out = [];
    foreach (array_slice($editable, 0, $n) as $c) {
        $r = mt_rand(1, 100);
        if ($r <= 4) {
            $out[] = [(int) $c['mark_id'], null, 'ABSENT_UNEXCUSED', (int) $c['version']];
        } else {
            $max = $c['max_value'] ?? 20;
            $out[] = [(int) $c['mark_id'], money(mt_rand(0, (int) round($max * 100)) / 100), 'VALUE', (int) $c['version']];
        }
    }

    return $out;
}

/** Saves a batch and updates the ledger from the outcome. Returns the response. */
function saveBatch(array $u, int $sheetId, array $picked, Ledger $L, Stats $st, string $kind = 'save'): array
{
    $payload = ['batch_uuid' => uuid4(), 'cells' => array_map(function ($p) {
        $c = ['mark_id' => $p[0], 'status' => $p[2], 'expected_version' => $p[3]];
        if ($p[1] !== null) {
            $c['value'] = (float) $p[1];
        }

        return $c;
    }, $picked)];
    $r = Loop::http($u, 'POST', "/api/v1/marks/sheets/{$sheetId}/marks", $payload);
    $st->add($kind, $r);
    $sent = array_map(fn ($p) => [$p[0], $p[1], $p[2]], $picked);
    if ($r['status'] === 200) {
        $L->applySaved($sent, $r['json']['data']['cells'] ?? []);
    } elseif ($r['status'] === 0) {
        $L->markUncertain($sent);
        $st->notes[] = 'transport error on save: ' . $r['err'];
    } elseif ($r['status'] === 409) {
        // a 409 changes nothing on the server, so it changes nothing in the ledger (the ledger only follows successful saves)
    }

    return $r;
}

function userSheets(array $entrySheets, array $u, array $byBranch): array
{
    $list = $entrySheets[$u['branch_id']] ?? [];
    $mine = array_search($u['id'], array_column($byBranch[$u['branch_id']], 'id'), true) ?: 0; // 0 for the first user, 1 for the second
    $own = [];
    foreach ($list as $i => $id) {
        if ($i % 2 === $mine) {
            $own[] = $id;
        }
    }

    return $own;
}

function sustainedUser(array $u, array $own, int $cellsPerSave, float $until, Ledger $L, Stats $st): void
{
    Loop::sleep(mt_rand(0, 2000) / 100); // stagger the first cycle over 20 s
    while (microtime(true) < $until && $own) {
        $t = microtime(true);
        $sheet = getSheet($u, $own[array_rand($own)], $st);
        $cycleSheet = null;
        if ($sheet) {
            $picked = pickCells($sheet['cells'], $cellsPerSave);
            if ($picked) {
                saveBatch($u, (int) $sheet['sheet']['id'], $picked, $L, $st);
            }
        }
        $wait = mt_rand(20, 40) - (microtime(true) - $t);
        if (microtime(true) + $wait >= $until) {
            break;
        }
        Loop::sleep(max(0.0, $wait));
    }
}

/** prepare phase (unmeasured GETs) then a synchronous burst: every user saves at the same instant */
function burstRound(array $users, array $entrySheets, array $byBranch, int $cells, Ledger $L, Stats $st, string $kind = 'save'): void
{
    $prepared = [];
    foreach ($users as $u) {
        Loop::spawn(function () use ($u, $entrySheets, $byBranch, $cells, &$prepared, $st): void {
            $own = userSheets($entrySheets, $u, $byBranch);
            if (! $own) {
                return;
            }
            $sheet = getSheet($u, $own[array_rand($own)], $st, 'prep_get');
            if ($sheet && ($picked = pickCells($sheet['cells'], $cells))) {
                $prepared[] = [$u, (int) $sheet['sheet']['id'], $picked];
            }
        });
    }
    Loop::run();
    foreach ($prepared as [$u, $sid, $picked]) {
        Loop::spawn(fn () => saveBatch($u, $sid, $picked, $L, $st, $kind));
    }
    Loop::run();
}

/** fills every cell of a sheet through the API (setup for the approval scenarios); returns [ok, values by mark_id] */
function fillSheet(array $u, int $sheetId, Ledger $L, Stats $st): ?array
{
    $sheet = getSheet($u, $sheetId, $st, 'prep_get');
    if (! $sheet) {
        return null;
    }
    $picked = [];
    foreach ($sheet['cells'] as $c) {
        if (($c['roster_state'] ?? 'ACTIVE') !== 'ACTIVE' || ! ($c['editable'] ?? false)) {
            continue;
        }
        $max = $c['max_value'] ?? 20;
        $picked[] = [(int) $c['mark_id'], money(mt_rand((int) round($max * 50), (int) round($max * 100)) / 100), 'VALUE', (int) $c['version']];
    }
    foreach (array_chunk($picked, 200) as $chunk) {
        $r = saveBatch($u, $sheetId, $chunk, $L, $st, 'prep_save');
        if ($r['status'] !== 200) {
            return null;
        }
    }
    $fresh = getSheet($u, $sheetId, $st, 'prep_get');

    return $fresh ? ['version' => (int) $fresh['sheet']['version'], 'first_mark' => $picked[0][0] ?? null, 'first_value' => $picked[0][1] ?? null] : null;
}

// ===================================================================================================================
// oracle
// ===================================================================================================================
function runOracle(PDO $pdo, Ledger $L, string $dbPath, string $root, int $auditBase, string $stateDir, array $cfgEnv): array
{
    $res = ['checks' => []];
    // (1) every cell against the ledger
    $mismatch = [];
    $checked = 0;
    $uncertainSeen = 0;
    $st = $pdo->query('select id, raw_value, entry_status, version from marks');
    while ($r = $st->fetch()) {
        $checked++;
        $id = (int) $r['id'];
        $actual = [$r['raw_value'] === null ? null : money((float) $r['raw_value']), $r['entry_status'], (int) $r['version']];
        $exp = $L->get($id);
        $ok = Ledger::same($actual[0], $exp[0]) && $actual[1] === $exp[1] && $actual[2] === $exp[2];
        if (! $ok && isset($L->uncertain[$id])) {
            $u = $L->uncertain[$id];
            $uncertainSeen++;
            $ok = ((Ledger::same($actual[0], $u['old'][0]) && $actual[1] === $u['old'][1]) || (Ledger::same($actual[0], $u['new'][0]) && $actual[1] === $u['new'][1]));
        }
        if (! $ok && count($mismatch) < 10) {
            $mismatch[] = ['mark_id' => $id, 'expected' => $exp, 'actual' => $actual];
        } elseif (! $ok) {
            $mismatch[] = null;
        }
    }
    $bad = count($mismatch);
    $res['checks']['cells'] = ['pass' => $bad === 0, 'detail' => "{$checked} cells compared, {$bad} mismatches" . ($L->uncertain ? ', ' . count($L->uncertain) . ' cells with unknown outcome accepted either way' : ''), 'sample' => array_values(array_filter($mismatch))];

    // (2) audit entries == changed cells
    $audit = (int) $pdo->query("select count(*) from system_audit_trails where entity_type = 'mark' and event_type in ('MARK_ENTERED','MARK_CHANGED')")->fetchColumn() - $auditBase;
    $tol = $L->uncertainChanges + count($L->uncertain);
    $res['checks']['audit_count'] = ['pass' => $tol === 0 ? $audit === $L->changes : abs($audit - $L->changes) <= $tol, 'detail' => "audit entries {$audit} vs changed cells in ledger {$L->changes}" . ($tol ? " (tolerance {$tol} for unknown outcomes)" : '')];

    // (3) hash chain
    $cmd = [PHP_BINARY, 'artisan', 'audit:verify-chain', '--json'];
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, ['DB_DATABASE' => $dbPath, 'DB_CONNECTION' => 'sqlite'] + getenv());
    $o = stream_get_contents($pipes[1]);
    $e = stream_get_contents($pipes[2]);
    $code = proc_close($p);
    $json = null;
    foreach (array_reverse(preg_split('/\R/', trim($o))) as $line) {
        if (str_starts_with(trim($line), '{')) {
            $json = json_decode($line, true);
            break;
        }
    }
    $res['checks']['audit_chain'] = ['pass' => $code === 0 && ($json['intact'] ?? false) === true, 'detail' => $json ? sprintf('intact=%s v2=%s legacy=%s exit=%d', var_export($json['intact'], true), $json['v2_count'] ?? '?', $json['legacy_count'] ?? '?', $code) : 'no JSON from audit:verify-chain: ' . substr($o . $e, 0, 300)];

    // (4) seat uniqueness
    $dups = (int) $pdo->query("select count(*) from (select academic_year_id, branch_id, study_year_id, seat_number from student_enrollments where seat_number is not null and voided_at is null group by 1,2,3,4 having count(*) > 1)")->fetchColumn();
    $seats = (int) $pdo->query('select count(*) from student_enrollments where seat_number is not null')->fetchColumn();
    $res['checks']['seat_unique'] = ['pass' => $dups === 0, 'detail' => "{$seats} seat numbers issued, {$dups} duplicated groups"];

    $res['wal_bytes'] = is_file($dbPath . '-wal') ? filesize($dbPath . '-wal') : 0;

    return $res;
}

function busyCount(string $stateDir): int
{
    return is_file($stateDir . '/busy.log') ? substr_count((string) file_get_contents($stateDir . '/busy.log'), "\n") : 0;
}

function line(string $kind, array $s): string
{
    return sprintf('%s n=%d p50=%.3fs p95=%.3fs p99=%.3fs max=%.3fs', $kind, $s['n'], $s['p50'], $s['p95'], $s['p99'], $s['max']);
}

// ===================================================================================================================
// scenarios
// ===================================================================================================================
$results = [];
$cfgEnv = [];
$runScenario = function (string $name, callable $body, callable $gate) use (&$results, $pdo, $ledger, $dbPath, $root, $auditBase, $stateDir, $cfgEnv): void {
    out("=== {$name} start");
    $st = new Stats;
    $busy0 = busyCount($stateDir);
    $t0 = microtime(true);
    Stats::$crashes = [];
    $extra = [];
    $body($st, $extra);
    $dur = microtime(true) - $t0;
    $busy = busyCount($stateDir) - $busy0;
    $oracle = runOracle($pdo, $ledger, $dbPath, $root, $auditBase, $stateDir, $cfgEnv);
    $checks = [];
    $verdict = $gate($st, $busy, $oracle, $extra, $checks);
    foreach ($oracle['checks'] as $k => $c) {
        $checks[] = ['name' => "oracle:{$k}", 'pass' => $c['pass'], 'detail' => $c['detail']];
    }
    if (Stats::$crashes) {
        $checks[] = ['name' => 'harness:no_crashes', 'pass' => false, 'detail' => implode(' | ', array_slice(Stats::$crashes, 0, 3))];
    }
    $pass = ! in_array(false, array_column($checks, 'pass'), true);
    $results[$name] = ['pass' => $pass, 'duration' => $dur, 'stats' => $st, 'busy' => $busy, 'checks' => $checks, 'wal_bytes' => $oracle['wal_bytes'], 'extra' => $extra, 'oracle' => $oracle];
    out("=== {$name} " . ($pass ? 'PASS' : 'FAIL') . sprintf(' (%.0fs, %d requests, %d busy back-offs)', $dur, $st->requests, $busy));
    foreach ($checks as $c) {
        out(sprintf('    %-4s %s - %s', $c['pass'] ? 'ok' : 'FAIL', $c['name'], $c['detail']));
    }
    foreach ($st->samples as $k => $body) {
        out("    sample {$k}: {$body}");
    }
};

$chk = static fn (bool $pass, string $name, string $detail): array => ['name' => $name, 'pass' => $pass, 'detail' => $detail];

if (in_array('S1', $cfg['scenarios'], true)) {
    $runScenario('S1 sustained', function (Stats $st) use ($users, $entrySheets, $byBranch, $cfg, $ledger): void {
        $until = microtime(true) + $cfg['s1_seconds'];
        foreach ($users as $u) {
            Loop::spawn(fn () => sustainedUser($u, userSheets($entrySheets, $u, $byBranch), $cfg['s1_cells'], $until, $ledger, $st));
        }
        Loop::run();
    }, function (Stats $st, int $busy, array $oracle, array &$extra, array &$checks) use ($chk): void {
        $s = $st->summary('save');
        $errors = $st->errors('save', 200) + $st->errors('get', 200);
        $checks[] = $chk($s['n'] > 0, 'saves happened', $s['n'] . ' saves');
        $checks[] = $chk($s['p95'] <= 1.5, 'p95 save <= 1.5 s', sprintf('%.3f s', $s['p95']));
        $checks[] = $chk($s['p99'] <= 3.0, 'p99 save <= 3 s', sprintf('%.3f s', $s['p99']));
        $checks[] = $chk($errors === 0, 'error rate 0%', "{$errors} non-200 of {$st->requests}");
        $checks[] = $chk($st->requests > 0 && $busy <= 0.02 * $st->requests, 'busy retries <= 2% of requests', "{$busy} of {$st->requests}");
    });
}

if (in_array('S2', $cfg['scenarios'], true)) {
    $runScenario('S2 burst', function (Stats $st) use ($users, $entrySheets, $byBranch, $cfg, $ledger): void {
        for ($round = 1; $round <= $cfg['s2_rounds']; $round++) {
            burstRound($users, $entrySheets, $byBranch, $cfg['s2_cells'], $ledger, $st);
            out("    S2 round {$round}/{$cfg['s2_rounds']} done");
        }
    }, function (Stats $st, int $busy, array $oracle, array &$extra, array &$checks) use ($chk): void {
        $s = $st->summary('save');
        $errors = $st->errors('save', 200);
        $checks[] = $chk($s['n'] > 0, 'saves happened', $s['n'] . ' saves');
        $checks[] = $chk($s['p95'] <= 5.0, 'p95 <= 5 s (SC-006)', sprintf('%.3f s', $s['p95']));
        $checks[] = $chk($s['max'] <= 10.0, 'max <= 10 s', sprintf('%.3f s', $s['max']));
        $checks[] = $chk($errors === 0, '0 failed saves (lost/partial writes are proved by the cell oracle)', "{$errors} non-200 of {$s['n']}");
    });
}

if (in_array('S3', $cfg['scenarios'], true)) {
    $runScenario('S3 mixed', function (Stats $st, array &$extra) use ($users, $entrySheets, $byBranch, $cfg, $ledger, $opsSheets, $branches, $hq, $year, $level1, $q, $scalar): void {
        // ---- unmeasured preparation: fill and pre-approve the sheets the operations will act on
        $prepStats = new Stats;
        $prep = ['approve' => [], 'central' => [], 'unlock' => []];
        foreach ($branches as $i => $b) {
            $bid = (int) $b['id'];
            $u = $byBranch[$bid][0] ?? null;
            if (! $u) {
                continue;
            }
            Loop::spawn(function () use ($u, $bid, $i, $opsSheets, $ledger, $prepStats, &$prep, $year): void {
                $o = $opsSheets[$bid];
                if ($o['approve'] && ($f = fillSheet($u, $o['approve'], $ledger, $prepStats))) {
                    $prep['approve'][$bid] = [$o['approve'], $f['version']];
                }
                foreach (['central', 'unlock'] as $kind) {
                    if ($o[$kind] && ($f = fillSheet($u, $o[$kind], $ledger, $prepStats))) {
                        $r = Loop::http($u, 'POST', "/api/v1/marks/sheets/{$o[$kind]}/approve-branch", ['version' => $f['version']]);
                        $prepStats->add('prep_approve', $r);
                        if ($r['status'] === 200 && $kind === 'central') {
                            $prep['central'][$bid] = $o[$kind];
                        }
                        if ($r['status'] === 200 && $kind === 'unlock' && $f['first_mark']) {
                            $req = Loop::http($u, 'POST', '/api/v1/marks/unlock-requests', ['mark_id' => $f['first_mark'], 'requested_value' => 1, 'reason' => 'load test unlock']);
                            $prepStats->add('prep_unlock', $req);
                            if (in_array($req['status'], [200, 201], true)) {
                                $prep['unlock'][$bid] = (int) ($req['json']['data']['id'] ?? 0);
                            } else {
                                $GLOBALS['__prep_note'][] = 'unlock request failed: ' . $req['status'] . ' ' . substr($req['body'], 0, 200);
                            }
                        }
                    }
                }
            });
        }
        Loop::run();
        $prepErr = $prepStats->errors('prep_save', 200) + $prepStats->errors('prep_get', 200) + $prepStats->errors('prep_approve', 200) + $prepStats->errors('prep_unlock', 200, 201);
        $extra['prep'] = sprintf('prepared %d approve sheets, %d central sheets, %d unlock requests; %d failed prep requests', count($prep['approve']), count($prep['central']), count($prep['unlock']), $prepErr);
        $extra['prep_notes'] = $GLOBALS['__prep_note'] ?? [];
        $extra['prep_errors'] = $prepErr;
        $extra['expect'] = ['approve' => count($prep['approve']), 'central' => count($prep['central']), 'unlock' => count($prep['unlock'])];
        out('    ' . $extra['prep']);

        // ---- measured window: sustained entry load + the operations spread over 10-80% of the window
        $D = $cfg['s3_seconds'];
        $until = microtime(true) + $D;
        $at = fn () => microtime(true) + mt_rand((int) ($D * 10), (int) ($D * 80)) / 100;
        foreach ($users as $u) {
            Loop::spawn(fn () => sustainedUser($u, userSheets($entrySheets, $u, $byBranch), $cfg['s1_cells'], $until, $ledger, $st));
        }
        foreach ($prep['approve'] as $bid => [$sid, $ver]) {
            $u = $byBranch[$bid][0];
            Loop::spawn(function () use ($u, $sid, $ver, $at, $st): void {
                Loop::sleepUntil($at());
                $r = Loop::http($u, 'POST', "/api/v1/marks/sheets/{$sid}/approve-branch", ['version' => $ver]);
                $st->add('approve_branch', $r);
            });
        }
        $examsUser = $hq['hq_exams_director'];
        $i = 0;
        foreach ($prep['central'] as $bid => $sid) {
            if ($i++ >= 5) {
                break;
            }
            Loop::spawn(function () use ($examsUser, $sid, $at, $st): void {
                Loop::sleepUntil($at());
                $g = Loop::http($examsUser, 'GET', "/api/v1/marks/sheets/{$sid}");
                $st->add('get', $g);
                $r = Loop::http($examsUser, 'POST', "/api/v1/marks/central/sheets/{$sid}/approve", ['version' => (int) ($g['json']['data']['sheet']['version'] ?? 0)]);
                $st->add('approve_central', $r);
            });
        }
        $seatBranches = array_slice(array_map(fn ($b) => (int) $b['id'], $branches), 0, 10);
        foreach ($seatBranches as $bid) {
            $u = $byBranch[$bid][1] ?? $byBranch[$bid][0];
            Loop::spawn(function () use ($u, $at, $st, $year, $level1): void {
                Loop::sleepUntil($at());
                $r = Loop::http($u, 'POST', '/api/v1/marks/seats/generate', ['year' => $year, 'level' => $level1]);
                $st->add('seat_generate', $r);
                $GLOBALS['__seat_issued'][] = (int) ($r['json']['data']['issued'] ?? -1);
            });
        }
        $director = $hq['hq_studies_exams_office_director'];
        $i = 0;
        foreach ($prep['unlock'] as $bid => $rid) {
            if ($i++ >= 5) {
                break;
            }
            Loop::spawn(function () use ($director, $rid, $at, $st): void {
                Loop::sleepUntil($at());
                $r = Loop::http($director, 'POST', "/api/v1/marks/unlock-requests/{$rid}/decide", ['outcome' => 'APPROVED', 'notes' => 'load test']);
                $st->add('unlock_decide', $r);
            });
        }
        Loop::run();
        $extra['seat_issued'] = $GLOBALS['__seat_issued'] ?? [];
        $extra['seat_expected_per_branch'] = (int) $scalar('select count(*) from student_enrollments where academic_year_id = ? and study_year_id = ? and branch_id = (select min(id) from branches)', [$year, $level1]);
    }, function (Stats $st, int $busy, array $oracle, array &$extra, array &$checks) use ($chk, $q, $scalar, $year, $level1): void {
        $all = [];
        foreach (['save', 'get', 'approve_branch', 'approve_central', 'seat_generate', 'unlock_decide'] as $k) {
            $all = array_merge($all, $st->lat[$k] ?? []);
        }
        $p95 = pct($all, 95);
        $checks[] = $chk(($extra['prep_errors'] ?? 1) === 0, 'preparation clean', $extra['prep'] ?? 'no prep');
        $checks[] = $chk($p95 <= 5.0, 'p95 over all requests <= 5 s', sprintf('%.3f s over %d requests', $p95, count($all)));
        $checks[] = $chk($st->errors('save', 200) === 0, 'saves error rate 0%', $st->errors('save', 200) . ' non-200');
        $exp = $extra['expect'] ?? ['approve' => 0, 'central' => 0, 'unlock' => 0];
        $checks[] = $chk($st->count('approve_branch', 200) === $exp['approve'] && $exp['approve'] > 0, 'branch approvals all succeed', $st->count('approve_branch', 200) . ' of ' . $exp['approve']);
        $checks[] = $chk($st->count('approve_central', 200) === $exp['central'] && $exp['central'] > 0, 'central approvals all succeed', $st->count('approve_central', 200) . ' of ' . $exp['central']);
        $checks[] = $chk($st->count('unlock_decide', 200) === $exp['unlock'] && $exp['unlock'] > 0, 'unlock decisions all succeed', $st->count('unlock_decide', 200) . ' of ' . $exp['unlock']);
        $checks[] = $chk($st->errors('seat_generate', 200) === 0 && $st->total('seat_generate') > 0, 'seat generations all succeed', $st->count('seat_generate', 200) . ' of ' . $st->total('seat_generate') . ', issued per call: ' . implode(',', $extra['seat_issued'] ?? []));
        $ap = max(pct($st->lat['approve_branch'] ?? [], 100), pct($st->lat['approve_central'] ?? [], 100));
        $checks[] = $chk($ap <= 2.0, 'approve/lock <= 2 s (max)', sprintf('%.3f s', $ap));
        $sg = pct($st->lat['seat_generate'] ?? [], 100);
        $checks[] = $chk($sg <= 10.0, 'seat generation <= 10 s (max)', sprintf('%.3f s (enrollments per branch/level in this fixture: %s)', $sg, $extra['seat_expected_per_branch'] ?? '?'));
        // consistency of the final state
        $notApproved = (int) $scalar("select count(*) from mark_sheets where period_key = 'S1_EXAM' and academic_year_id = ? and status = 'draft' and id in (select min(id) from mark_sheets where period_key = 'S1_EXAM' and academic_year_id = ? group by branch_id)", [$year, $year]);
        $checks[] = $chk($notApproved === 0, 'every approval sheet left draft', "{$notApproved} still draft");
        $centralBad = (int) $scalar("select count(*) from mark_sheets where period_key = 'S2_EXAM' and academic_year_id = ? and status = 'branch_approved' and requires_central = 1 and central_approved_at is null and id in (select mark_sheet_id from mark_approval_events where action like 'central%')", [$year]);
        $evDup = (int) $scalar("select count(*) from (select mark_sheet_id, action, count(*) c from mark_approval_events group by 1,2 having c > 1 and action in ('approve_branch','branch_approve','central_approve'))");
        $checks[] = $chk($centralBad === 0 && $evDup === 0, 'approvals consistent (no half-approved sheet, no duplicated approval event)', "half-approved {$centralBad}, duplicated events {$evDup}");
        $unlockOpen = (int) $scalar("select count(*) from unlock_requests where status = 'APPROVED'");
        $checks[] = $chk($unlockOpen >= $exp['unlock'], 'approved unlock requests recorded', "{$unlockOpen} approved");
    });
}

if (in_array('S4', $cfg['scenarios'], true)) {
    $runScenario('S4 conflict', function (Stats $st, array &$extra) use ($branches, $byBranch, $entrySheets, $cfg, $ledger): void {
        $extra['pairs'] = 0;
        $extra['bad'] = [];
        for ($round = 1; $round <= $cfg['s4_rounds']; $round++) {
            $prepared = [];
            foreach ($branches as $b) {
                $bid = (int) $b['id'];
                if (count($byBranch[$bid] ?? []) < 2) {
                    continue;
                }
                Loop::spawn(function () use ($bid, $byBranch, $entrySheets, &$prepared, $st): void {
                    [$a, $bb] = $byBranch[$bid];
                    $sid = $entrySheets[$bid][array_rand($entrySheets[$bid])];
                    $sa = getSheet($a, $sid, $st, 'prep_get');
                    $sb = getSheet($bb, $sid, $st, 'prep_get');
                    if (! $sa || ! $sb) {
                        return;
                    }
                    $cur = [];
                    foreach ($sa['cells'] as $c) {
                        $cur[(int) $c['mark_id']] = $c;
                    }
                    $vb = [];
                    foreach ($sb['cells'] as $c) {
                        $vb[(int) $c['mark_id']] = $c;
                    }
                    $cellsA = [];
                    $cellsB = [];
                    foreach (pickCells($sa['cells'], 20) as $c) { // the same cells for both users, three different values per cell
                        $max = (float) ($cur[$c[0]]['max_value'] ?? 20);
                        if ($max < 1.0) {
                            continue; // an exempt or zero-limit cell cannot hold three different values
                        }
                        $now = $cur[$c[0]]['value'] === null ? null : (float) $cur[$c[0]]['value'];
                        $cands = array_values(array_filter([$max, 0.0, round($max / 2, 2), round($max / 4, 2)], fn ($v) => $now === null || abs($v - $now) > 0.001));
                        $cellsA[] = [$c[0], money($cands[0]), 'VALUE', (int) $cur[$c[0]]['version']];
                        $cellsB[] = [$c[0], money($cands[1]), 'VALUE', (int) $vb[$c[0]]['version']];
                    }
                    $prepared[] = [$a, $bb, $sid, $cellsA, $cellsB];
                });
            }
            Loop::run();
            $responses = [];
            foreach ($prepared as $k => [$a, $bb, $sid, $cellsA, $cellsB]) {
                foreach ([[$a, $cellsA, 'a'], [$bb, $cellsB, 'b']] as [$u, $cells, $tag]) {
                    Loop::spawn(function () use ($u, $sid, $cells, $k, $tag, &$responses, $ledger, $st): void {
                        $responses[$k][$tag] = saveBatch($u, $sid, $cells, $ledger, $st, 'conflict_save');
                    });
                }
            }
            Loop::run();
            foreach ($responses as $k => $pair) {
                $extra['pairs']++;
                $codes = [$pair['a']['status'], $pair['b']['status']];
                sort($codes);
                if ($codes !== [200, 409]) {
                    $extra['bad'][] = 'pair ' . $k . ' statuses ' . implode('/', $codes);
                    continue;
                }
                $loser = $pair['a']['status'] === 409 ? $pair['a'] : $pair['b'];
                $winner = $pair['a']['status'] === 409 ? $pair['b'] : $pair['a'];
                $conf = $loser['json']['errors']['conflicts'] ?? $loser['json']['conflicts'] ?? $loser['json']['data']['conflicts'] ?? [];
                if (count($conf) !== count($prepared[$k][3]) || ! isset($conf[0]['server_value']) && ! isset($conf[0]['server_status'])) {
                    $extra['bad'][] = 'pair ' . $k . ' loser 409 carries ' . count($conf) . ' of ' . count($prepared[$k][3]) . ' conflicts with current values (winner saved ' . ($winner['json']['data']['saved'] ?? '?') . ')';
                }
            }
            out("    S4 round {$round}/{$cfg['s4_rounds']} done");
        }
    }, function (Stats $st, int $busy, array $oracle, array &$extra, array &$checks) use ($chk): void {
        $checks[] = $chk(($extra['pairs'] ?? 0) > 0, 'pairs raced', ($extra['pairs'] ?? 0) . ' pairs, up to 20 shared cells each (fewer only when a sheet has fewer than 20 editable rows)');
        $checks[] = $chk(($extra['bad'] ?? []) === [], 'exactly one winner (200) and one loser (409 with the 20 current values) per pair', ($extra['bad'] ?? []) ? implode('; ', array_slice($extra['bad'], 0, 5)) : 'all pairs correct');
        $checks[] = $chk($st->errors('conflict_save', 200, 409) === 0, 'no status other than 200/409', $st->errors('conflict_save', 200, 409) . ' others');
    });
}

if (in_array('S5', $cfg['scenarios'], true)) {
    $runScenario('S5 audit failure', function (Stats $st, array &$extra) use ($users, $entrySheets, $byBranch, $cfg, $ledger, $stateDir): void {
        @unlink($stateDir . '/injected.log');
        file_put_contents($stateDir . '/control.json', json_encode(['audit_fail_pct' => 5]));
        try {
            for ($round = 1; $round <= $cfg['s5_rounds']; $round++) {
                burstRound($users, $entrySheets, $byBranch, 40, $ledger, $st);
            }
        } finally {
            @unlink($stateDir . '/control.json');
        }
        $extra['injected'] = is_file($stateDir . '/injected.log') ? substr_count((string) file_get_contents($stateDir . '/injected.log'), "\n") : 0;
    }, function (Stats $st, int $busy, array $oracle, array &$extra, array &$checks) use ($chk): void {
        $fail = $st->errors('save', 200);
        $checks[] = $chk(($extra['injected'] ?? 0) > 0, 'failures were really injected', ($extra['injected'] ?? 0) . ' of ' . $st->total('save') . ' saves');
        $checks[] = $chk($fail === ($extra['injected'] ?? -1), 'every injected failure surfaced as a failed save and nothing else failed', "{$fail} failed saves vs {$extra['injected']} injected");
        $checks[] = $chk(true, 'failed saves leave 0 changed marks', 'proved by oracle:cells (failed batches never entered the ledger) and oracle:audit_count');
    });
}

// ===================================================================================================================
// report
// ===================================================================================================================
$allPass = $results !== [] && ! in_array(false, array_column($results, 'pass'), true);
$gitHead = trim((string) @shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse --short HEAD 2>NUL'));
$counts = [
    'branches' => count($branches), 'marks' => (int) $scalar('select count(*) from marks'), 'sheets' => (int) $scalar('select count(*) from mark_sheets'),
    'enrollments' => (int) $scalar('select count(*) from student_enrollments where academic_year_id = ?', [$year]),
];
$md = [];
$md[] = '# Grade entry load report (feature 004)';
$md[] = '';
$md[] = $cfg['gate'] ? '**Run type: GATE RUN (full profile).**' : '**Run type: DEV RUN - local dev machine, NOT a gate result.** Reduced profile; numbers are not release evidence.';
$md[] = '';
$md[] = '| Item | Value |';
$md[] = '|---|---|';
$md[] = '| Date | ' . date('Y-m-d H:i:s') . ' |';
$md[] = '| Code commit | ' . ($gitHead ?: 'unknown') . ' |';
$md[] = '| Database file | `' . basename($dbPath) . '` (dedicated copy; guard passed' . ($copyFlag ? ', --i-know-this-is-a-copy' : '') . ') |';
$md[] = '| Fixture | ' . "{$counts['branches']} branches, {$counts['enrollments']} enrollments (year {$cfg['year']}), {$counts['sheets']} sheets, {$counts['marks']} mark cells" . ' |';
$md[] = '| Users | ' . count($users) . ' branch users with real sessions + 2 HQ users |';
$md[] = '| Server | ' . ($cfg['no_servers'] ? 'external: ' . $baseUrls[0] : count($baseUrls) . ' x `php -S` (single-threaded each), PHP ' . PHP_VERSION . ' on ' . PHP_OS_FAMILY) . ' |';
$md[] = '| Profile | S1 ' . $cfg['s1_seconds'] . ' s, S2 ' . $cfg['s2_rounds'] . ' rounds x ' . $cfg['s2_cells'] . ' cells, S3 ' . $cfg['s3_seconds'] . ' s, S4 ' . $cfg['s4_rounds'] . ' rounds, S5 ' . $cfg['s5_rounds'] . ' rounds |';
$md[] = '| Overall | **' . ($allPass ? 'PASS' : 'FAIL') . '** |';
$md[] = '';
foreach ($results as $name => $r) {
    /** @var Stats $st */
    $st = $r['stats'];
    $md[] = "## {$name}: " . ($r['pass'] ? 'PASS' : 'FAIL');
    $md[] = '';
    $md[] = sprintf('Duration %.0f s, %d requests, %d SQLite busy back-offs (%.2f%% of requests), WAL file %s KB at the end.', $r['duration'], $st->requests, $r['busy'], $st->requests ? 100 * $r['busy'] / $st->requests : 0, number_format($r['wal_bytes'] / 1024, 0));
    $md[] = '';
    $md[] = '| Request kind | n | p50 s | p95 s | p99 s | max s |';
    $md[] = '|---|---|---|---|---|---|';
    foreach (array_keys($st->lat) as $k) {
        $s = $st->summary($k);
        $md[] = sprintf('| %s | %d | %.3f | %.3f | %.3f | %.3f |', $k, $s['n'], $s['p50'], $s['p95'], $s['p99'], $s['max']);
    }
    $md[] = '';
    $codes = [];
    foreach ($st->codes as $k => $c) {
        $codes[] = "{$k}={$c}";
    }
    $md[] = 'Status codes: ' . implode(', ', $codes);
    foreach ($st->samples as $k => $body) {
        $md[] = '';
        $md[] = "Sample of first `{$k}` response: `" . str_replace('`', "'", $body) . '`';
    }
    $md[] = '';
    $md[] = '| Check | Result | Detail |';
    $md[] = '|---|---|---|';
    foreach ($r['checks'] as $c) {
        $md[] = '| ' . $c['name'] . ' | ' . ($c['pass'] ? 'pass' : '**FAIL**') . ' | ' . str_replace('|', '/', $c['detail']) . ' |';
    }
    if (! empty($r['oracle']['checks']['cells']['sample'])) {
        $md[] = '';
        $md[] = 'Mismatch sample: `' . json_encode($r['oracle']['checks']['cells']['sample']) . '`';
    }
    $md[] = '';
}
$md[] = '## What is simulated, and the limits';
$md[] = '';
$md[] = '- Real HTTP against the real application code, real login form and session cookies, real middleware (including the 60 requests/minute/user throttle), real SQLite WAL with the production `config/database.php` settings.';
$md[] = '- `php -S` serves one request at a time per process. This run uses ' . (($cfg['no_servers']) ? 'an external server' : count($baseUrls) . ' processes, i.e. at most ' . count($baseUrls) . ' requests in flight') . '; the rest queue in the TCP backlog and their wait is included in the latencies. A meaningful gate needs the production server (FrankenPHP, same worker count) via `--no-servers --base-url=...` on a restored COPY.';
if (! $cfg['no_servers'] && PHP_VERSION_ID < 80400) {
    $md[] = '- This PHP (' . PHP_VERSION . ') is older than 8.4, where Laravel ignores `transaction_mode`; the harness router emulates `BEGIN IMMEDIATE` (production on PHP 8.5 uses it natively). Without the emulation every read-then-write transaction would fail instantly with "database is locked".';
}
$md[] = '- Busy back-offs are counted through `BusyRetry::$sleeper` (harness router only); `busy_timeout` of 15 s absorbs most contention before BusyRetry sees an error.';
$md[] = '- S5 injects a failing `MarksAuditor` through the harness router (container `extend`), not by editing application code.';
$md[] = '';
@mkdir(dirname($reportPath), 0777, true);
file_put_contents($reportPath, implode("\n", $md) . "\n");
out("report: {$reportPath}");

$stopServers();
@array_map('unlink', glob($stateDir . '/cookie_*.txt') ?: []);
out('OVERALL: ' . ($allPass ? 'PASS' : 'FAIL') . ($cfg['gate'] ? '' : ' (DEV RUN, not a gate result)'));
exit($allPass ? 0 : 1);
