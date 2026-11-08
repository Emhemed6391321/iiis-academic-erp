<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تقرير مطابقة الترحيل</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: Cairo, Tahoma, Arial, sans-serif; color: #0f172a; margin: 0; padding: 24px; line-height: 1.7; }
        h1 { font-size: 20px; margin: 0 0 4px; color: #14268d; }
        .meta { color: #475569; font-size: 14px; margin-bottom: 14px; }
        table { border-collapse: collapse; width: 100%; margin-bottom: 14px; }
        th, td { border: 1px solid #94a3b8; padding: 6px 10px; text-align: right; font-size: 14px; }
        th { background: #e2e8f0; }
        td.num { text-align: center; width: 120px; }
        .ok { color: #166534; font-weight: 700; }
        .bad { color: #991b1b; font-weight: 700; }
        .diff { background: #fef2f2; }
        .total td { font-weight: 700; background: #f1f5f9; }
        @media print { .noprint { display: none; } body { padding: 0; } }
    </style>
</head>
<body>
    <h1>تقرير مطابقة الترحيل السنوي</h1>
    <div class="meta">
        الفرع: {{ $branchName }} - من عام {{ $fromName }} إلى عام {{ $toName }}
        - حالة الترحيل: {{ \App\Services\Rollover\RolloverLabels::runStatus($run->status) }}
        @if(! $stored) (معاينة حية: لم يكتمل الترحيل بعد) @endif
    </div>

    <table>
        <thead><tr><th>البند</th><th>العدد</th></tr></thead>
        <tbody>
        @foreach($labels as $key => $label)
            <tr><td>{{ $label }}</td><td class="num">{{ $report['counts'][$key] ?? 0 }}</td></tr>
        @endforeach
        @if(($report['pending'] ?? 0) > 0)
            <tr><td>بانتظار التنفيذ</td><td class="num">{{ $report['pending'] }}</td></tr>
        @endif
        <tr class="total"><td>مجموع البنود</td><td class="num">{{ $report['sum'] }}</td></tr>
        <tr class="total"><td>إجمالي قيود عام المصدر</td><td class="num">{{ $report['source_total'] }}</td></tr>
        </tbody>
    </table>

    <p>
        الميزان:
        @if($report['balanced'] && count($report['discrepancies']) === 0 && $report['errors'] === 0)
            <span class="ok">متوازن</span>
        @else
            <span class="bad">غير متوازن أو به أخطاء</span>
        @endif
        - القيود الجديدة المتوقعة {{ $report['targets_expected'] }}، والمنشأة فعلاً {{ $report['targets_actual'] }}.
    </p>

    @if(! empty($report['blocked_by_reason']))
        <h2>المحجوبون حسب السبب</h2>
        <table>
            <thead><tr><th>السبب</th><th>العدد</th></tr></thead>
            <tbody>
            @foreach($report['blocked_by_reason'] as $reason => $count)
                <tr><td>{{ \App\Services\Rollover\RolloverLabels::block($reason) }}</td><td class="num">{{ $count }}</td></tr>
            @endforeach
            </tbody>
        </table>
    @endif

    @if(count($report['discrepancies']) > 0)
        <h2 class="bad">فروقات تحتاج إلى مراجعة</h2>
        <table>
            <thead><tr><th>الفرق</th><th>العدد</th></tr></thead>
            <tbody>
            @foreach($report['discrepancies'] as $d)
                <tr class="diff"><td>{{ $d['message'] }}</td><td class="num">{{ $d['count'] }}</td></tr>
            @endforeach
            </tbody>
        </table>
    @endif

    <p class="meta">وقت إعداد التقرير: {{ \Illuminate\Support\Carbon::parse($report['generated_at'])->format('Y-m-d H:i') }}</p>
    <button class="noprint" type="button" onclick="window.print()">طباعة</button>
</body>
</html>
