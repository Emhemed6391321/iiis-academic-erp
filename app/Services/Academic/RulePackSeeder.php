<?php

namespace App\Services\Academic;

use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Seeds one DRAFT rule-set version (version 1) per academic year from the typed data files database/data/academic/rulepack_*.php
 * (feature 003 T087, data-model 4.2). Rules of the migration that calls it:
 *  - nothing is ever published or frozen, and a year that already owns any version is left untouched (an office edit
 *    survives every rerun);
 *  - a year, a level or a subject that is not in the database yet is skipped and picked up by a later run;
 *  - every value the client has not confirmed becomes a SEED_ASSUMPTION review item (one per topic and version);
 *  - one summary ACADEMIC_SEED_APPLIED audit entry is written, only when something was created;
 *  - no academic number lives in this class: values come from the data files and are editable per year afterwards.
 */
final class RulePackSeeder
{
    private const PACKS = ['rulepack_2015', 'rulepack_2017', 'rulepack_2018plus'];
    private const TABLES = ['academic_years', 'study_years', 'subjects', 'rule_sets', 'rule_set_versions', 'subject_rules', 'rule_simulation_cases'];

    public function __construct(
        private readonly ReviewItemRecorder $review,
        private readonly AuditLedger $ledger,
    ) {}

    /** @return array{rule_sets_created: int, versions_created: int, rules_created: int, simulation_cases_created: int, years_skipped: string[]} */
    public function run(): array
    {
        $stats = ['rule_sets_created' => 0, 'versions_created' => 0, 'rules_created' => 0, 'simulation_cases_created' => 0, 'years_skipped' => []];
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                return $stats;
            }
        }
        $levels = DB::table('study_years')->pluck('id', 'level_order')->map(fn ($id) => (int) $id)->all();
        if ($levels === []) {
            return $stats; // the structure is not seeded yet; a later run does the work
        }

        DB::transaction(function () use (&$stats, $levels): void {
            foreach (self::PACKS as $file) {
                $pack = require database_path("data/academic/{$file}.php");
                foreach ($pack['years'] as $label) {
                    if (! $this->seedYear($pack, $label, $levels, $stats)) {
                        $stats['years_skipped'][] = $label;
                    }
                }
            }
            $stats['simulation_cases_created'] = $this->seedSimulationCases($levels);

            if ($stats['versions_created'] > 0 || $stats['simulation_cases_created'] > 0) {
                $this->ledger->record(new AuditRecord(
                    eventType: 'ACADEMIC_SEED_APPLIED',
                    entityType: 'rule_packs',
                    description: 'بذر حزم القواعد والمسودات من ملفات rulepack_*',
                    payload: $stats,
                ), allowSystemActor: true);
            }
        });

        return $stats;
    }

    /**
     * @param  array<string, mixed>  $pack
     * @param  array<int, int>  $levels  level order => study year id
     * @param  array<string, mixed>  $stats
     * @return bool false when the year was skipped (missing year/subject/level, or it already has a version)
     */
    private function seedYear(array $pack, string $label, array $levels, array &$stats): bool
    {
        $yearId = DB::table('academic_years')->where('code', $label)->orWhere('label_gregorian', $label)->orderBy('id')->value('id');
        if ($yearId === null) {
            return false;
        }
        $setId = DB::table('rule_sets')->where('academic_year_id', $yearId)->value('id');
        if ($setId !== null && DB::table('rule_set_versions')->where('rule_set_id', $setId)->exists()) {
            return false;
        }

        $rows = [];
        foreach ($pack['rules'] as $rule) {
            $subjectId = $this->subjectId($rule['subject']);
            if ($subjectId === null || ! isset($levels[$rule['level']])) {
                return false;
            }
            $rows[] = ['rule' => $rule, 'subject_id' => $subjectId];
        }

        if ($setId === null) {
            $setId = DB::table('rule_sets')->insertGetId(['academic_year_id' => $yearId, 'created_at' => now(), 'updated_at' => now()]);
            $stats['rule_sets_created']++;
        }

        $policy = array_replace_recursive($pack['policy'], $pack['policy_overrides'][$label] ?? []);
        $versionId = DB::table('rule_set_versions')->insertGetId([
            'rule_set_id' => $setId, 'version_no' => 1, 'status' => 'DRAFT',
            'policy' => json_encode($policy, JSON_UNESCAPED_UNICODE), 'policy_schema_version' => $policy['schema_version'] ?? 1,
            'row_version' => 1, 'notes' => 'مسودة مبذورة من حزمة ' . $pack['pack'] . ' وتحتاج مراجعة مكتب الدراسات قبل النشر.',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $stats['versions_created']++;

        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table('subject_rules')->insert(array_map(fn (array $item) => $this->row($versionId, $levels, $item['rule'], $item['subject_id']), $chunk));
        }
        $stats['rules_created'] += count($rows);

        foreach ($pack['assumptions'] as $assumption) {
            $this->review->record('SEED_ASSUMPTION', 'rule_version.' . $assumption['topic'], $versionId, [
                'year' => $label, 'pack' => $pack['pack'], 'topic' => $assumption['topic'], 'note' => $assumption['note'],
            ]);
        }

        return true;
    }

    /**
     * @param  array<int, int>  $levels
     * @param  array<string, mixed>  $rule
     * @return array<string, mixed>
     */
    private function row(int $versionId, array $levels, array $rule, int $subjectId): array
    {
        $row = [
            'rule_set_version_id' => $versionId, 'study_year_id' => $levels[$rule['level']], 'subject_id' => $subjectId,
            'enrollment_type' => $rule['enrollment_type'], 'row_version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ];
        foreach (array_diff(array_keys($rule), ['level', 'subject', 'enrollment_type']) as $field) {
            $row[$field] = $field === 'terms' ? json_encode($rule['terms'], JSON_UNESCAPED_UNICODE) : $rule[$field];
        }

        return $row;
    }

    /** official code (int) or internal code of a legacy subject (string) -> subjects.id */
    private function subjectId(int|string $reference): ?int
    {
        $query = DB::table('subjects');
        $id = is_int($reference) ? $query->where('official_code', $reference)->value('id') : $query->where('internal_code', $reference)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** @param array<int, int> $levels */
    private function seedSimulationCases(array $levels): int
    {
        $created = 0;
        foreach (require database_path('data/academic/simulation_cases.php') as $case) {
            if (! isset($levels[$case['level']]) || DB::table('rule_simulation_cases')->where('name', $case['name'])->exists()) {
                continue;
            }
            DB::table('rule_simulation_cases')->insert([
                'name' => $case['name'], 'study_year_id' => $levels[$case['level']], 'enrollment_type' => $case['enrollment_type'],
                'round' => $case['round'], 'marks' => json_encode($case['marks']), 'flags' => json_encode($case['flags']),
                'expected' => json_encode($case['expected'], JSON_UNESCAPED_UNICODE), 'is_golden' => $case['is_golden'],
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $created++;
        }

        return $created;
    }
}
