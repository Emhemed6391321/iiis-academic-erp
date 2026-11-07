<?php

namespace Tests\Load;

use RuntimeException;

/**
 * Safety guard of the 004 load harness (T092). The harness writes thousands of marks, so it must never touch a real
 * database. A path is accepted only when ALL of these hold:
 *   1. it is given explicitly (an empty value is refused, there is no default);
 *   2. the file name contains "load" and ends in .sqlite / .sqlite3 / .db;
 *   3. it does not resolve to a protected database (database/database.sqlite and the DB_DATABASE of the app's .env);
 *   4. it lives under the system temp directory, unless the operator passes --i-know-this-is-a-copy
 *      (needed for a restored production backup COPY kept somewhere else; rules 1 to 3 still apply).
 * No class here opens the file; the guard only inspects paths.
 */
final class LoadGuard
{
    /**
     * @param  string[]|null  $protected  absolute paths that must never be used (default: the app's default DB and its .env DB)
     * @param  string[]|null  $tempRoots  directories counted as temp/scratch (default: system temp directories)
     * @return string the resolved absolute path (forward slashes)
     *
     * @throws RuntimeException
     */
    public static function check(?string $path, bool $copyFlag = false, ?array $protected = null, ?array $tempRoots = null, ?string $basePath = null): string
    {
        $path = trim((string) $path);
        if ($path === '') {
            throw new RuntimeException('Refusing to run: pass --db=<path> (or LOAD_DB) naming a dedicated load-test database file.');
        }
        $base = $basePath ?? dirname(__DIR__, 2);
        $resolved = self::resolve($path);

        $name = strtolower(basename($resolved));
        if (! str_contains($name, 'load')) {
            throw new RuntimeException("Refusing to run: the database file name must contain \"load\" (got \"{$name}\").");
        }
        if (! preg_match('/\.(sqlite3?|db)$/', $name)) {
            throw new RuntimeException('Refusing to run: the database file must end in .sqlite, .sqlite3 or .db.');
        }

        foreach ($protected ?? self::protectedPaths($base) as $p) {
            if ($p !== '' && self::norm(self::resolve($p)) === self::norm($resolved)) {
                throw new RuntimeException("Refusing to run: {$resolved} is the application's own database.");
            }
        }
        // the whole database/ directory of the app is off limits without the explicit copy flag as well
        $inApp = self::norm($resolved);
        $appDb = self::norm(self::resolve($base . '/database')) . '/';
        if (str_starts_with($inApp, $appDb) && ! $copyFlag) {
            throw new RuntimeException('Refusing to run: the file is inside the application database/ directory.');
        }

        $roots = $tempRoots ?? self::tempRoots();
        $inTemp = false;
        foreach ($roots as $r) {
            $root = rtrim(self::norm(self::resolve($r)), '/') . '/';
            if ($root !== '/' && str_starts_with(self::norm($resolved), $root)) {
                $inTemp = true;
                break;
            }
        }
        if (! $inTemp && ! $copyFlag) {
            throw new RuntimeException('Refusing to run: the file is outside the temp directory. For a restored production backup COPY pass --i-know-this-is-a-copy.');
        }

        return str_replace('\\', '/', $resolved);
    }

    /** @return string[] */
    public static function protectedPaths(string $base): array
    {
        $out = [$base . '/database/database.sqlite'];
        $env = $base . '/.env';
        if (is_file($env) && preg_match('/^\s*DB_DATABASE\s*=\s*["\']?([^"\'\r\n#]+)/m', (string) file_get_contents($env), $m)) {
            $v = trim($m[1]);
            $out[] = preg_match('#^([a-zA-Z]:)?[\\\\/]#', $v) ? $v : $base . '/' . $v;
        }

        return $out;
    }

    /** @return string[] */
    public static function tempRoots(): array
    {
        return array_values(array_filter(array_unique([sys_get_temp_dir(), (string) getenv('TEMP'), (string) getenv('TMP')])));
    }

    /** Absolute path without requiring the file to exist: realpath of the deepest existing parent + the rest. */
    public static function resolve(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if (! preg_match('#^([a-zA-Z]:)?/#', $path)) {
            $path = str_replace('\\', '/', (string) getcwd()) . '/' . $path;
        }
        $parts = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($parts);

                continue;
            }
            $parts[] = $seg;
        }
        $lead = preg_match('#^[a-zA-Z]:#', $path) ? '' : '/';
        $joined = $lead . implode('/', $parts);

        $tail = [];
        $probe = $joined;
        while ($probe !== '' && $probe !== '/' && ! file_exists($probe)) {
            array_unshift($tail, basename($probe));
            $probe = dirname($probe);
        }
        $real = $probe !== '' && file_exists($probe) ? realpath($probe) : false;
        $base = $real !== false ? str_replace('\\', '/', $real) : $probe;

        return rtrim($base, '/') . ($tail ? '/' . implode('/', $tail) : '');
    }

    private static function norm(string $p): string
    {
        $p = str_replace('\\', '/', $p);

        return DIRECTORY_SEPARATOR === '\\' ? strtolower($p) : $p;
    }
}
