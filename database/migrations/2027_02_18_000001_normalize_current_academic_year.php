<?php

use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner request 2026-11-28: one naming for every academic year ("2026-2027م", like the historical years seeded in 2.16).
 *
 * On the live data the working year (all students and enrollments) was created by hand as code «2027-2026», name «1448», no
 * labels; a second year for the same period, code «2026-2027», name «1448», sits LOCKED and unused (two DRAFT legacy batches
 * only). Because its code was the right one, the 2.16 seeds put the year's DRAFT rule set and its 36 course names on the
 * unused year. This migration, only when it finds exactly that shape:
 *   - the duplicate keeps every row, and becomes code «2026-2027-old», name «2026-2027م (مكرر قديم)», no labels;
 *   - the working year becomes code «2026-2027», name «2026-2027م», labels 2026-2027 / 1448-1449 (labels already set are kept);
 *   - the duplicate's rule set moves to the working year when the working year has none and no version of it was ever
 *     published, frozen or used (otherwise it stays where it is);
 *   - the course names of the duplicate are copied to the working year where the working year has none.
 * Any other year with a name that is not «YYYY-YYYYم» gets that name from its code (a reversed code is read low year first).
 * Nothing is deleted. Every change is one audited ACADEMIC_YEAR_LABEL_CHANGED entry. Idempotent: a second run changes nothing.
 */
return new class extends Migration
{
    private const REASON = 'توحيد تسمية الأعوام الدراسية: اسم العام بالميلادي مثل باقي الأعوام، ونقل قواعد العام الحالي وأسماء مقرراته من العام المكرر المقفل';

    public function up(): void
    {
        if (! Schema::hasTable('academic_years') || ! Schema::hasColumn('academic_years', 'label_gregorian')) {
            return;
        }

        DB::transaction(function (): void {
            $changes = [];
            $current = DB::table('academic_years')->where('is_current', true)->first();
            if ($current !== null) {
                $changes = array_merge($changes, $this->fixCurrentYear($current));
            }
            $changes = array_merge($changes, $this->fixOtherNames());

            if ($changes !== []) {
                app(AuditLedger::class)->record(new AuditRecord(
                    eventType: 'ACADEMIC_YEAR_LABEL_CHANGED',
                    entityType: 'academic_year',
                    entityId: $current?->id,
                    old: array_map(fn ($c) => $c['old'], $changes),
                    new: array_map(fn ($c) => $c['new'], $changes),
                    reason: self::REASON,
                    description: 'توحيد تسمية الأعوام الدراسية',
                ), allowSystemActor: true);
            }
        });
    }

    /** @return list<array{old: array<string, mixed>, new: array<string, mixed>}> */
    private function fixCurrentYear(object $current): array
    {
        $years = $this->span((string) $current->code . ' ' . (string) ($current->label_gregorian ?? ''));
        if ($years === null) {
            return [];
        }
        [$start, $end] = $years;
        $code = "{$start}-{$end}";
        $changes = [];

        // the duplicate that holds the right code: only a non-current year that no student or enrollment points at
        $twin = DB::table('academic_years')->where('code', $code)->where('id', '!=', $current->id)->first();
        if ($twin !== null) {
            $used = (Schema::hasTable('student_enrollments') && DB::table('student_enrollments')->where('academic_year_id', $twin->id)->exists())
                || DB::table('students')->where('enrolled_academic_year_id', $twin->id)->exists();
            if ($used || (bool) $twin->is_current) {
                return []; // not the shape we know: leave everything for a person to decide
            }
            $twinNew = ['code' => "{$code}-old", 'name' => "{$code}م (مكرر قديم)", 'label_gregorian' => null, 'label_hijri' => null];
            $changes[] = $this->apply($twin, $twinNew);
            $this->moveRuleSet((int) $twin->id, (int) $current->id);
            $this->copyCourseNames((int) $twin->id, (int) $current->id);
        }

        $hijriStart = $start - 578; // the convention of database/data/academic/years.php (2026 -> 1448)
        $currentNew = [
            'code' => $code,
            'name' => "{$code}م",
            'label_gregorian' => $current->label_gregorian ?: $code,
            'label_hijri' => $current->label_hijri ?: $hijriStart . '-' . ($hijriStart + 1),
            'label_hijri_is_proposed' => $current->label_hijri ? (bool) $current->label_hijri_is_proposed : false,
        ];
        if (DB::table('academic_years')->where('label_gregorian', $currentNew['label_gregorian'])->where('id', '!=', $current->id)->exists()) {
            return $changes; // a label in use elsewhere: the unique index would refuse; leave the current year as it is
        }
        $changes[] = $this->apply($current, $currentNew);

        return array_values(array_filter($changes));
    }

    /** @return list<array{old: array<string, mixed>, new: array<string, mixed>}> */
    private function fixOtherNames(): array
    {
        $changes = [];
        foreach (DB::table('academic_years')->orderBy('id')->get() as $year) {
            if (preg_match('/^\d{4}-\d{4}م/u', (string) $year->name) || str_ends_with((string) $year->code, '-old')) {
                continue;
            }
            $years = $this->span((string) $year->code);
            if ($years === null) {
                continue;
            }
            $changes[] = $this->apply($year, ['name' => "{$years[0]}-{$years[1]}م"]);
        }

        return array_values(array_filter($changes));
    }

    /** @return array{0: int, 1: int}|null the two consecutive years named in a text, low year first */
    private function span(string $text): ?array
    {
        preg_match_all('/\d{4}/', $text, $m);
        $nums = array_values(array_unique(array_map('intval', $m[0])));
        if (count($nums) < 2) {
            return null;
        }
        sort($nums);
        [$a, $b] = [$nums[0], $nums[1]];

        return $b === $a + 1 ? [$a, $b] : null;
    }

    /** @return array{old: array<string, mixed>, new: array<string, mixed>}|null */
    private function apply(object $year, array $new): ?array
    {
        $old = [];
        foreach ($new as $column => $value) {
            $was = $year->{$column};
            // SQLite returns 0/1 for booleans: compare as text, but keep null and '' apart
            $same = ($was === null) === ($value === null) && (string) (is_bool($value) ? (int) $value : $value) === (string) $was;
            if (! $same) {
                $old[$column] = $was;
            }
        }
        $new = array_intersect_key($new, $old);
        if ($new === []) {
            return null;
        }
        DB::table('academic_years')->where('id', $year->id)->update($new + ['updated_at' => now()]);

        return ['old' => ['id' => (int) $year->id] + $old, 'new' => ['id' => (int) $year->id] + $new];
    }

    private function moveRuleSet(int $fromYear, int $toYear): void
    {
        if (! Schema::hasTable('rule_sets') || DB::table('rule_sets')->where('academic_year_id', $toYear)->exists()) {
            return;
        }
        $set = DB::table('rule_sets')->where('academic_year_id', $fromYear)->first();
        if ($set === null) {
            return;
        }
        $statuses = DB::table('rule_set_versions')->where('rule_set_id', $set->id)->pluck('status')->unique()->values()->all();
        if ($statuses !== ['DRAFT']) {
            return; // a published or frozen version belongs to the year it was published for
        }
        DB::table('rule_sets')->where('id', $set->id)->update(['academic_year_id' => $toYear, 'updated_at' => now()]);
    }

    private function copyCourseNames(int $fromYear, int $toYear): void
    {
        if (! Schema::hasTable('subject_year_names')) {
            return;
        }
        $have = DB::table('subject_year_names')->where('academic_year_id', $toYear)->pluck('subject_id')->all();
        $rows = DB::table('subject_year_names')->where('academic_year_id', $fromYear)->whereNotIn('subject_id', $have)->get();
        foreach ($rows as $row) {
            DB::table('subject_year_names')->insert([
                'subject_id' => $row->subject_id, 'academic_year_id' => $toYear, 'name' => $row->name,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Names and labels are not put back: the audit entry holds the previous values.
    }
};
