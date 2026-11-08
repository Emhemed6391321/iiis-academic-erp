<?php

namespace App\Console\Commands;

use App\Services\Documents\TemplatePreview;
use App\Models\DocumentType;
use Illuminate\Console\Command;

/**
 * documents:bench {--count=100} {--type=DIPLOMA_PASS_FORM} (feature 006 T070). DEVELOPMENT ONLY: refuses to run when APP_ENV=production.
 * Measures the render step (payload + renderer) on sample data: it allocates no serial, writes no archive file and no database row,
 * so it can never touch real documents. Reports total/average time and peak memory.
 */
class DocumentsBench extends Command
{
    protected $signature = 'documents:bench {--count=100} {--type=DIPLOMA_PASS_FORM}';

    protected $description = 'Development only: time the rendering of N sample documents (no serials, no archive, no rows)';

    public function handle(TemplatePreview $preview): int
    {
        if (app()->environment('production')) {
            $this->error('هذا الأمر للتطوير فقط ولا يعمل في بيئة الإنتاج.');

            return self::FAILURE;
        }

        $count = max(1, (int) $this->option('count'));
        $type = DocumentType::query()->where('code', (string) $this->option('type'))->first();
        $template = $type?->publishedTemplate(null);
        if ($type === null || $template === null) {
            $this->error('نوع الوثيقة أو قالبه المنشور غير موجود.');

            return self::FAILURE;
        }

        $times = [];
        for ($i = 0; $i < $count; $i++) {
            $start = microtime(true);
            $preview->render($template, now()); // sample payload + the configured renderer: no serial, no archive, no row
            $times[] = microtime(true) - $start;
        }

        $this->table(['count', 'total s', 'avg s', 'max s', 'peak MB'], [[
            $count, round(array_sum($times), 2), round(array_sum($times) / $count, 3), round(max($times), 3), round(memory_get_peak_usage(true) / 1048576, 1),
        ]]);

        return self::SUCCESS;
    }
}
