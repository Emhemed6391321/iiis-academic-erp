<?php

namespace App\Console\Commands;

use App\Services\Import\TemplateSpec;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Synthetic files for the load test and the rehearsal (T059). REFUSES to run when APP_ENV=production: it also inserts the
 * "already in the system" 20% of the students into the database it runs against, so it must only ever point at a throwaway copy.
 *
 * Deterministic by --seed (same arguments, same bytes). The mix: 20% of the students already exist (exact matches, no change),
 * 2% of the rows carry a scattered error (bad date, short national number), 1% are fuzzy look-alikes of an existing student
 * (same name and birth date, different identity: they need a match review). Files (CSV, the formats the import accepts) are written
 * to --out as students.csv, enrollments.csv and marks-NNN.csv (at most import.max_file_rows rows each).
 *
 * Needs the code tables the real import needs: an active year line for 2018, at least one active branch line and one active subject line.
 */
class ImportPerfSeed extends Command
{
    protected $signature = 'import:perf-seed {--students=1000 : عدد الطلبة} {--marks=10000 : عدد صفوف الدرجات} {--seed=1 : بذرة الحتمية} {--out= : مجلد الإخراج (إلزامي)}';

    protected $description = 'توليد ملفات اصطناعية لاختبار الحمل والبروفة (يرفض العمل في بيئة الإنتاج)';

    private const FIRST = ['محمد', 'أحمد', 'علي', 'عمر', 'خالد', 'يوسف', 'إبراهيم', 'مصطفى', 'سالم', 'عبد الله', 'فرج', 'الصادق', 'مفتاح', 'رمضان'];

    private const FAMILY = ['التاجوري', 'الفيتوري', 'المصراتي', 'الزاوي', 'البرعصي', 'الورفلي', 'الغرياني', 'الطرابلسي', 'السوسي', 'العريبي', 'القذافي', 'الشريف'];

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('يرفض هذا الأمر العمل في بيئة الإنتاج (APP_ENV=production).');

            return 1;
        }
        $out = trim((string) $this->option('out'));
        $students = max(1, (int) $this->option('students'));
        $marks = max(0, (int) $this->option('marks'));
        $seed = (int) $this->option('seed');
        if ($out === '') {
            $this->error('حدّد مجلد الإخراج بالخيار --out.');

            return 1;
        }
        $branches = DB::table('import_code_maps')->where('map_type', 'branch')->where('is_active', true)->whereNotNull('target_id')->orderBy('id')->pluck('external_code')->all();
        $subjects = DB::table('import_code_maps')->where('map_type', 'subject')->where('is_active', true)->whereNotNull('target_id')->orderBy('id')->pluck('external_code')->all();
        $year = DB::table('import_code_maps')->where('map_type', 'year')->where('external_code', '2018')->where('is_active', true)->exists();
        if ($branches === [] || $subjects === [] || ! $year) {
            $this->error('جداول الرموز ناقصة: يلزم رمز معهد فعّال ورمز مقرر فعّال وسطر العام 2018.');

            return 1;
        }
        File::ensureDirectoryExists($out);
        mt_srand($seed);

        $existingEvery = 5;   // every 5th student already exists: 20%
        $errorEvery = 50;     // 2%
        $fuzzyEvery = 100;    // 1%
        $fh = fopen($out . DIRECTORY_SEPARATOR . 'students.csv', 'wb');
        $this->csv($fh, TemplateSpec::headers('students'));
        $valid = [];
        $existingRows = [];
        $firstExisting = null;
        for ($i = 1; $i <= $students; $i++) {
            $nid = '2199' . str_pad((string) (($seed % 1000) * 100000 + $i), 8, '0', STR_PAD_LEFT);
            $row = [
                'identity_national_id' => $nid, 'legacy_study_number' => '3074' . str_pad((string) $i, 5, '0', STR_PAD_LEFT),
                'first_name' => self::FIRST[mt_rand(0, count(self::FIRST) - 1)], 'father_name' => self::FIRST[mt_rand(0, count(self::FIRST) - 1)],
                'grandfather_name' => self::FIRST[mt_rand(0, count(self::FIRST) - 1)], 'family_name' => self::FAMILY[mt_rand(0, count(self::FAMILY) - 1)] . $i,
                'gender_code' => (string) mt_rand(1, 2), 'birth_date' => sprintf('%04d-%02d-%02d', mt_rand(1985, 2003), mt_rand(1, 12), mt_rand(1, 28)),
            ];
            $kind = 'valid';
            if ($i % $existingEvery === 0) {
                $kind = 'existing';
                $existingRows[] = $row;
                $firstExisting ??= $row;
            } elseif ($i % $errorEvery === 1) {
                $kind = 'error';
                $row['birth_date'] = '31/02/' . mt_rand(1990, 2000);
            } elseif ($i % $fuzzyEvery === 2 && $firstExisting !== null) {
                $kind = 'fuzzy';
                // same person on paper (name + birth date of an existing student) under a different identity
                $twin = $existingRows === [] ? $firstExisting : $existingRows[array_rand($existingRows)]; // empty right after a flush
                foreach (['first_name', 'father_name', 'grandfather_name', 'family_name', 'birth_date'] as $k) {
                    $row[$k] = $twin[$k];
                }
            }
            $this->csv($fh, $this->orderedRow('students', $row));
            if ($kind !== 'error') {
                $valid[] = $i;
            }
            if (count($existingRows) >= 500 && $existingRows !== []) {
                $this->insertExisting($existingRows);
                $existingRows = [];
            }
        }
        fclose($fh);
        $this->insertExisting($existingRows);

        $fh = fopen($out . DIRECTORY_SEPARATOR . 'enrollments.csv', 'wb');
        $this->csv($fh, TemplateSpec::headers('enrollments'));
        foreach ($valid as $n => $i) {
            $nid = '2199' . str_pad((string) (($seed % 1000) * 100000 + $i), 8, '0', STR_PAD_LEFT);
            $this->csv($fh, $this->orderedRow('enrollments', ['student_key' => $nid, 'academic_year' => '2018-2019', 'study_level' => '1', 'branch_code' => $branches[$n % count($branches)], 'enrollment_type_code' => '1']));
        }
        fclose($fh);

        $per = (int) config('import.max_file_rows', 100000);
        $written = 0;
        $part = 0;
        $fh = null;
        $count = count($valid);
        $perStudent = $count === 0 ? 0 : min(count($subjects) * 2, max(1, intdiv($marks + $count - 1, $count))); // spread evenly, capped at subjects x 2 terms
        while ($written < $marks && $count > 0) {
            foreach ($valid as $i) {
                for ($s = 0; $s < $perStudent && $written < $marks; $s++) {
                    if ($written % $per === 0) {
                        $fh !== null && fclose($fh);
                        $fh = fopen($out . DIRECTORY_SEPARATOR . sprintf('marks-%03d.csv', ++$part), 'wb');
                        $this->csv($fh, TemplateSpec::headers('marks'));
                    }
                    $nid = '2199' . str_pad((string) (($seed % 1000) * 100000 + $i), 8, '0', STR_PAD_LEFT);
                    $this->csv($fh, $this->orderedRow('marks', [
                        'student_key' => $nid, 'academic_year' => '2018-2019', 'study_level' => '1', 'subject_code' => $subjects[intdiv($s, 2) % count($subjects)], 'term' => $s % 2 === 0 ? 'S1' : 'S2',
                        'round' => '1', 'coursework_mark' => (string) mt_rand(5, 20), 'exam_mark' => (string) mt_rand(10, 40), 'absence_flag' => '0',
                    ]));
                    $written++;
                }
                if ($written >= $marks) {
                    break 2;
                }
            }
            break; // one pass over the students already gives students x subjects x 2 rows; asking for more is capped
        }
        $fh !== null && fclose($fh);

        $this->info("كُتبت الملفات في {$out}: {$students} طالباً (20% موجودون، 2% أخطاء، 1% تقارب)، {$written} صف درجات في {$part} ملفاً.");
        $this->line('هذه أرقام توليد اصطناعي للحمل المحلي ولا تُعدّ بوابة إصدار؛ بوابة G7 تُسجَّل على الخادم المرجعي.');

        return 0;
    }

    /** @param  array<string, string>  $row @return array<int, string> */
    private function orderedRow(string $type, array $row): array
    {
        return array_map(fn (string $h) => (string) ($row[$h] ?? ''), TemplateSpec::headers($type));
    }

    /** @param  resource  $fh */
    private function csv($fh, array $line): void
    {
        fputcsv($fh, $line, ',', '"', '');
    }

    /** @param  array<int, array<string, string>>  $rows */
    private function insertExisting(array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $branch = DB::table('branches')->where('is_active', true)->min('id') ?? DB::table('branches')->min('id');
        $dept = DB::table('departments')->min('id');
        $level = DB::table('study_years')->min('id');
        $year = DB::table('academic_years')->orderBy('start_date')->value('id');
        $now = now()->toDateTimeString();
        $records = array_map(fn (array $r) => [
            'national_id' => $r['identity_national_id'], 'branch_id' => $branch, 'department_id' => $dept, 'current_study_year_id' => $level, 'enrolled_academic_year_id' => $year,
            'first_name' => $r['first_name'], 'father_name' => $r['father_name'], 'grandfather_name' => $r['grandfather_name'], 'family_name' => $r['family_name'], 'mother_name' => '',
            'gender' => $r['gender_code'] === '2' ? 'FEMALE' : 'MALE', 'birth_date' => $r['birth_date'], 'birth_place' => '', 'nationality' => 'ليبي', 'nationality_category' => 'LIBYAN',
            'phone' => '', 'guardian_phone' => '', 'study_type' => 'REGULAR', 'academic_status' => 'GRADUATED', 'is_special_needs' => 0, 'has_disability' => 0, 'is_archived' => 0,
            'studied_abroad' => 0, 'computer_exempt' => 0, 'created_at' => $now, 'updated_at' => $now,
        ], $rows);
        foreach (array_chunk($records, 500) as $part) {
            DB::table('students')->insertOrIgnore($part);
        }
    }
}
