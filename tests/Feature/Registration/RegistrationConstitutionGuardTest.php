<?php

namespace Tests\Feature\Registration;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * T087 - static guard for the constitution rules that apply to the 002 registration code.
 *
 * Constitution I: academic records are never deleted (no ->delete()/forceDelete on students or student documents
 * from the registration code). Constitution VII / research section 12: numbering relies on UNIQUE indexes + retry,
 * never on row locks. Every foreign key added by the 002 migrations is restrictOnDelete. The registration code
 * writes only the four registration statuses of 002 (no new academic_status value).
 *
 * Every allow-list entry names the exact line it excuses; a stale entry fails the test, so the list cannot grow silently.
 */
class RegistrationConstitutionGuardTest extends TestCase
{
    /**
     * Deletions that are not academic-record deletions, or that pre-date 002 and are guarded elsewhere.
     * Keyed by project-relative file => trimmed source lines that are allowed.
     */
    private const DELETE_ALLOW_LIST = [
        // Registration drafts: uploaded files of an unsaved draft (not Student / StudentDocument rows).
        'app/Services/Registration/RegistrationDraftService.php' => [
            "\$draft->files()->where('slot', \$slot)->delete();",
        ],
        'app/Http/Controllers/Api/RegistrationDraftController.php' => [
            "\$draft->files()->findOrFail(\$fileId)->delete();",
        ],
        // Same-type document replaced by a newer upload; the old vault file is removed only after the new one is stored.
        'app/Services/StudentDocumentService.php' => [
            '$existing->delete();',
        ],
        // User-initiated removal of one document before approval. Rejected registrations never reach this path.
        'app/Http/Controllers/Api/StudentFileController.php' => [
            '$document->delete();',
        ],
        // Pre-002 permanent deletion of an INCOMPLETE student with no academic records; refused by DeletionGuard (2.6.0).
        'app/Http/Controllers/Api/StudentController.php' => [
            '$student->documents()->delete();',
            '$student->notes()->delete();',
            '$student->behaviors()->delete();',
            '$student->excuses()->delete();',
            '$student->statusHistory()->delete();',
            '$student->delete();',
        ],
    ];

    /** Numbering code: uniqueness comes from UNIQUE indexes and retry, not from row locks. */
    private const NUMBERING_FILES = [
        'app/Services/AcademicNumberGeneratorService.php',
        'app/Services/Safety/SerialNumberAllocator.php',
        'app/Services/AdminRequests/DecisionIssuer.php',
    ];

    private const ALLOWED_REGISTRATION_STATUSES = ['NEW_DRAFT', 'PENDING_HQ', 'REJECTED_REVISION', 'ENROLLED_ACTIVE'];

    private const REGISTRATION_CONTROLLERS = [
        'ExceptionalRegistrationController', 'RegistrationDraftController', 'RegistrationRequirementController',
        'AdministrativeDecisionController', 'AdministrativeRequestController', 'CoreDataChangeController',
        'DeadlineBannerController', 'StudentController', 'StudentFileController',
    ];

    /** @return array<string, string> project-relative path => contents, for the 002 registration code */
    private function registrationCode(): array
    {
        $files = [];
        foreach ((new Finder())->files()->in([base_path('app/Services/Registration'), base_path('app/Services/AdminRequests')])->name('*.php') as $file) {
            $files[$this->relative($file->getPathname())] = $file->getContents();
        }
        $files["app/Services/StudentDocumentService.php"] = file_get_contents(base_path("app/Services/StudentDocumentService.php"));

        foreach (self::REGISTRATION_CONTROLLERS as $name) {
            $path = base_path("app/Http/Controllers/Api/{$name}.php");
            if (is_file($path)) {
                $files[$this->relative($path)] = file_get_contents($path);
            }
        }
        ksort($files);

        return $files;
    }

    private function relative(string $absolute): string
    {
        return str_replace(DIRECTORY_SEPARATOR, "/", substr($absolute, strlen(base_path()) + 1));
    }

    public function test_registration_code_never_deletes_students_or_student_documents(): void
    {
        $violations = [];
        $used = [];

        foreach ($this->registrationCode() as $path => $code) {
            foreach (preg_split('/\R/', $code) as $line) {
                $trim = trim($line);
                if (! preg_match('/->delete\(\)|forceDelete\(|::destroy\(|->destroy\(/', $trim)) {
                    continue;
                }
                if (in_array($trim, self::DELETE_ALLOW_LIST[$path] ?? [], true)) {
                    $used[$path][] = $trim;
                    continue;
                }
                $violations[] = "{$path}: {$trim}";
            }
        }

        $this->assertSame([], $violations, "Deletion outside the allow-list (Constitution I):\n" . implode("\n", $violations));

        $stale = [];
        foreach (self::DELETE_ALLOW_LIST as $path => $lines) {
            foreach ($lines as $line) {
                if (! in_array($line, $used[$path] ?? [], true)) {
                    $stale[] = "{$path}: {$line}";
                }
            }
        }
        $this->assertSame([], $stale, "Stale delete allow-list entries (remove them):\n" . implode("\n", $stale));
    }

    public function test_numbering_never_uses_row_locks(): void
    {
        $violations = [];
        foreach (self::NUMBERING_FILES as $path) {
            $code = file_get_contents(base_path($path));
            $executable = implode(chr(10), array_filter(explode(chr(10), $code), fn ($l) => ! str_starts_with(ltrim($l), "*") && ! str_starts_with(ltrim($l), "//") && ! str_starts_with(ltrim($l), "/*")));
            if (preg_match("/lockForUpdate|sharedLock|FOR UPDATE/i", $executable)) {
                $violations[] = $path;
            }
        }

        $this->assertSame([], $violations, 'Numbering must use UNIQUE indexes + retry, not row locks: ' . implode(', ', $violations));
    }

    public function test_every_foreign_key_added_by_the_002_migrations_is_restrict_on_delete(): void
    {
        $violations = [];
        $count = 0;
        foreach (glob(base_path('database/migrations/2026_11_12_*.php')) as $file) {
            $contents = file_get_contents($file);
            $lines = preg_split('/\R/', $contents);
            foreach ($lines as $i => $line) {
                if (! preg_match('/foreignId\(|constrained\(|->foreign\(/', $line)) {
                    continue;
                }
                $count++;
                $window = implode(' ', array_slice($lines, $i, 3));
                if (! str_contains($window, 'restrictOnDelete()')) {
                    $violations[] = basename($file) . ':' . ($i + 1) . ' ' . trim($line);
                }
            }
            if (preg_match('/cascadeOnDelete|nullOnDelete|onDelete\(/', $contents)) {
                $violations[] = basename($file) . ': cascade, null or onDelete option';
            }
        }

        $this->assertGreaterThan(0, $count, 'Expected the 002 migrations to declare foreign keys');
        $this->assertSame([], $violations, "002 foreign keys must be restrictOnDelete:\n" . implode("\n", $violations));
    }

    public function test_registration_code_writes_only_the_four_registration_statuses(): void
    {
        $seen = [];
        foreach ($this->registrationCode() as $path => $code) {
            preg_match_all("/academic_status['\"]?\s*(?:=>|===|!==|==|!=|=|,)\s*['\"]([A-Z_]+)['\"]/", $code, $m);
            foreach ($m[1] as $status) {
                $seen[$status][] = $path;
            }
        }

        $unknown = array_values(array_diff(array_keys($seen), self::ALLOWED_REGISTRATION_STATUSES));
        $this->assertSame([], $unknown, 'Registration code uses academic_status values outside the 002 set: ' . implode(', ', $unknown));
    }

    public function test_the_002_migrations_do_not_redefine_the_academic_status_enum(): void
    {
        $offenders = [];
        foreach (glob(base_path('database/migrations/2026_11_12_*.php')) as $file) {
            if (preg_match("/'academic_status'\s*,\s*\[/", file_get_contents($file))) {
                $offenders[] = basename($file);
            }
        }

        $this->assertSame([], $offenders, 'No new academic_status value may be added in 002: ' . implode(', ', $offenders));
    }
}
