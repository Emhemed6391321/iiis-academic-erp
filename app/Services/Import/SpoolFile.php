<?php

namespace App\Services\Import;

use Generator;
use RuntimeException;

/**
 * The normalised CSV copy of an uploaded sheet: one line per non-empty source row, the original row number first
 * (so every later error report can name the row of the file the user sees). Reading is resumable by byte offset:
 * rows($offset) yields `next offset => row`, and a runner stores the offset it reached.
 */
final class SpoolFile
{
    /** @var resource|null */
    private $writer = null;

    public function __construct(private readonly string $path)
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("تعذّر إنشاء مجلد ملفات الاستيراد المؤقتة: {$dir}");
        }
    }

    public function path(): string
    {
        return $this->path;
    }

    /** @param  array<int, string>  $cells */
    public function append(int $rowNo, array $cells): void
    {
        $this->writer ??= fopen($this->path, 'ab');
        if ($this->writer === false || fputcsv($this->writer, array_merge([$rowNo], array_values($cells)), ',', '"', '') === false) {
            throw new RuntimeException('تعذّرت الكتابة في ملف الاستيراد المؤقت (تحقق من المساحة).');
        }
    }

    public function close(): void
    {
        if (is_resource($this->writer)) {
            fclose($this->writer);
        }
        $this->writer = null;
    }

    public function size(): int
    {
        $this->close();
        clearstatcache(true, $this->path);

        return is_file($this->path) ? (int) filesize($this->path) : 0;
    }

    /** @return Generator<int, array{row: int, cells: array<int, string>}> key = byte offset of the NEXT line */
    public function rows(int $fromOffset = 0): Generator
    {
        $this->close();
        if (! is_file($this->path)) {
            return;
        }
        $h = fopen($this->path, 'rb');
        try {
            if ($fromOffset > 0) {
                fseek($h, $fromOffset);
            }
            while (($line = fgetcsv($h, null, ',', '"', '')) !== false) {
                if ($line === [null]) {
                    continue;
                }
                $row = (int) array_shift($line);
                yield ftell($h) => ['row' => $row, 'cells' => array_map(static fn ($v) => (string) $v, $line)];
            }
        } finally {
            fclose($h);
        }
    }
}
