<?php

namespace App\Services\Backup;

use App\Models\BackupLedger;
use App\Support\SecureVaultPaths;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * The complete copy of one backup as a single .tar: the encrypted backup (database and public files) and every student document of
 * the vault mirror, which are encrypted already. The archive is never written on the server (the documents alone are over 5 GB): its
 * layout is fixed by the file list saved with the backup, so any byte range can be produced and a cut download can resume.
 * Extracted inside storage/app/backups, it puts everything back where the restore looks for it.
 */
final class FullBackupArchive
{
    private const BLOCK = 512;

    private const READ_BYTES = 1048576;

    /** @var array<int, array{name:string, path:string, size:int}> */
    private array $entries = [];

    private readonly int $mtime;

    public readonly int $size;

    public static function listPath(string $backupPath): string
    {
        return $backupPath . '.files.json';
    }

    /** @throws RuntimeException when a file of the copy is missing, so a partial copy is never handed out as a full one */
    public function __construct(BackupLedger $ledger)
    {
        $backup = BackupLedger::resolvePath((string) $ledger->file_path);
        $list = self::listPath($backup);
        if (! File::isFile($list)) {
            throw new RuntimeException('هذه النسخة أُخذت قبل إتاحة النسخة الكاملة. خذ نسخة كاملة جديدة.');
        }
        $this->mtime = $ledger->created_at->getTimestamp();
        $this->entries[] = ['name' => 'encrypted/' . $ledger->file_name, 'path' => $backup, 'size' => (int) $ledger->file_size_bytes];
        foreach (json_decode(File::get($list), true, flags: JSON_THROW_ON_ERROR)['files'] as $file) {
            $relative = "{$file['root']}/{$file['path']}";
            $this->entries[] = ['name' => 'vault_mirror/' . $relative, 'path' => SecureVaultPaths::mirror() . '/' . $relative, 'size' => (int) $file['size']];
        }

        $size = 2 * self::BLOCK;
        $bad = 0;
        foreach ($this->entries as $entry) {
            $bad += (int) (! is_readable($entry['path']) || filesize($entry['path']) !== $entry['size']);
            $size += self::BLOCK + $entry['size'] + self::padding($entry['size']);
        }
        if ($bad > 0) {
            throw new RuntimeException("تعذر تنزيل النسخة الكاملة: {$bad} من ملفاتها ناقص أو تغيّر على الخادم. خذ نسخة كاملة جديدة.");
        }
        $this->size = $size;
    }

    /** Prints the bytes $from..$to (both included) of the archive. */
    public function output(int $from, int $to): void
    {
        $at = 0;
        foreach ($this->entries as $entry) {
            $padding = self::padding($entry['size']);
            $next = $at + self::BLOCK + $entry['size'] + $padding;
            if ($next > $from && $at <= $to) {
                $this->text($this->header($entry), $at, $from, $to);
                $this->file($entry, $at + self::BLOCK, $from, $to);
                $this->text(str_repeat("\0", $padding), $next - $padding, $from, $to);
            }
            $at = $next;
        }
        $this->text(str_repeat("\0", 2 * self::BLOCK), $at, $from, $to);
    }

    private function text(string $bytes, int $at, int $from, int $to): void
    {
        $start = max(0, $from - $at);
        $end = min(strlen($bytes), $to - $at + 1);
        if ($start < $end) {
            echo substr($bytes, $start, $end - $start);
        }
    }

    /** @param  array{name:string, path:string, size:int}  $entry */
    private function file(array $entry, int $at, int $from, int $to): void
    {
        $start = max(0, $from - $at);
        $left = min($entry['size'], $to - $at + 1) - $start;
        if ($left <= 0) {
            return;
        }
        $handle = fopen($entry['path'], 'rb');
        fseek($handle, $start);
        while ($left > 0) {
            $chunk = fread($handle, min(self::READ_BYTES, $left));
            if ($chunk === false || $chunk === '') {
                // stopping short of the announced length makes the browser report a failed download
                throw new RuntimeException("Full backup: could not read {$entry['name']}");
            }
            echo $chunk;
            if (ob_get_level() > 0) {
                ob_flush();
            }
            flush();
            $left -= strlen($chunk);
        }
        fclose($handle);
    }

    /** @param  array{name:string, path:string, size:int}  $entry */
    private function header(array $entry): string
    {
        [$prefix, $name] = ['', $entry['name']];
        if (strlen($name) > 100) {
            // ustar: a long path is split at a slash into a prefix (155) and a name (100)
            $cut = strpos($name, '/', strlen($name) - 101);
            [$prefix, $name] = $cut === false ? [$name, ''] : [substr($name, 0, $cut), substr($name, $cut + 1)];
            if ($name === '' || strlen($prefix) > 155) {
                throw new RuntimeException("Full backup: path too long {$entry['name']}");
            }
        }
        $fields = fn (string $checksum) => pack('a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155a12', $name, '0000640', '0000000', '0000000',
            sprintf('%011o', $entry['size']), sprintf('%011o', $this->mtime), $checksum, '0', '', "ustar\0", '00', '', '', '0000000', '0000000', $prefix, '');

        return $fields(sprintf("%06o\0 ", array_sum(unpack('C*', $fields('        ')))));
    }

    private static function padding(int $size): int
    {
        return (self::BLOCK - $size % self::BLOCK) % self::BLOCK;
    }
}
