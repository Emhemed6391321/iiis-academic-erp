<?php

namespace App\Console\Commands;

use App\Services\Academic\CountsSnapshot;
use Illuminate\Console\Command;

/**
 * academic:snapshot-counts --out=FILE - row count + sha256 of every table (read-only). Used before and after the 003
 * migrations on a COPY of the production database (plan.md rehearsal step 4); compare with academic:diff-counts.
 */
class AcademicSnapshotCounts extends Command
{
    protected $signature = 'academic:snapshot-counts
        {--out= : ملف JSON الناتج}
        {--tables= : جداول محددة مفصولة بفاصلة (الافتراضي: كل الجداول)}
        {--columns-from= : لقطة سابقة؛ تُحسب البصمة على أعمدتها فقط (يتجاهل الأعمدة المضافة)}';

    protected $description = 'لقطة عدد الصفوف وبصمة sha256 لكل جدول (للقراءة فقط) لتمرين الترحيل';

    public function handle(CountsSnapshot $snapshot): int
    {
        $out = (string) $this->option('out');
        if ($out === '') {
            $this->error('حدد ملف الإخراج: --out=ملف.json');

            return self::FAILURE;
        }

        $pins = [];
        if ($this->option('columns-from')) {
            $prev = $this->read((string) $this->option('columns-from'));
            if ($prev === null) {
                return self::FAILURE;
            }
            foreach ($prev['tables'] as $table => $info) {
                $pins[$table] = $info['columns'] ?? [];
            }
        }

        $tables = $this->option('tables') ? array_values(array_filter(array_map('trim', explode(',', (string) $this->option('tables'))))) : null;
        $data = $snapshot->capture($tables, $pins);
        file_put_contents($out, json_encode(['created_at' => now()->toDateTimeString(), 'tables' => $data], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->info('تم حفظ لقطة ' . count($data) . " جدولاً في {$out}");

        return self::SUCCESS;
    }

    /** @return ?array<string, mixed> */
    private function read(string $path): ?array
    {
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($data) || ! isset($data['tables'])) {
            $this->error("ملف اللقطة غير موجود أو غير صالح: {$path}");

            return null;
        }

        return $data;
    }
}
