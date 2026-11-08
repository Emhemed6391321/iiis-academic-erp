<?php

namespace App\Services\Import;

use App\Services\Academic\SubjectNameNormalizer;
use Illuminate\Support\Facades\DB;

/**
 * Read-only reference lookups the committers share: the editable code tables, the academic structure and "who is this
 * student_key". Loaded once per executor run (the code tables are tiny); person lookups are batched `whereIn` queries.
 */
class ImportLookups
{
    /** @var array<string, array<string, array<int, object>>>|null map_type => code => academic_year_id(0 = any) => line */
    private ?array $codes = null;

    /** @var array<string, array<string, array<int, object>>>|null */
    private ?array $names = null;

    /** @var array<int, int>|null level order => study year id */
    private ?array $levels = null;

    /** @var array<int, int>|null study year id => level order */
    private ?array $levelOrders = null;

    public function flush(): void
    {
        $this->codes = $this->names = $this->levels = $this->levelOrders = null;
    }

    private function load(): void
    {
        if ($this->codes !== null) {
            return;
        }
        $this->codes = $this->names = [];
        foreach (DB::table('import_code_maps')->where('is_active', true)->get() as $m) {
            $year = (int) ($m->academic_year_id ?? 0);
            if ($m->external_code !== null) {
                $this->codes[$m->map_type][(string) $m->external_code][$year] = $m;
            }
            if ($m->historical_name !== null) {
                $this->names[$m->map_type][SubjectNameNormalizer::normalize((string) $m->historical_name)][$year] = $m;
            }
        }
        $this->levels = DB::table('study_years')->pluck('id', 'level_order')->map(fn ($v) => (int) $v)->all();
        $this->levelOrders = array_flip($this->levels);
    }

    public function line(string $type, ?string $code, ?int $yearId = null): ?object
    {
        $this->load();
        $byYear = $this->codes[$type][(string) $code] ?? null;

        return $byYear === null ? null : ($byYear[(int) $yearId] ?? $byYear[0] ?? reset($byYear));
    }

    public function yearId(int $startYear): ?int
    {
        $line = $this->line('year', (string) $startYear);

        return $line?->target_id === null ? null : (int) $line->target_id;
    }

    public function levelId(int $order): ?int
    {
        $this->load();

        return $this->levels[$order] ?? null;
    }

    public function levelOrder(int $studyYearId): ?int
    {
        $this->load();

        return $this->levelOrders[$studyYearId] ?? null;
    }

    public function branchId(string $code, ?int $yearId): ?int
    {
        $line = $this->line('branch', $code, $yearId);

        return $line?->target_id === null ? null : (int) $line->target_id;
    }

    public function enrollmentType(string $code): ?string
    {
        return $this->line('enrollment_type', $code)?->internal_code;
    }

    public function departmentId(string $code): ?int
    {
        $line = $this->line('section', $code);

        return $line?->target_id === null ? null : (int) $line->target_id;
    }

    public function subjectId(string $code, string $name, ?int $yearId): ?int
    {
        $this->load();
        if ($code !== '') {
            $line = $this->line('subject', $code, $yearId);

            return $line?->target_id === null ? null : (int) $line->target_id;
        }
        if ($name === '') {
            return null;
        }
        $byYear = $this->names['subject'][SubjectNameNormalizer::normalize($name)] ?? null;
        $line = $byYear === null ? null : ($byYear[(int) $yearId] ?? $byYear[0] ?? null);

        return $line?->target_id === null ? null : (int) $line->target_id;
    }

    /**
     * The live students each key points at (national id, passport, administrative number, ministry number, legacy number).
     *
     * @param  string[]  $keys
     * @return array<string, int[]> key => student ids (empty = unknown, several = ambiguous)
     */
    public function studentsByKey(array $keys): array
    {
        $variants = [];
        foreach ($keys as $key) {
            $variants[$key] = array_values(array_unique([$key, mb_strtoupper($key)]));
        }
        $all = array_values(array_unique(array_merge(...array_values($variants ?: [[]]))));
        $found = [];
        foreach (array_chunk($all, (int) config('import.lookup_batch', 1000)) as $part) {
            foreach (['national_id', 'passport_number', 'administrative_number', 'ministry_student_id'] as $col) {
                foreach (DB::table('students')->whereNull('import_voided_at')->whereIn($col, $part)->get(['id', $col]) as $s) {
                    $found[(string) $s->{$col}][(int) $s->id] = true;
                }
            }
            foreach (DB::table('legacy_study_numbers')->whereNull('import_voided_at')->whereIn('number', $part)->get(['student_id', 'number']) as $l) {
                $found[(string) $l->number][(int) $l->student_id] = true;
            }
        }
        $out = [];
        foreach ($variants as $key => $list) {
            $ids = [];
            foreach ($list as $v) {
                foreach ($found[$v] ?? [] as $id => $_) {
                    $ids[$id] = true;
                }
            }
            $out[$key] = array_keys($ids);
        }

        return $out;
    }
}
