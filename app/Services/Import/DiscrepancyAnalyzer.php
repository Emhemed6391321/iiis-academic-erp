<?php

namespace App\Services\Import;

use App\Domain\Rules\Engine\BandResolver;
use App\Domain\Rules\Snapshot\RuleSetSnapshot;
use App\Models\Import\ImportBatch;
use App\Models\Results\EnrollmentResult;
use App\Models\StudentEnrollment;
use App\Services\Academic\NoEffectiveRuleSet;
use App\Services\Academic\RuleSetIntegrityException;
use App\Services\Academic\RuleSetResolver;
use App\Services\Results\Dto\Evaluation;
use App\Services\Results\Dto\Incomplete;
use App\Services\Results\ResultComputationService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The discrepancy phase (US9, Q-007a, FR-028..FR-030). For every imported enrollment that has an official result stored AS ISSUED
 * (IMPORTED_OFFICIAL) the marks are computed in parallel with the rule set of THAT enrollment's own year (never the current
 * year's), through ResultComputationService::evaluate (which drives the pure RuleEngine; evaluating writes nothing). The only thing
 * written is a line in import_discrepancies for each difference; the official result is never changed.
 *
 *   kinds: total, percentage, pass_fail (official pass versus computed pass), overall_result (same side, other outcome),
 *          grade_band (band of the official percentage versus the computed band), missing_subject (a subject with no marks).
 *
 * A year without a published or frozen pack is skipped with a W_NO_RULESET note. An enrollment with no marks at all is not compared
 * (the marks file may simply not be imported yet). In `computed` mode (chosen per year at approval) the FIRST-round result is also
 * stored as source COMPUTED beside the official FINAL one, but only where nobody computed that enrollment before; those rows
 * carry the batch id so a rollback voids them.
 */
class DiscrepancyAnalyzer
{
    public const KINDS = ['total', 'percentage', 'pass_fail', 'overall_result', 'grade_band', 'missing_subject'];

    public const KIND_LABELS = [
        'total' => 'المجموع', 'percentage' => 'النسبة المئوية', 'pass_fail' => 'النجاح والرسوب', 'overall_result' => 'النتيجة العامة',
        'grade_band' => 'تقدير النسبة', 'missing_subject' => 'مقرر بلا درجات',
    ];

    private const PASSING = ['PROMOTED', 'GRADUATED'];

    /** @var array<int, ?RuleSetSnapshot> */
    private array $snapshots = [];

    public function __construct(
        private readonly RuleSetResolver $rules,
        private readonly ResultComputationService $computation,
        private readonly ImportAuditor $auditor,
    ) {}

    /** The pack in force for a year, or null when none is published/frozen (or it fails its integrity check). */
    public function snapshotFor(int $yearId): ?RuleSetSnapshot
    {
        if (! array_key_exists($yearId, $this->snapshots)) {
            try {
                $this->snapshots[$yearId] = $this->rules->effectiveFor($yearId);
            } catch (NoEffectiveRuleSet|RuleSetIntegrityException) {
                $this->snapshots[$yearId] = null;
            }
        }

        return $this->snapshots[$yearId];
    }

    /**
     * One chunk of the `discrepancy` phase (runner protocol). The cursor is the last enrollment id looked at.
     *
     * @return array<string, mixed>
     */
    public function chunk(ImportBatch $batch, int $size): array
    {
        $ids = $this->targets($batch, (int) $batch->cursor_row_id, $size);
        if ($ids === []) {
            $batch->phase = 'done';

            return ['processed' => 0, 'done' => true, 'cursor' => 0, 'audit' => false];
        }
        $this->snapshots = [];
        $modes = (array) json_decode((string) $batch->result_mode_json, true);
        $created = [];
        $analysed = 0;
        $enrollments = StudentEnrollment::withoutGlobalScopes()->whereIn('id', $ids)->orderBy('id')->get()->keyBy('id');
        $official = EnrollmentResult::withoutGlobalScopes()->whereIn('enrollment_id', $ids)->where('round', EnrollmentResult::ROUND_FINAL)
            ->where('source', EnrollmentResult::SOURCE_IMPORTED_OFFICIAL)->whereNull('import_voided_at')->get()->keyBy('enrollment_id');
        $years = DB::table('academic_years')->whereIn('id', $enrollments->pluck('academic_year_id')->unique())->pluck('code', 'id')->all();

        foreach ($ids as $id) {
            $e = $enrollments[$id] ?? null;
            $o = $official[$id] ?? null;
            if ($e === null || $o === null) {
                continue;
            }
            $analysed++;
            $snapshot = $this->snapshotFor((int) $e->academic_year_id);
            if ($snapshot === null) {
                $this->noRules($batch, $e, (string) ($years[$e->academic_year_id] ?? $e->academic_year_id));

                continue;
            }
            $eval = $this->computation->evaluate($e, EnrollmentResult::ROUND_FIRST, $snapshot);
            array_push($created, ...($eval instanceof Evaluation ? $this->compare($batch, $e, $o, $eval, $snapshot) : $this->missing($batch, $e, $eval, $snapshot)));

            if ($eval instanceof Evaluation && ($modes[$years[$e->academic_year_id] ?? ''] ?? 'official_with_parallel') === 'computed') {
                $this->storeComputed($batch, $e, $snapshot);
            }
        }
        if ($created !== []) {
            $this->auditor->chunkCommitted($batch, 'discrepancy', 0, 0, $created);
        }

        return ['processed' => $analysed, 'done' => false, 'cursor' => (int) end($ids), 'audit' => false];
    }

    /** @return int[] enrollment ids of this batch after the cursor, ascending */
    private function targets(ImportBatch $batch, int $cursor, int $size): array
    {
        $q = $batch->template_type === 'marks'
            ? DB::table('marks')->where('import_batch_id', $batch->id)->whereNull('import_voided_at')->where('enrollment_id', '>', $cursor)->distinct()->orderBy('enrollment_id')->select('enrollment_id as id')
            : DB::table('student_enrollments')->where('import_batch_id', $batch->id)->whereNull('import_voided_at')->where('id', '>', $cursor)->orderBy('id')->select('id');

        return $q->limit($size)->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** @return int[] ids of the discrepancy rows written */
    private function compare(ImportBatch $batch, StudentEnrollment $e, EnrollmentResult $official, Evaluation $eval, RuleSetSnapshot $snapshot): array
    {
        $out = [];
        $add = function (string $kind, ?string $off, ?string $comp) use ($batch, $e, $eval, &$out): void {
            $id = $this->write($batch, $e, null, $kind, $off, $comp, $eval->ruleSetVersionId);
            if ($id !== null) {
                $out[] = $id;
            }
        };

        $officialPass = in_array($official->outcome, self::PASSING, true);
        $computedPass = in_array($eval->outcome, self::PASSING, true);
        if ($officialPass !== $computedPass) {
            $add('pass_fail', (string) $official->outcome, $eval->outcome);
        } elseif ($official->outcome !== $eval->outcome) {
            $add('overall_result', (string) $official->outcome, $eval->outcome);
        }

        $officialPct = $official->percentage === null ? null : number_format((float) $official->percentage, 2, '.', '');
        $computedPct = ($eval->enrollment['percentage'] ?? null) === null ? null : number_format((float) $eval->enrollment['percentage'], 2, '.', '');
        if ($officialPct !== null && $computedPct !== null) {
            if ($officialPct !== $computedPct) {
                $add('percentage', $officialPct, $computedPct);
            }
            $officialBand = BandResolver::resolve($snapshot->policy, (int) round((float) $officialPct * 100), 10000)?->key;
            $computedBand = $eval->enrollment['grade_band'] ?? null;
            if ($officialBand !== null && $computedBand !== null && $officialBand !== $computedBand) {
                $add('grade_band', $officialBand, (string) $computedBand);
            }
        }

        $officialTotal = $official->detail['official_total'] ?? null;
        $computedTotal = $eval->enrollment['detail']['total_mark'] ?? null;
        if ($officialTotal !== null && $officialTotal !== '' && $computedTotal !== null) {
            $off = number_format((float) $officialTotal, 2, '.', '');
            $comp = number_format($computedTotal / 100, 2, '.', '');
            if ($off !== $comp) {
                $add('total', $off, $comp);
            }
        }

        return $out;
    }

    /** @return int[] */
    private function missing(ImportBatch $batch, StudentEnrollment $e, Incomplete|Evaluation $incomplete, RuleSetSnapshot $snapshot): array
    {
        if (! $incomplete instanceof Incomplete || $incomplete->missingSubjects === []) {
            return [];
        }
        $levelOrder = (int) DB::table('study_years')->where('id', $e->study_year_id)->value('level_order');
        if (count($incomplete->missingSubjects) >= count($snapshot->subjectRules($levelOrder, (string) $e->enrollment_type))) {
            return []; // no marks at all for this enrollment: the marks file is not here yet, nothing to compare
        }
        $out = [];
        foreach ($incomplete->missingSubjects as $subjectId) {
            $id = $this->write($batch, $e, (int) $subjectId, 'missing_subject', null, 'ناقص', $snapshot->versionId);
            if ($id !== null) {
                $out[] = $id;
            }
        }

        return $out;
    }

    private function write(ImportBatch $batch, StudentEnrollment $e, ?int $subjectId, string $kind, ?string $official, ?string $computed, int $versionId): ?int
    {
        $exists = DB::table('import_discrepancies')->where('import_batch_id', $batch->id)->where('student_enrollment_id', $e->id)->where('kind', $kind)
            ->where('subject_id', $subjectId)->exists();
        if ($exists) {
            return null; // a resumed run never writes the same flag twice
        }
        $now = now()->toDateTimeString();

        return (int) DB::table('import_discrepancies')->insertGetId([
            'import_batch_id' => $batch->id, 'student_enrollment_id' => $e->id, 'subject_id' => $subjectId, 'kind' => $kind, 'official_value' => $official,
            'computed_value' => $computed, 'rule_set_version_id' => $versionId, 'review_status' => 'open', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** One W_NO_RULESET note per (batch, year): the comparison of that year is skipped. */
    private function noRules(ImportBatch $batch, StudentEnrollment $e, string $yearCode): void
    {
        $exists = DB::table('import_issues')->where('import_batch_id', $batch->id)->where('code', 'W_NO_RULESET')->where('value', 'discrepancy:' . $yearCode)->exists();
        if ($exists) {
            return;
        }
        $now = now()->toDateTimeString();
        DB::table('import_issues')->insert([
            'import_batch_id' => $batch->id, 'import_row_id' => null, 'column_name' => 'academic_year', 'code' => 'W_NO_RULESET', 'severity' => ValidationCatalog::severity('W_NO_RULESET'),
            'message_ar' => ValidationCatalog::message(0, 'academic_year', $yearCode, "لا توجد حزمة قواعد منشورة لعام {$yearCode}؛ تُخطّى المقارنة بالحساب الموازي ولا يُسمح بوضع «محسوبة» لهذا العام. النتيجة الرسمية محفوظة كما وردت."),
            'value' => 'discrepancy:' . $yearCode, 'resolved_at' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** Computed mode: the FIRST-round result of this enrollment, stamped with the batch; never replaces a row somebody else computed. */
    private function storeComputed(ImportBatch $batch, StudentEnrollment $e, RuleSetSnapshot $snapshot): void
    {
        $taken = EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('round', EnrollmentResult::ROUND_FIRST)->exists();
        if ($taken) {
            return;
        }
        try {
            $this->computation->computeMany([(int) $e->id], EnrollmentResult::ROUND_FIRST, $snapshot);
        } catch (Throwable $t) {
            throw new ImportException('COMPUTE_FAILED', 'تعذّر حفظ النتيجة المحسوبة للقيد ' . $e->id . ': ' . $t->getMessage(), 500);
        }
        foreach (['enrollment_results', 'subject_results'] as $table) {
            DB::table($table)->where('enrollment_id', $e->id)->where('round', EnrollmentResult::ROUND_FIRST)->where('source', 'COMPUTED')->whereNull('import_batch_id')
                ->update(['import_batch_id' => $batch->id]);
        }
    }
}
