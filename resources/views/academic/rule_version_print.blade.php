@php
    use App\Support\AcademicLabels as L;
    $statusAr = L::status($version->status);
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>قواعد التقويم - العام الدراسي {{ $year->name }} - الإصدار {{ $version->version_no }}</title>
    <style>
        body { font-family: Tahoma, Arial, sans-serif; font-size: 12px; color: #111; margin: 24px; line-height: 1.6; }
        .header { text-align: center; border-bottom: 2px solid #14268d; padding-bottom: 8px; margin-bottom: 10px; }
        .header .inst { font-size: 16px; font-weight: bold; color: #14268d; }
        h1 { font-size: 18px; margin: 4px 0 0; }
        h2 { font-size: 15px; margin: 22px 0 6px; border-bottom: 1px solid #444; padding-bottom: 3px; }
        h3 { font-size: 13px; margin: 12px 0 4px; }
        table { border-collapse: collapse; width: 100%; margin-bottom: 10px; }
        th, td { border: 1px solid #777; padding: 3px 5px; text-align: right; vertical-align: top; }
        th { background: #eee; }
        .meta td { border: none; padding: 1px 6px 1px 0; }
        .meta td.k { color: #555; width: 110px; }
        .num { text-align: center; }
        .badge { display: inline-block; padding: 0 8px; border: 1px solid #444; border-radius: 10px; font-size: 11px; }
        .warn { border: 1px solid #b45309; background: #fffbeb; padding: 6px 8px; margin: 8px 0; }
        .small { font-size: 10px; color: #666; }
        @media print { body { margin: 8mm; } h2 { page-break-after: avoid; } table { page-break-inside: auto; } tr { page-break-inside: avoid; } thead { display: table-header-group; } }
    </style>
</head>
<body>
    <div class="header">
        <div class="inst">{{ $instituteName }}</div>
        <h1>حزمة قواعد التقويم - العام الدراسي {{ $year->name }}</h1>
    </div>
    <table class="meta">
        <tr>
            <td class="k">العام الدراسي</td><td>{{ $year->name }}@if ($year->label_gregorian) <span class="small">({{ $year->label_gregorian }})</span>@endif</td>
            <td class="k">رقم الإصدار</td><td>{{ $version->version_no }}</td>
            <td class="k">الحالة</td><td><span class="badge">{{ $statusAr }}</span></td>
        </tr>
        <tr>
            <td class="k">البصمة</td><td colspan="5"><span dir="ltr">{{ $version->content_hash ?? 'غير منشور بعد' }}</span></td>
        </tr>
        @if ($version->change_reason)
            <tr><td class="k">سبب الإصدار</td><td colspan="5">{{ $version->change_reason }}</td></tr>
        @endif
        @if ($version->published_at)
            <tr><td class="k">تاريخ النشر</td><td colspan="5">{{ $version->published_at->format('Y-m-d H:i') }}</td></tr>
        @endif
    </table>

    @if (count($validation['errors']) > 0)
        <div class="warn"><strong>تنبيه:</strong> هذا الإصدار به {{ count($validation['errors']) }} خطأ يمنع نشره.</div>
    @endif

    <h2>سياسة العام</h2>

    <h3>فئات التقدير</h3>
    <table>
        <thead><tr><th>التقدير</th><th>من</th><th>إلى</th></tr></thead>
        <tbody>
            @foreach ($bands as $band)
                <tr><td>{{ $band['label'] }}</td><td class="num">{{ $band['from'] }}</td><td class="num">{{ $band['to'] }}</td></tr>
            @endforeach
        </tbody>
    </table>

    @if (count($expectedTotals) > 0)
        <h3>الإجمالي المتوقع لكبريات كل مستوى</h3>
        <table>
            <tbody>
                @foreach ($expectedTotals as [$label, $value])
                    <tr><td>{{ $label }}</td><td class="num">{{ $value }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @foreach ($policySections as $title => $rows)
        <h3>{{ $title }}</h3>
        <table>
            <tbody>
                @foreach ($rows as [$label, $value])
                    <tr><td style="width: 55%">{{ $label }}</td><td>{{ $value }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endforeach

    @foreach ($levels as $level => $rules)
        <h2>قواعد المقررات - المستوى {{ $level }}</h2>
        @if (count($rules) === 0)
            <p>لا توجد قواعد مقررات لهذا المستوى في هذا الإصدار.</p>
        @else
            @foreach (['REGULAR', 'INTISAB'] as $type)
                @php($typeRules = array_values(array_filter($rules, fn ($r) => $r['enrollment_type'] === $type)))
                @if (count($typeRules) > 0)
                    <h3>صفة القيد: {{ L::type($type) }}</h3>
                    <table>
                        <thead>
                            <tr>
                                <th>المقرر</th><th>الرمز</th><th>الكبرى</th><th>الصغرى</th><th>أعمال السنة</th><th>الامتحان</th>
                                <th>حد الامتحان</th><th>الرفع</th><th>الفترات</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($typeRules as $rule)
                                <tr>
                                    <td>{{ $rule['name'] }}</td>
                                    <td class="num">{{ $rule['official_code'] ?? '—' }}</td>
                                    <td class="num">{{ L::mark($rule['max_mark']) }}</td>
                                    <td class="num">{{ L::mark($rule['min_mark']) }}</td>
                                    <td class="num">{{ L::mark($rule['max_coursework']) }}</td>
                                    <td class="num">{{ L::mark($rule['max_exam']) }}</td>
                                    <td>{{ L::examMin($rule) }}</td>
                                    <td>{{ L::raise($rule) }}</td>
                                    <td>
                                        @foreach ($rule['terms'] as $term)
                                            {{ $term['label'] ?? '' ?: L::pick(L::TERM_KIND, $term['kind'] ?? null) }}@if (! $loop->last)، @endif
                                        @endforeach
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            @endforeach
        @endif
    @endforeach
</body>
</html>
