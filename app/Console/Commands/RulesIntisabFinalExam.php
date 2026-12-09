<?php

namespace App\Console\Commands;

use App\Exceptions\Academic\RuleSetException;
use App\Models\AcademicYear;
use App\Models\SubjectRule;
use App\Models\User;
use App\Services\Academic\RuleSetResolver;
use App\Services\Academic\RuleSetVersionService;
use App\Domain\Rules\Validation\Violation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;

/**
 * rules:intisab-final-exam {year} --reason= --by= [--publish] [--dry-run]
 *
 * An Intisab student has no coursework and sits one exam at the end of the year, out of the whole maximum (confirmed by
 * the studies office 2026-12-09). Rule sets made from the 2018+ pack split the Intisab exam of levels 1-2 between the two
 * semesters; this command makes a new DRAFT version of the year from its effective version, with every Intisab semester
 * rule set to «first semester 0, second-semester exam = the exam maximum». Nothing else changes. The draft is published
 * from the rule editor (or here with --publish). Open sheets follow at their next roster sync; nothing is deleted.
 */
class RulesIntisabFinalExam extends Command
{
    protected $signature = 'rules:intisab-final-exam
        {year : رمز العام (مثل 2026-2027) أو رقمه}
        {--reason= : سبب الإصدار الجديد (إلزامي، 5 أحرف على الأقل)}
        {--by= : معرّف أو بريد المدير العام صاحب القرار؛ إلزامي عند الكتابة}
        {--publish : نشر الإصدار بعد إنشائه}
        {--dry-run : عرض القواعد التي ستُصحَّح دون كتابة}';

    protected $description = 'إصدار قواعد جديد يجعل امتحان الانتساب امتحاناً واحداً في نهاية العام بالدرجة الكبرى';

    public function handle(RuleSetResolver $rules, RuleSetVersionService $versions): int
    {
        $arg = (string) $this->argument('year');
        $year = ctype_digit($arg) ? AcademicYear::query()->whereKey((int) $arg)->first() : AcademicYear::query()->where('code', $arg)->first();
        if ($year === null) {
            $this->error("العام الدراسي غير موجود: {$arg}");

            return self::FAILURE;
        }
        $version = $rules->effectiveVersion($year->id);
        if ($version === null) {
            $this->error('لا توجد قواعد منشورة لهذا العام.');

            return self::FAILURE;
        }

        $wrong = SubjectRule::where('rule_set_version_id', $version->id)->where('enrollment_type', 'INTISAB')->where('term_scheme', 'SEMESTRAL')
            ->get()->filter(fn (SubjectRule $r) => self::fixedTerms($r) !== null)->values();
        $this->line("العام {$year->name}: الإصدار الفعّال رقم {$version->version_no}؛ قواعد انتساب تحتاج التصحيح: {$wrong->count()}.");
        foreach ($wrong as $r) {
            $this->line("  - المستوى {$r->study_year_id} المقرر {$r->subject_id}: " . self::describe((array) $r->terms) . ' ← ' . self::describe(self::fixedTerms($r)));
        }
        if ($wrong->isEmpty() || $this->option('dry-run')) {
            return self::SUCCESS;
        }

        $reason = trim((string) $this->option('reason'));
        $by = User::where('id', (int) $this->option('by'))->orWhere('email', (string) $this->option('by'))->first();
        if ($by === null || ! $by->isSuperAdmin()) {
            $this->error('حدّد --by بمعرّف المدير العام أو بريده.');

            return self::FAILURE;
        }
        Auth::setUser($by);

        try {
            $draft = $versions->createAmendment($version, $reason);
            $batch = SubjectRule::where('rule_set_version_id', $draft->id)->where('enrollment_type', 'INTISAB')->where('term_scheme', 'SEMESTRAL')->get()
                ->map(fn (SubjectRule $r) => ($terms = self::fixedTerms($r)) === null ? null : [
                    'study_year_id' => (int) $r->study_year_id, 'subject_id' => (int) $r->subject_id, 'enrollment_type' => 'INTISAB',
                    'row_version' => (int) $r->row_version, 'terms' => $terms,
                ])->filter()->values()->all();
            foreach (array_chunk($batch, RuleSetVersionService::MAX_BATCH) as $chunk) {
                $versions->saveRules($draft, $chunk);
            }
        } catch (RuleSetException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("أُنشئ الإصدار رقم {$draft->version_no} (مسودة) وصُحّحت فيه " . count($batch) . ' قاعدة انتساب.');

        $errors = array_filter($versions->validate($draft->fresh()), fn (Violation $v) => $v->severity === Violation::ERROR);
        foreach ($errors as $v) {
            $this->warn("  {$v->path}: {$v->messageAr}");
        }
        if (! $this->option('publish')) {
            $this->line('راجعه وانشره من محرر القواعد.');

            return self::SUCCESS;
        }
        try {
            $versions->publish($draft->fresh());
        } catch (RuleSetException $e) {
            $this->error('لم يُنشر: ' . $e->getMessage());

            return self::FAILURE;
        }
        $this->info("نُشر الإصدار رقم {$draft->version_no}.");

        return self::SUCCESS;
    }

    /** The terms an Intisab semester rule should have, or null when it has them already. */
    private static function fixedTerms(SubjectRule $rule): ?array
    {
        $terms = (array) $rule->terms;
        $exam = (float) $rule->max_exam;
        $exam = floor($exam) === $exam ? (int) $exam : $exam;
        $changed = false;
        foreach ($terms as $i => $term) {
            $want = match ($term['key'] ?? '') {
                'S1' => ['max_coursework' => 0, 'max_exam' => 0],
                'S2' => ['max_coursework' => 0, 'max_exam' => $exam],
                default => null,
            };
            if ($want === null) {
                continue;
            }
            foreach ($want as $field => $value) {
                if ((float) ($term[$field] ?? -1) !== (float) $value) {
                    $terms[$i][$field] = $value;
                    $changed = true;
                }
            }
        }

        return $changed ? $terms : null;
    }

    private static function describe(?array $terms): string
    {
        return implode('، ', array_map(fn ($t) => ($t['key'] ?? '?') . ' امتحان ' . ($t['max_exam'] ?? '-'), $terms ?? []));
    }
}
