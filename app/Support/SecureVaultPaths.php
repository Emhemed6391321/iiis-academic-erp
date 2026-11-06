<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Single source of truth for where the encrypted file vault lives on disk.
 *
 * SecureFileVaultService writes "secure_vault/..." to the `local` disk, whose
 * root is storage/app/private. Older code read storage/app/secure_vault, so
 * backups silently skipped every vault file. Use these helpers everywhere.
 */
final class SecureVaultPaths
{
    /** Real vault directory (local disk root + secure_vault). */
    public static function primary(): string
    {
        return Storage::disk('local')->path('secure_vault');
    }

    /** Legacy directory kept for files written before the disk root moved. */
    public static function legacy(): string
    {
        return storage_path('app/secure_vault');
    }

    /**
     * Write-only mirror of the vault used by incremental backups. Files are
     * copied in once (vault files are immutable UUID names) and never deleted
     * by retention or cleanup. Layout: {mirror}/primary/... and {mirror}/legacy/...
     */
    public static function mirror(): string
    {
        return config('vault.mirror_path') ?: storage_path('app/backups/vault_mirror');
    }

    /** Where migration CSV reports are written. */
    public static function migrationDir(): string
    {
        return config('vault.migration_dir') ?: storage_path('app/vault-migration');
    }

    /**
     * Folders (under secure_vault/) a download may read from. Anything else is refused with 400.
     * Per-student sub-folders (students/{id}/status_transitions...) are matched by the numeric pattern.
     */
    public const ALLOWED_PATH_PATTERN = '#^secure_vault/(students/(photos|signatures|medical|documents|excuses|transfers)|students/\d+/(status_transitions|status_requests)|registration_drafts|admin_requests)/#';

    public static function isAllowedDownloadPath(string $path): bool
    {
        return (bool) preg_match(self::ALLOWED_PATH_PATTERN, $path);
    }

    /** @return array<string,string> root key => absolute directory */
    public static function roots(): array
    {
        return ['primary' => self::primary(), 'legacy' => self::legacy()];
    }
}
