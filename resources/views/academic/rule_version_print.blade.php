<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>قواعد العام {{ $year->name }} - الإصدار {{ $version->version_no }}</title>
    <style>
        body { font-family: Tahoma, Arial, sans-serif; font-size: 12px; color: #111; margin: 24px; }
        h1 { font-size: 18px; margin: 0 0 4px; }
        h2 { font-size: 15px; margin: 22px 0 6px; border-bottom: 1px solid #444; padding-bottom: 3px; }
        table { border-collapse: collapse; width: 100%; margin-bottom: 10px; }
        th, td { border: 1px solid #777; padding: 3px 5px; text-align: right; vertical-align: top; }
        th { background: #eee; }
        .meta td { border: none; padding: 1px 6px 1px 0; }
        .mono { font-family: Consolas, monospace; direction: ltr; unicode-bidi: embed; }
        @media print { body { margin: 8mm; } h2 { page-break-after: avoid; } table { page-break-inside: auto; } tr { page-break-inside: avoid; } }
    </style>
</head>
<body>
    <h1>حزمة قواعد التقويم - العام الدراسي {{ $year->name }}</h1>
    <table class="meta">
        <tr><td>رقم الإصدار</td><td>{{ $version->version_no }}</td><td>الحالة</td><td class="mono">{{ $version->status }}</td></tr>
        <tr><td>البصمة</td><td colspan="3" class="mono">{{ $version->content_hash ?? 'غير منشور بعد' }}</td></tr>
        @if ($version->change_reason)
            <tr><td>سبب الإصدار</td><td colspan="3">{{ $version->change_reason }}</td></tr>
        @endif
    </table>

    @if (count($validation['errors']) > 0)
        <p><strong>تنبيه:</strong> هذا الإصدار به {{ count($validation['errors']) }} خطأ يمنع نشره.</p>
    @endif

    <h2>سياسة العام</h2>
    <table>
        <thead><tr><th>البند</th><th>القيمة</th></tr></thead>
        <tbody>
            @foreach ($policy as $path => $value)
                <tr>
                    <td class="mono">{{ $path }}</td>
                    <td>{{ is_bool($value) ? ($value ? 'نعم' : 'لا') : ($value === null ? '—' : $value) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @foreach ($levels as $level => $rules)
        <h2>المستوى {{ $level }}</h2>
        @if (count($rules) === 0)
            <p>لا توجد قواعد مقررات لهذا المستوى في هذا الإصدار.</p>
        @else
            <table>
                <thead>
                    <tr>
                        <th>المقرر</th><th>الرمز</th><th>صفة القيد</th><th>الكبرى</th><th>الصغرى</th><th>أعمال</th><th>امتحان</th>
                        <th>حد الامتحان</th><th>الرفع</th><th>الفترات</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rules as $rule)
                        <tr>
                            <td>{{ $rule['name'] }}</td>
                            <td>{{ $rule['official_code'] ?? '—' }}</td>
                            <td class="mono">{{ $rule['enrollment_type'] }}</td>
                            <td>{{ $rule['max_mark'] }}</td>
                            <td>{{ $rule['min_mark'] }}</td>
                            <td>{{ $rule['max_coursework'] }}</td>
                            <td>{{ $rule['max_exam'] }}</td>
                            <td>
                                {{ $rule['exam_min_mode'] }}
                                @if ($rule['exam_min_mode'] === 'PERCENT') ({{ $rule['exam_min_percent_bp'] }} bp, {{ $rule['exam_min_rounding'] }}) @endif
                                @if ($rule['exam_min_mode'] === 'ABSOLUTE') ({{ $rule['exam_min_value'] }}) @endif
                            </td>
                            <td>{{ $rule['raise_scope'] }}@if ($rule['raise_points'] !== null) +{{ $rule['raise_points'] }}@endif</td>
                            <td>
                                @foreach ($rule['terms'] as $term)
                                    {{ $term['label'] ?? $term['key'] }}@if (! $loop->last)، @endif
                                @endforeach
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    @endforeach
</body>
</html>
