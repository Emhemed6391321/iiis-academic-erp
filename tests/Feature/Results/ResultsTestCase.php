<?php

namespace Tests\Feature\Results;

use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\RuleSetVersion;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Academic\EnrollmentLedger;
use App\Services\Academic\RuleSetVersionService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Marks\BuildsSheets;
use Tests\Feature\Marks\MarksTestCase;

/**
 * T003: base and fixtures for the 005 (results, rounds, promotion) tests.
 *
 *  - two academic years with DIFFERENT year policies (year A = the fixture year of MarksTestCase, year B = a second year):
 *      A: absence limit {REGULAR:4, INTISAB:3}, excused absence -> SECOND_ROUND, intisab_min_age 22, appeals 3 subjects / 3 days
 *      B: absence limit {REGULAR:3, INTISAB:3}, excused absence -> SPECIAL_EXAM, intisab_min_age 19, appeals 2 subjects / 5 days
 *  - a six-enrollment cohort per branch (all pass, one fail, 4 unexcused absence days, excused absence, fail in round 2, level-3 pass)
 *  - approved 004 sheets and marks through the 004 factories (no API, no rule engine involved)
 *  - users per role (DIR, HQX, BM, BEO); the existing Tripoli branch_manager QA account is for manual checks only.
 */
abstract class ResultsTestCase extends MarksTestCase
{
    use BuildsSheets;

    /** Year B (policy B); year A is $this->yearId. */
    protected int $yearBId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->superAdmin());
        $this->yearBId = app(AcademicYearLifecycleService::class)->create([
            'code' => '2032-2033', 'name' => 'عام 2032-2033', 'start_date' => '2032-09-01', 'end_date' => '2033-06-30',
        ])->id;
    }

    // ------------------------------------------------------------------ year policies

    /** @return callable(array<string,mixed>):array<string,mixed> */
    protected function policyA(): callable
    {
        return function (array $raw): array {
            $raw['policy']['second_round']['absence_limit_by_type'] = ['REGULAR' => 4, 'INTISAB' => 3];
            $raw['policy']['second_round']['excused_absence_treatment'] = 'SECOND_ROUND';
            $raw['policy']['registration_age']['intisab_min_age'] = 22;
            $raw['policy']['appeals'] = ['max_subjects' => 3, 'deadline_days' => 3, 'failed_only' => true, 'day_counting' => 'ANNOUNCEMENT_IS_DAY_1'];

            return $raw;
        };
    }

    /** @return callable(array<string,mixed>):array<string,mixed> */
    protected function policyB(): callable
    {
        return function (array $raw): array {
            $raw['policy']['second_round']['absence_limit_by_type'] = ['REGULAR' => 3, 'INTISAB' => 3];
            $raw['policy']['second_round']['excused_absence_treatment'] = 'SPECIAL_EXAM';
            $raw['policy']['registration_age']['intisab_min_age'] = 19;
            $raw['policy']['appeals'] = ['max_subjects' => 2, 'deadline_days' => 5, 'failed_only' => true, 'day_counting' => 'NEXT_DAY'];

            return $raw;
        };
    }

    /** Publishes a rule version of the golden pack for $yearId with the given policy mutation. */
    protected function publishRulesFor(int $yearId, ?callable $mutate = null): RuleSetVersion
    {
        $this->actingAs($this->superAdmin());

        return app(RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($this->draftFromFixture($yearId, 'y2018_plus', $mutate)));
    }

    protected function publishBothYears(): void
    {
        $this->publishRulesFor($this->yearId, $this->policyA());
        $this->publishRulesFor($this->yearBId, $this->policyB());
    }

    // ------------------------------------------------------------------ enrollments

    protected function enrollIn(int $yearId, Branch $branch, string $type = 'REGULAR', int $level = 1): StudentEnrollment
    {
        $this->actingAs($this->superAdmin());
        $student = $this->enrollStudent($branch, ['study_type' => $type === 'INTISAB' ? 'INTISAB' : 'REGULAR']);

        return app(EnrollmentLedger::class)->create([
            'student_id' => $student->id, 'academic_year_id' => $yearId, 'study_year_id' => $this->level($level)->id,
            'branch_id' => $branch->id, 'enrollment_type' => $type, 'source' => 'MANUAL', 'department_id' => $student->department_id,
        ]);
    }

    /**
     * Six enrollments of one branch for the cohort scenarios. Keys: pass, fail, absent4, excused, round2fail, level3.
     *
     * @return array<string, StudentEnrollment>
     */
    protected function cohort(Branch $branch, ?int $yearId = null): array
    {
        $yearId ??= $this->yearId;

        return [
            'pass' => $this->enrollIn($yearId, $branch, 'REGULAR', 1),
            'fail' => $this->enrollIn($yearId, $branch, 'REGULAR', 1),
            'absent4' => $this->enrollIn($yearId, $branch, 'REGULAR', 1),
            'excused' => $this->enrollIn($yearId, $branch, 'REGULAR', 1),
            'round2fail' => $this->enrollIn($yearId, $branch, 'REGULAR', 2),
            'level3' => $this->enrollIn($yearId, $branch, 'REGULAR', 3),
        ];
    }

    // ------------------------------------------------------------------ approved 004 sheets (factories)

    /** A branch-approved or centrally approved sheet created straight through the 004 factory (no workflow). */
    protected function approvedSheet(Branch $branch, int $level, int $subjectCode, string $period = 'S2_EXAM', string $round = 'FIRST', ?int $yearId = null, string $component = 'EXAM', bool $central = false): MarkSheet
    {
        return MarkSheet::factory()->create([
            'branch_id' => $branch->id,
            'academic_year_id' => $yearId ?? $this->yearId,
            'study_level_id' => $this->level($level)->id,
            'subject_id' => $this->subjectByCode($subjectCode),
            'period_key' => $period,
            'round' => $round,
            'component' => $component,
            'requires_central' => $central,
            'status' => $central ? MarkSheet::STATUS_CENTRAL_APPROVED : MarkSheet::STATUS_BRANCH_APPROVED,
        ]);
    }

    /** @param  float|string|null  $valueOrStatus  a number = VALUE; 'ABSENT_EXCUSED' | 'ABSENT_UNEXCUSED' | 'CHEATING' | null = EMPTY */
    protected function putMark(MarkSheet $sheet, StudentEnrollment $enrollment, float|string|null $valueOrStatus): Mark
    {
        $attrs = ['mark_sheet_id' => $sheet->id, 'enrollment_id' => $enrollment->id, 'branch_id' => $sheet->branch_id, 'max_value' => 100];
        if (is_float($valueOrStatus) || is_int($valueOrStatus)) {
            $attrs += ['raw_value' => $valueOrStatus, 'entry_status' => Mark::VALUE];
        } elseif (is_string($valueOrStatus)) {
            $attrs += ['raw_value' => null, 'entry_status' => $valueOrStatus];
        }

        return Mark::factory()->create($attrs);
    }

    /**
     * Approved sheets for every subject of a level (S1/S2 coursework and exam, the periods the golden pack's terms need) with
     * the marks each enrollment's preset gives. Caps come from the year's published snapshot, so presets scale with the pack.
     * Presets: pass | fail1 | fail3 | absent_unexcused | absent4 | absent_excused | blind (no cells for the exemptible subject)
     * or a callable (int $subjectCode, string $field, float $cap): float|string|null (null = no cell at all).
     *
     * @param  array<int, string|callable>  $presets  enrollment id => preset
     * @return array<string, MarkSheet>  "code:period" => sheet
     */
    protected function approveLevelMarks(Branch $branch, int $level, array $presets, string $type = 'REGULAR', ?int $yearId = null, ?array $onlyCodes = null): array
    {
        $yearId ??= $this->yearId;
        $snapshot = app(\App\Services\Academic\RuleSetResolver::class)->effectiveFor($yearId);
        $periods = ['S1_COURSEWORK' => ['S1', 'coursework'], 'S1_EXAM' => ['S1', 'exam'], 'S2_COURSEWORK' => ['S2', 'coursework'], 'S2_EXAM' => ['S2', 'exam']];
        $enrollments = StudentEnrollment::withoutGlobalScopes()->whereIn('id', array_keys($presets))->get()->keyBy('id');

        $sheets = [];
        foreach ($snapshot->subjectRules($level, $type) as $rule) {
            $code = (int) $rule->officialCode;
            if ($onlyCodes !== null && ! in_array($code, $onlyCodes, true)) {
                continue;
            }
            foreach ($periods as $period => [$termKey, $field]) {
                $term = collect($rule->terms)->firstWhere('key', $termKey);
                $cap = ($field === 'exam' ? $term->maxExam : $term->maxCoursework) / 100;
                if ($cap <= 0) {
                    continue; // the field does not exist for this enrollment type (Intisab coursework)
                }
                $sheet = $this->approvedSheet($branch, $level, $code, $period, 'FIRST', $yearId, strtoupper($field));
                foreach ($presets as $enrollmentId => $preset) {
                    $value = is_callable($preset) ? $preset($code, $field, (float) $cap) : $this->presetValue($preset, $code, $field, (float) $cap);
                    if ($value !== null) {
                        $this->putMark($sheet, $enrollments[$enrollmentId], $value);
                    }
                }
                $sheets["{$code}:{$period}"] = $sheet;
            }
        }

        return $sheets;
    }

    private function presetValue(string $preset, int $code, string $field, float $cap): float|string|null
    {
        $pass = round($cap * 0.8, 2);
        $fail = round($cap * 0.2, 2);

        return match ($preset) {
            'pass' => $pass,
            'fail1' => $code === 1101 ? $fail : $pass,
            'fail3' => in_array($code, [1101, 1102, 1103], true) ? $fail : $pass,
            'absent_unexcused' => $code === 1101 && $field === 'exam' ? 'ABSENT_UNEXCUSED' : $pass,
            'absent4' => in_array($code, [1101, 1102, 1103, 1104], true) && $field === 'exam' ? 'ABSENT_UNEXCUSED' : $pass,
            'absent_excused' => $code === 1101 && $field === 'exam' ? 'ABSENT_EXCUSED' : $pass,
            'blind' => $code === 1111 ? null : $pass,
            default => throw new \InvalidArgumentException("preset {$preset}"),
        };
    }

    /** A year whose PUBLISHED version holds the retired fail outcome, as a version published before its retirement would. */
    protected function yearWithRetiredFailOutcome(string $code): int
    {
        $id = $this->yearWithPolicy($code, fn (array $raw): array => $raw);
        $setId = \Illuminate\Support\Facades\DB::table('rule_sets')->where('academic_year_id', $id)->value('id');
        $version = \Illuminate\Support\Facades\DB::table('rule_set_versions')->where('rule_set_id', $setId)->orderByDesc('id')->first();
        $policy = json_decode((string) $version->policy, true);
        $policy['second_round']['fail_outcome'] = 'REPEAT_YEAR_IF_UNEXCUSED_ABSENT_AND_FAIL';
        $snapshot = json_decode((string) $version->snapshot, true); // the engine reads the frozen snapshot, not the policy column
        $snapshot['policy']['second_round']['fail_outcome'] = 'REPEAT_YEAR_IF_UNEXCUSED_ABSENT_AND_FAIL';
        \Illuminate\Support\Facades\DB::table('rule_set_versions')->where('id', $version->id)->update(['policy' => json_encode($policy, JSON_UNESCAPED_UNICODE), 'snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            'content_hash' => app(\App\Services\Academic\RuleSetSnapshotBuilder::class)->hash($snapshot)]);

        return $id;
    }

    /** A new academic year (own code and dates) with the golden pack published under $mutate's policy. */
    protected function yearWithPolicy(string $code, callable $mutate): int
    {
        $this->actingAs($this->superAdmin());
        [$from] = explode('-', $code);
        $id = app(AcademicYearLifecycleService::class)->create([
            'code' => $code, 'name' => "عام {$code}", 'start_date' => "{$from}-09-01", 'end_date' => ($from + 1) . '-06-30',
        ])->id;
        $this->publishRulesFor($id, $mutate);

        return $id;
    }

    protected function subjectCode(int $subjectId): int
    {
        return (int) DB::table('subjects')->where('id', $subjectId)->value('official_code');
    }

    // ------------------------------------------------------------------ users

    protected function director(): User
    {
        return $this->hqDirector();
    }

    protected function resultsUser(string $role, ?Branch $branch = null): User
    {
        return $this->userWithRole($role, $branch);
    }

    /** A user whose role holds EXACTLY the given permission codes (to prove that a permission alone opens or closes a route). */
    protected function userWithPermissions(array $codes, ?Branch $branch = null, string $scope = 'BRANCH_SCOPE'): User
    {
        $role = \App\Models\Role::create(['name' => 'probe_' . bin2hex(random_bytes(4)), 'display_name' => 'probe', 'scope_type' => $scope, 'description' => 'probe']);
        $role->permissions()->sync(\App\Models\Permission::whereIn('code', $codes)->pluck('id')->all());

        return User::factory()->create(['role_id' => $role->id, 'branch_id' => $branch?->id, 'must_change_password' => false]);
    }

    protected function yearB(): AcademicYear
    {
        return AcademicYear::findOrFail($this->yearBId);
    }

    /** Opens the 005 module through the real audited switch. */
    protected function openResultsModule(): void
    {
        $this->actingAs($this->superAdmin())
            ->putJson('/api/v1/system/feature-switches/results_rollover', ['open' => true, 'reason' => 'اختبار وحدة النتائج'])
            ->assertOk();
    }
}
