<?php

namespace App\Services\Documents;

use App\Models\IssuedDocument;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * The private, write-once file archive of issued documents: `{year}/{type}/{serial_label}.{ext}` on the `issued_documents` disk.
 * A path is never overwritten (a second write to it fails); integrity is checked against the SHA-256 stored at issue time.
 */
class ArchiveStore
{
    public function disk(): Filesystem
    {
        return Storage::disk((string) config('documents.archive_disk', 'issued_documents'));
    }

    /** @return string the relative path that was written */
    public function write(int $year, string $typeCode, string $serialLabel, string $ext, string $bytes): string
    {
        $path = sprintf('%d/%s/%s.%s', $year, $typeCode, $serialLabel, $ext);
        if ($this->disk()->exists($path)) {
            throw new RuntimeException('ARCHIVE_PATH_EXISTS: ملف الأرشيف موجود ولا يُستبدل: ' . $path);
        }
        if (! $this->disk()->put($path, $bytes)) {
            throw new RuntimeException('ARCHIVE_WRITE_FAILED: تعذّر كتابة ملف الوثيقة في الأرشيف.');
        }

        return $path;
    }

    /** True when the stored file exists and its SHA-256 equals the one recorded at issue time. */
    public function verify(IssuedDocument $document): bool
    {
        if (! $document->file_path || ! $document->file_sha256 || ! $this->disk()->exists($document->file_path)) {
            return false;
        }
        $stream = $this->disk()->readStream($document->file_path);
        if (! is_resource($stream)) {
            return false;
        }
        $context = hash_init('sha256');
        hash_update_stream($context, $stream);
        fclose($stream);

        return hash_equals($document->file_sha256, hash_final($context));
    }

    /** @return resource|null */
    public function stream(IssuedDocument $document)
    {
        return $document->file_path ? $this->disk()->readStream($document->file_path) : null;
    }

    /** Removes a file that no issued_documents row references (a failed issuance). Never call it for a recorded file. */
    public function deleteUnreferenced(string $path): void
    {
        $this->disk()->delete($path);
    }
}
