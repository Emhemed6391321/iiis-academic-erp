<?php

namespace Database\Seeders;

use App\Models\Import\ImportBatch;
use App\Models\User;
use App\Services\Import\ImportUploadService;
use App\Services\Import\StagingPipeline;
use App\Services\Import\TemplateSpec;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * A small DEMO batch (at most 100 student rows) uploaded and validated, never approved or executed, so a developer or the IT officer
 * can walk the import screen. Not part of DatabaseSeeder; refuses to run in production. Nothing reaches a live table.
 *
 *   php artisan db:seed --class=ImportFixtureSeeder
 */
class ImportFixtureSeeder extends Seeder
{
    public const ROWS = 60;

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('ImportFixtureSeeder يرفض العمل في بيئة الإنتاج.');
        }
        $user = User::query()->whereHas('role', fn ($q) => $q->whereIn('name', ['hq_it_office', 'super_admin']))->orderBy('id')->first()
            ?? throw new RuntimeException('لا مستخدم مركزي لرفع الدفعة التجريبية باسمه.');

        $path = tempnam(sys_get_temp_dir(), 'impdemo') . '.csv';
        $fh = fopen($path, 'wb');
        fputcsv($fh, TemplateSpec::headers('students'), ',', '"', '');
        $names = ['محمد', 'أحمد', 'علي', 'عمر', 'خالد', 'يوسف'];
        for ($i = 1; $i <= self::ROWS; $i++) {
            $row = [
                'identity_national_id' => '2198' . str_pad((string) (90000000 + $i), 8, '0', STR_PAD_LEFT), 'legacy_study_number' => '9074' . str_pad((string) $i, 5, '0', STR_PAD_LEFT),
                'first_name' => $names[$i % 6], 'father_name' => $names[($i + 1) % 6], 'grandfather_name' => $names[($i + 2) % 6], 'family_name' => 'تجريبي' . $i,
                'gender_code' => (string) (($i % 2) + 1), 'birth_date' => sprintf('2000-%02d-%02d', ($i % 12) + 1, ($i % 27) + 1),
            ];
            fputcsv($fh, array_map(fn (string $h) => (string) ($row[$h] ?? ''), TemplateSpec::headers('students')), ',', '"', '');
        }
        fclose($fh);

        Auth::login($user);
        try {
            $batch = app(ImportUploadService::class)->store($user, 'students', new UploadedFile($path, 'demo-students.csv', null, null, true), null);
            $pipeline = app(StagingPipeline::class);
            for ($n = 0; $n < 40 && in_array($batch->status, StagingPipeline::ACTIVE, true); $n++) {
                $batch = $pipeline->advance($batch, 15);
            }
        } finally {
            @unlink($path);
            Auth::logout();
        }
        $this->command?->info('دفعة تجريبية: ' . ImportBatch::query()->latest('id')->value('public_no') . ' (لم تُعتمد ولم تُنفَّذ).');
    }
}
