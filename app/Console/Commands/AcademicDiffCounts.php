<?php

namespace App\Console\Commands;

use App\Services\Academic\CountsSnapshot;
use Illuminate\Console\Command;

/**
 * academic:diff-counts BEFORE AFTER - compares two snapshots from academic:snapshot-counts (SC-008). Only the allowed
 * growth list (plan.md step 4) and brand-new tables may differ; any other difference fails (exit 1).
 */
class AcademicDiffCounts extends Command
{
    protected $signature = 'academic:diff-counts {before : لقطة قبل} {after : لقطة بعد} {--allow= : جداول إضافية يُسمح لها بالزيادة، مفصولة بفاصلة}';

    protected $description = 'مقارنة لقطتين لعدد الصفوف والبصمات؛ أي فرق غير مسموح = فشل';

    public function handle(CountsSnapshot $snapshot): int
    {
        $before = $this->read((string) $this->argument('before'));
        $after = $this->read((string) $this->argument('after'));
        if ($before === null || $after === null) {
            return self::FAILURE;
        }

        $extra = $this->option('allow') ? array_values(array_filter(array_map('trim', explode(',', (string) $this->option('allow'))))) : [];
        $result = $snapshot->diff($before['tables'], $after['tables'], $extra);

        $this->line('جداول متطابقة تماماً: ' . count($result['identical']));
        foreach ($result['allowed'] as $line) {
            $this->line('  ' . $line);
        }
        foreach ($result['new_tables'] as $table) {
            $this->line("  {$table}: جدول جديد (مسموح)");
        }
        foreach ($result['failures'] as $line) {
            $this->error('  فرق غير مسموح — ' . $line);
        }

        if ($result['failures'] !== []) {
            $this->error('فشل: ' . count($result['failures']) . ' جدول تغيّر بما لا يسمح به الترحيل.');

            return self::FAILURE;
        }
        $this->info('سليم: لا فرق غير مسموح.');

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
