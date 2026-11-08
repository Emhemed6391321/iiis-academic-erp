<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// =========================================================================
// Operational Resilience & Automation Blueprint — المهام المجدولة اليومية
// =========================================================================

// 1. عقود المقرات: رصد العقود التي يتبقى عليها 30 يوماً وتوليد تذاكر إدارية وتنبيهات
Schedule::command('contracts:monitor-expirations --days=30')
    ->dailyAt('06:00')
    ->withoutOverlapping()
    ->runInBackground();

// 2. حرمان الغياب الذكي: التنبؤ بنسب الحرمان (5%، 10%، 15%) وتطبيق قفل التعديل بأثر رجعي
Schedule::command('attendance:monitor-absence-thresholds')
    ->dailyAt('15:00')
    ->withoutOverlapping()
    ->runInBackground();

// 3. حالة الفرع والتعاقد: تدقيق تجاوز مهلة السماح وإشعار المشرف العام لنقل الفرع أو مراجعة النشاط
Schedule::command('branches:audit-contract-compliance')
    ->dailyAt('07:00')
    ->withoutOverlapping()
    ->runInBackground();

// 4. منظومة النسخ الاحتياطي المشفر اليومي للأرشيف وقاعدة البيانات مع التدوير الآلي
Schedule::command('iiis:backup-run --type=scheduled')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->onFailure(function () {
        \Illuminate\Support\Facades\Log::critical('CRITICAL ALERT: Scheduled automated enterprise backup failed at 02:00 AM!');
    })
    ->runInBackground();


// 6. US5 (002): تنبيهات اقتراب نهاية نوافذ التسجيل والرصد. idempotent؛ لا يعتمد على عامل طوابير. الخادم لا يشغّل schedule:run بعد (انظر docs/ops/release-checklist.md)
Schedule::command('windows:send-deadline-alerts')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground();

// 7. 003 (US8): شبكة أمان ليلية لسجل القيد السنوي - تلتقط الطلاب الذين أُنشئوا أثناء إيقاف ربط التسجيل (K-9). آمنة التكرار.
Schedule::command('enrollments:backfill', ['--since' => '3 days ago'])
    ->dailyAt('01:30')
    ->withoutOverlapping()
    ->runInBackground();

// 8. 005 (US7): إنذار الفروع المتأخرة في الترحيل السنوي - إنذار واحد لكل فرع في اليوم، لا يعتمد على عامل طوابير (O-1)
Schedule::command('rollover:warn-overdue')
    ->dailyAt('07:00')
    ->withoutOverlapping()
    ->runInBackground();

// 9. 005 (M-20): تجديد قيد المنتسب - غير المؤكَّد بعد مهلة سياسة العام يصير منقطعاً عبر سجل القيد (مدقَّق، بلا حذف). آمن التكرار؛ يتجاهل أعواماً بلا مهلة مضبوطة.
Schedule::command('results:close-intisab-renewals')
    ->dailyAt('07:30')
    ->withoutOverlapping()
    ->runInBackground();

// 006 (T052): فحص أسبوعي لسلامة أرشيف الوثائق الرسمية (SHA-256 + HMAC) وإبطال الوثائق العالقة في الإصدار؛ للقراءة فقط للوثائق السليمة، ولا يحتاج worker.
Schedule::command('documents:verify-archive')
    ->weeklyOn(5, '04:00')
    ->withoutOverlapping()
    ->runInBackground();

// 006 (T069): إصدار دفعات الوثائق الرسمية بلا عامل طوابير (O-3)؛ يعالج الدفعات المعلّقة ويستأنف دفعة توقفت عمليتها.
Schedule::command('documents:process-batch')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();

// 10. 008 (التقارير): إعادة بناء المجاميع المشتقة كل خمس دقائق للشرائح التي علّمتها الأحداث STALE أو فشلت - لا تعتمد على عامل طوابير (O-1).
//     `reports:rebuild-aggregates --all` يدوي فقط ولا يُجدوَل أبداً.
Schedule::command('reports:rebuild-aggregates', ['--stale' => true])
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground();

// 11. 008: مطابقة المجاميع المخزنة للعدّ الحي ليلاً؛ أي فرق يعلّم الشريحة STALE فيصلحها الأمر المجدول أعلاه.
Schedule::command('reports:verify-aggregates')
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->runInBackground();

// 5. التحقق اليومي من سلامة سلسلة سجل التدقيق (للقراءة فقط؛ يسجّل تنبيهاً حرجاً عند الانقطاع)
Schedule::command('audit:verify-chain')
    ->dailyAt('03:30')
    ->withoutOverlapping()
    ->runInBackground();
