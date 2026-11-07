<?php

namespace App\Services\Academic;

use App\Exceptions\Academic\AcademicYearException;
use App\Models\AcademicReviewItem;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Support\Facades\DB;

/**
 * Branch exam center codes 201..320 (feature 003 US9, research R9). Writes only branches.exam_center_code:
 * branches.code is the legacy join key and is never touched. The range is enforced here (no CHECK constraint).
 */
class BranchExamCodeService
{
    public const MIN = 201;

    public const MAX = 320;

    private const OFFICIAL_PREFIX = 'المعهد التخصصي للدراسات الإسلامية';

    public function __construct(
        private readonly AcademicAudit $audit,
        private readonly AuditLedger $ledger,
        private readonly ReviewItemRecorder $review,
    ) {}

    /** Arabic folding, then removal of the «المعهد التخصصي للدراسات الإسلامية -» prefix. */
    public static function normalize(string $name): string
    {
        $s = SubjectNameNormalizer::normalize($name);
        $prefix = SubjectNameNormalizer::normalize(self::OFFICIAL_PREFIX);
        if (str_starts_with($s, $prefix)) {
            $s = trim(preg_replace('/^[\s\-–—:]+/u', '', substr($s, strlen($prefix))) ?? '');
        }

        return $s;
    }

    /** @return list<array{code: int, name: string}> */
    public function official(): array
    {
        return require database_path('data/academic/branch_exam_codes.php');
    }

    /** @return array<string, list<array{code: int, name: string}>> normalized name => official rows */
    private function officialByName(): array
    {
        $out = [];
        foreach ($this->official() as $row) {
            $out[self::normalize($row['name'])][] = $row;
        }

        return $out;
    }

    /**
     * The only official row this branch name matches, or null (no match, or ambiguous).
     *
     * @return array{code: int, name: string}|null
     */
    public function suggestionFor(string $branchName, ?array $byName = null): ?array
    {
        $rows = ($byName ?? $this->officialByName())[self::normalize($branchName)] ?? [];

        return count($rows) === 1 ? $rows[0] : null;
    }

    /**
     * Idempotent seed. Assigns a code only on a 1:1 match (one official row <-> one branch), only to a branch whose
     * value is empty, and only when no other branch already holds the code. Everything else is reported, never guessed.
     *
     * @return array{assigned: int, unmatched_branches: list<int>, unmatched_official: list<int>, assignments: list<array{branch_id: int, code: int}>}
     */
    public function seed(): array
    {
        $report = ['assigned' => 0, 'unmatched_branches' => [], 'unmatched_official' => [], 'assignments' => []];

        return DB::transaction(function () use ($report): array {
            $byName = $this->officialByName();
            $branches = DB::table('branches')->orderBy('id')->get(['id', 'name', 'exam_center_code']);

            $branchesByName = [];
            foreach ($branches as $b) {
                $branchesByName[self::normalize((string) $b->name)][] = $b;
            }
            $used = $branches->whereNotNull('exam_center_code')->pluck('exam_center_code')->map(fn ($v) => (int) $v)->all();

            foreach ($byName as $normalized => $rows) {
                $candidates = $branchesByName[$normalized] ?? [];
                if (count($rows) !== 1 || count($candidates) !== 1) {
                    continue;
                }
                $branch = $candidates[0];
                $code = $rows[0]['code'];
                if ($branch->exam_center_code !== null || in_array($code, $used, true)) {
                    continue;
                }
                DB::table('branches')->where('id', $branch->id)->whereNull('exam_center_code')->update(['exam_center_code' => $code]);
                $used[] = $code;
                $report['assigned']++;
                $report['assignments'][] = ['branch_id' => (int) $branch->id, 'code' => $code];
            }

            $held = DB::table('branches')->whereNotNull('exam_center_code')->pluck('exam_center_code')->map(fn ($v) => (int) $v)->all();
            foreach ($branches as $b) {
                if (DB::table('branches')->where('id', $b->id)->value('exam_center_code') === null) {
                    $this->review->record('BRANCH_CODE_UNMATCHED', 'branch', (int) $b->id, ['name' => $b->name]);
                    $report['unmatched_branches'][] = (int) $b->id;
                }
            }
            foreach ($this->official() as $row) {
                if (! in_array($row['code'], $held, true)) {
                    $this->review->record('BRANCH_CODE_UNMATCHED', 'official_exam_code', $row['code'], ['name' => $row['name'], 'note' => 'صف رسمي بلا فرع مطابق']);
                    $report['unmatched_official'][] = $row['code'];
                }
            }

            if ($report['assigned'] > 0) {
                $this->ledger->record(new AuditRecord(
                    eventType: 'ACADEMIC_SEED_APPLIED',
                    entityType: 'branch_exam_codes',
                    description: 'بذر الرموز الامتحانية للفروع بالمطابقة 1:1 للأسماء',
                    payload: ['assigned' => $report['assignments']],
                ), allowSystemActor: true);
            }

            return $report;
        });
    }

    /** Sets or clears one branch code (manual path). Throws AcademicYearException (422) for range/duplicate violations. */
    public function assign(int $branchId, ?int $code, ?int $actorId = null, ?string $reason = null): ?int
    {
        if ($code !== null && ($code < self::MIN || $code > self::MAX)) {
            throw new AcademicYearException('EXAM_CODE_OUT_OF_RANGE', 'رمز الامتحان يجب أن يكون بين ' . self::MIN . ' و' . self::MAX . '.');
        }

        return DB::transaction(function () use ($branchId, $code, $actorId, $reason): ?int {
            $branch = DB::table('branches')->where('id', $branchId)->first(['id', 'exam_center_code']);
            abort_if($branch === null, 404, 'الفرع غير موجود.');

            if ($code !== null && DB::table('branches')->where('exam_center_code', $code)->where('id', '!=', $branchId)->exists()) {
                throw new AcademicYearException('EXAM_CODE_DUPLICATE', "الرمز {$code} مُسند لفرع آخر.");
            }

            $old = $branch->exam_center_code === null ? null : (int) $branch->exam_center_code;
            if ($old === $code) {
                return $code;
            }
            DB::table('branches')->where('id', $branchId)->update(['exam_center_code' => $code]);

            $this->audit->record(new AcademicAuditEvent(
                eventType: 'BRANCH_EXAM_CODE_CHANGED', entityType: 'branch', entityId: $branchId,
                old: ['exam_center_code' => $old], new: ['exam_center_code' => $code], reason: $reason, actorId: $actorId, branchId: $branchId,
            ));

            if ($code !== null) {
                AcademicReviewItem::where('kind', 'BRANCH_CODE_UNMATCHED')->where('entity_type', 'branch')->where('entity_id', $branchId)
                    ->whereNull('resolved_at')->get()
                    ->each(fn (AcademicReviewItem $i) => $i->resolve($actorId, 'أُسند الرمز الامتحاني ' . $code));
            }

            return $code;
        });
    }

    /**
     * @return array{branches: list<array<string, mixed>>, official: list<array{code: int, name: string, branch_id: ?int}>}
     */
    public function report(?int $onlyBranchId = null): array
    {
        $byName = $this->officialByName();
        $all = DB::table('branches')->orderBy('id')->get(['id', 'code', 'name', 'city', 'exam_center_code']);
        $holders = $all->whereNotNull('exam_center_code')->pluck('id', 'exam_center_code');

        $branches = $all->when($onlyBranchId !== null, fn ($c) => $c->where('id', $onlyBranchId))->map(fn ($b) => [
            'id' => (int) $b->id,
            'code' => $b->code,
            'name' => $b->name,
            'city' => $b->city,
            'exam_center_code' => $b->exam_center_code === null ? null : (int) $b->exam_center_code,
            'suggestion' => $b->exam_center_code === null ? $this->suggestionFor((string) $b->name, $byName) : null,
        ])->values()->all();

        $official = array_map(fn (array $r) => $r + ['branch_id' => isset($holders[$r['code']]) ? (int) $holders[$r['code']] : null], $this->official());

        return ['branches' => $branches, 'official' => $official];
    }
}
