<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Marks\GradeSystemSwitch;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * marks:set-grade-system {year} {MARKS|LEGACY} --reason= --by= [--dry-run]
 * The audited switch of the grade system that owns an academic year (decision M-5, legacy-ownership-plan section 4).
 * Run by the operator on a restored copy first, then on production only with the per-release approval. Legacy rows
 * are never copied, changed or deleted. --dry-run prints the decision and writes nothing.
 */
class MarksSetGradeSystem extends Command
{
    protected $signature = 'marks:set-grade-system
        {year : رمز العام (مثل 2026-2027) أو رقمه}
        {system : MARKS أو LEGACY}
        {--reason= : سبب التغيير (إلزامي، 5 أحرف على الأقل)}
        {--by= : معرّف أو بريد المدير العام (super_admin) صاحب القرار؛ إلزامي عند الكتابة}
        {--dry-run : عرض ما سيحدث دون كتابة}';

    protected $description = 'تغيير نظام الدرجات (MARKS أو LEGACY) لعام دراسي بقرار مدقَّق (للمدير العام فقط)';

    public function handle(GradeSystemSwitch $switch): int
    {
        $target = strtoupper((string) $this->argument('system'));
        $year = $switch->resolveYear((string) $this->argument('year'));
        if ($year === null) {
            $this->error('العام الدراسي غير موجود: ' . $this->argument('year'));

            return self::FAILURE;
        }

        try {
            $plan = $switch->plan($year, $target);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');

        $this->line("العام {$year->code}: النظام الحالي {$plan['from']}، المطلوب {$plan['to']}.");
        if ($plan['blockers'] !== []) {
            foreach ($plan['blockers'] as $blocker) {
                $this->error($blocker);
            }
            foreach ($plan['batches'] as $batch) {
                $this->line("  - دفعة {$batch['batch_code']} (#{$batch['id']}) الحالة {$batch['status']} الفرع {$batch['branch_id']}");
            }

            return self::FAILURE;
        }
        if ($plan['noop']) {
            $this->info('لا تغيير: العام على هذا النظام بالفعل.');

            return self::SUCCESS;
        }

        $reason = trim((string) $this->option('reason'));
        $min = (int) config('audit.min_reason_length', 5);
        if (mb_strlen($reason) < $min) {
            $this->error("السبب إلزامي (--reason) ولا يقل عن {$min} أحرف.");

            return self::FAILURE;
        }

        if ($dry) {
            $this->info('تشغيل تجريبي: يمكن تنفيذ التغيير ولم يُكتب شيء. لا تُنسخ أو تُحذف أي صفوف قديمة.');

            return self::SUCCESS;
        }

        $by = trim((string) $this->option('by'));
        $actor = $by === '' ? null : User::withoutGlobalScopes()->where(ctype_digit($by) ? 'id' : 'email', ctype_digit($by) ? (int) $by : $by)->first();
        if ($actor === null || ! $actor->isSuperAdmin()) {
            $this->error('الخيار --by إلزامي ويجب أن يكون مستخدماً بدور المدير العام (super_admin).');

            return self::FAILURE;
        }

        try {
            $done = $switch->apply($year, $target, $reason, $actor);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("تم: العام {$year->code} من {$done['from']} إلى {$done['to']} وسُجّل في سجل التدقيق.");

        return self::SUCCESS;
    }
}
