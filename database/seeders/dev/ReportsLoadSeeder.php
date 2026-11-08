<?php

namespace Database\Seeders\dev;

use App\Models\AcademicYear;
use App\Models\Branch;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * DEVELOPMENT ONLY (feature 008 T044): synthetic results at the production scale target - 23 branches x 10 years x 3 levels x ~150
 * students x 12 subjects (~1.2 M subject rows) - inserted straight into the tables 005 owns, in chunks of 1000, so the aggregate
 * engine and the reports can be timed. Distribution: ~75% pass, ~3% absent, the rest fail. It REFUSES to run in production and is
 * NOT in the deploy seeder whitelist; point it at a throwaway database (`database/perf.sqlite`), never at live data.
 *
 *   php artisan reports:bench --seed [--branches=23 --years=10 --per-level=150 --subjects=12]
 */
class ReportsLoadSeeder extends Seeder
{
    private const CHUNK = 1000;

    /** @return array{branches: int, years: int, students: int, enrollments: int, subject_rows: int, seconds: float} */
    public function seed(int $branches = 23, int $years = 10, int $perLevel = 150, int $subjects = 12, int $seed = 1): array
    {
        if (app()->environment('production')) {
            throw new RuntimeException('مولّد الحمل للتطوير فقط ولا يعمل في بيئة الإنتاج.');
        }
        $started = microtime(true);
        mt_srand($seed);
        $now = now()->toDateTimeString();

        $branchIds = Branch::query()->orderBy('id')->limit($branches)->pluck('id')->all();
        for ($i = count($branchIds) + 1; count($branchIds) < $branches; $i++) {
            $branchIds[] = Branch::create(['code' => sprintf('P%03d', $i), 'name' => 'فرع الأداء ' . $i, 'city' => 'طرابلس', 'type' => 'branch'])->id;
        }
        $levelIds = DB::table('study_years')->orderBy('level_order')->limit(3)->pluck('id')->all();
        $subjectIds = DB::table('subjects')->orderBy('id')->limit($subjects)->pluck('id')->all();
        $departmentId = DB::table('departments')->value('id') ?? DB::table('departments')->insertGetId(['name' => 'الشريعة', 'code' => 'PERF', 'created_at' => $now, 'updated_at' => $now]);
        $baseYear = (int) (AcademicYear::query()->min(DB::raw("substr(start_date, 1, 4)")) ?: 2016) - $years - 1;
        $yearIds = [];
        for ($y = 0; $y < $years; $y++) {
            $code = 'PERF-' . ($baseYear + $y);
            $yearIds[] = AcademicYear::query()->where('code', $code)->value('id')
                ?? AcademicYear::create(['name' => $code, 'code' => $code, 'start_date' => ($baseYear + $y) . '-09-01', 'end_date' => ($baseYear + $y + 1) . '-06-30', 'is_current' => false])->id;
        }

        $students = 0;
        $enrollments = 0;
        $subjectRows = 0;
        $studentIds = []; // [branch][level] => ids
        foreach ($branchIds as $b) {
            foreach ($levelIds as $l) {
                $rows = [];
                for ($s = 0; $s < $perLevel; $s++) {
                    $n = ++$students;
                    $nid = '7' . str_pad((string) $n, 11, '0', STR_PAD_LEFT);
                    $rows[] = [
                        'first_name' => 'طالب', 'father_name' => 'أب', 'grandfather_name' => 'جد', 'family_name' => 'ع' . $n, 'mother_name' => 'أم', 'national_id' => $nid,
                        'birth_date' => '2005-01-01', 'birth_place' => 'طرابلس', 'gender' => $n % 4 === 0 ? 'FEMALE' : 'MALE', 'nationality' => 'ليبي', 'nationality_category' => 'LIBYAN',
                        'phone' => '091' . substr($nid, 4, 7), 'guardian_phone' => '092' . substr($nid, 4, 7), 'branch_id' => $b, 'current_study_year_id' => $l,
                        'enrolled_academic_year_id' => $yearIds[0], 'department_id' => $departmentId, 'academic_status' => 'ENROLLED_ACTIVE',
                        'study_type' => 'REGULAR', 'is_archived' => false, 'academic_number' => 'PRF-' . $nid, 'created_at' => $now, 'updated_at' => $now,
                    ];
                }
                foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                    DB::table('students')->insert($chunk);
                }
                $studentIds[$b][$l] = DB::table('students')->where('branch_id', $b)->where('current_study_year_id', $l)->where('academic_number', 'like', 'PRF-%')->orderByDesc('id')->limit($perLevel)->pluck('id')->reverse()->values()->all();
            }
        }

        foreach ($yearIds as $y) {
            foreach ($branchIds as $b) {
                DB::table('result_releases')->updateOrInsert(['branch_id' => $b, 'academic_year_id' => $y, 'round' => 'FIRST'], ['state' => 'CENTRAL_APPROVED', 'created_at' => $now, 'updated_at' => $now]);
                foreach ($levelIds as $l) {
                    $enrollRows = [];
                    foreach ($studentIds[$b][$l] as $i => $studentId) {
                        $enrollRows[] = [
                            'student_id' => $studentId, 'academic_year_id' => $y, 'study_year_id' => $l, 'branch_id' => $b, 'enrollment_type' => 'REGULAR', 'department_id' => $departmentId,
                            'seat_number' => 'S' . $i, 'annual_status' => 'ENROLLED', 'source' => 'MANUAL', 'active_slot' => 1, 'created_at' => $now, 'updated_at' => $now,
                        ];
                    }
                    DB::table('student_enrollments')->insert($enrollRows);
                    $enrollmentIds = DB::table('student_enrollments')->where('academic_year_id', $y)->where('branch_id', $b)->where('study_year_id', $l)->orderBy('id')->pluck('id')->all();
                    $enrollments += count($enrollmentIds);

                    $results = [];
                    $lines = [];
                    foreach ($enrollmentIds as $enrollmentId) {
                        $roll = mt_rand(1, 100);
                        $absent = $roll <= 3;
                        $pass = ! $absent && $roll <= 78;
                        $pct = $absent ? 0 : ($pass ? mt_rand(5000, 9800) / 100 : mt_rand(1500, 4900) / 100);
                        $band = $absent || ! $pass ? 'FAIL' : ($pct >= 85 ? 'EXCELLENT' : ($pct >= 75 ? 'VERY_GOOD' : ($pct >= 65 ? 'GOOD' : 'ACCEPTABLE')));
                        $results[] = [
                            'branch_id' => $b, 'academic_year_id' => $y, 'enrollment_id' => $enrollmentId, 'round' => 'FIRST', 'source' => 'COMPUTED', 'state' => 'APPROVED',
                            'outcome' => $pass ? 'PROMOTED' : 'FAILED', 'percentage' => $pct, 'grade_band' => $band,
                            'detail' => json_encode(['exam_total' => round($pct * 8.8, 2), 'all_absent' => $absent ? 'UNEXCUSED' : null]), 'created_at' => $now, 'updated_at' => $now,
                        ];
                        foreach ($subjectIds as $subjectId) {
                            $subjectPass = $pass || (! $absent && mt_rand(1, 100) <= 55);
                            $lines[] = [
                                'branch_id' => $b, 'enrollment_id' => $enrollmentId, 'subject_id' => $subjectId, 'round' => 'FIRST', 'source' => 'COMPUTED', 'state' => 'APPROVED',
                                'outcome' => $absent ? 'ABSENT' : ($subjectPass ? 'PASS' : 'FAIL'), 'detail' => json_encode(['percentage' => $absent ? 0 : mt_rand(3500, 9900) / 100, 'reason_codes' => []]),
                                'created_at' => $now, 'updated_at' => $now,
                            ];
                        }
                    }
                    foreach (array_chunk($results, self::CHUNK) as $chunk) {
                        DB::table('enrollment_results')->insert($chunk);
                    }
                    foreach (array_chunk($lines, self::CHUNK) as $chunk) {
                        DB::table('subject_results')->insert($chunk);
                    }
                    $subjectRows += count($lines);
                }
            }
        }

        return ['branches' => count($branchIds), 'years' => count($yearIds), 'students' => $students, 'enrollments' => $enrollments, 'subject_rows' => $subjectRows, 'seconds' => round(microtime(true) - $started, 1)];
    }

    public function run(): void
    {
        $this->seed();
    }
}
