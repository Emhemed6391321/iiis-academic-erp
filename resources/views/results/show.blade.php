<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>نتيجة الطالب</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: var(--app-font-family); background: #f1f5f9; color: #0f172a; margin: 0; line-height: 1.6; }
        .page { max-width: 1100px; margin: 0 auto; padding: 16px; }
        .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; margin-bottom: 12px; }
        h1 { font-size: 20px; margin: 0; color: var(--primary-dark); }
        h2 { font-size: 16px; margin: 0 0 8px; color: #334155; }
        .card { background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
        .card.streak { border-color: #dc2626; background: #fef2f2; }
        .meta { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 6px 16px; font-size: 14px; }
        .meta b { color: #475569; font-weight: 600; }
        .wrap { overflow-x: auto; }
        table { border-collapse: collapse; width: 100%; background: #fff; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: right; font-size: 14px; }
        th { background: #e2e8f0; color: #334155; white-space: nowrap; }
        td.num { text-align: center; }
        tr.fail td { background: #fee2e2; }
        .badge { display: inline-block; padding: 1px 10px; border-radius: 999px; font-size: 12px; border: 1px solid #94a3b8; background: #f8fafc; }
        .badge.bad { border-color: #dc2626; background: #fef2f2; color: #991b1b; }
        .badge.warn { border-color: #d97706; background: #fffbeb; color: #92400e; }
        .badge.ok { border-color: #16a34a; background: #f0fdf4; color: #166534; }
        .small { font-size: 12px; color: #64748b; }
        a { color: var(--primary-dark); }
    </style>
    @include('partials.service-page')
</head>
<body>
@php
    $e = $detail['enrollment'];
    $fmt = fn ($hundredths) => $hundredths === null ? '-' : number_format($hundredths / 100, 2);
@endphp
<div class="page">
    <div class="bar">
        <h1>نتيجة الطالب</h1>
        @include('partials.back-link', ['href' => '/results?year=' . $yearId, 'label' => 'العودة إلى النتائج'])
    </div>

    <div class="card {{ $detail['consecutive_fails'] >= 2 ? 'streak' : '' }}" id="student-header">
        <div class="meta">
            <div><b>الطالب:</b> {{ $e['student_name'] ?? '-' }}</div>
            <div><b>الرقم الأكاديمي:</b> {{ $e['academic_number'] ?? '-' }}</div>
            <div><b>العام الدراسي:</b> {{ $e['academic_year'] ?? '-' }}</div>
            <div><b>المستوى:</b> {{ $e['level_name'] ?? '-' }}</div>
            <div><b>نوع القيد:</b> {{ \App\Services\Results\ResultLabels::enrollmentType($e['enrollment_type']) }}</div>
            <div><b>سنوات الرسوب المتتالية:</b>
                @if($detail['consecutive_fails'] >= 2)
                    <span class="badge bad" id="fail-streak-badge">{{ $detail['consecutive_fails'] }} سنوات متتالية - الطالب بحاجة إلى متابعة</span>
                @else
                    {{ $detail['consecutive_fails'] }}
                @endif
            </div>
        </div>
    </div>

    @if(! empty($detail['incomplete']))
        <div class="card" id="results-incomplete">
            <h2>النتيجة غير مكتملة</h2>
            <p>لا تُحتسب النتيجة قبل اعتماد درجات جميع المقررات. المقررات الناقصة:</p>
            <ul>
                @foreach($missingNames as $name)
                    <li>{{ $name }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @forelse($detail['results'] as $result)
        <div class="card result-round" data-round="{{ $result['round'] }}">
            <h2>{{ \App\Services\Results\ResultLabels::round($result['round']) }}</h2>
            <div class="meta">
                <div><b>القرار:</b> {{ \App\Services\Results\ResultLabels::outcome($result['outcome']) }}</div>
                <div><b>النسبة:</b> {{ $result['percentage'] === null ? '-' : number_format($result['percentage'], 2) . '%' }}</div>
                <div><b>التقدير:</b> {{ $bands[$result['grade_band']] ?? '-' }}</div>
                <div><b>أيام الغياب بدون عذر:</b> {{ $result['unexcused_absences'] }}</div>
                <div><b>الحالة:</b> <span class="badge {{ $result['state'] === 'STALE' ? 'warn' : 'ok' }}">{{ \App\Services\Results\ResultLabels::state($result['state']) }}</span></div>
                <div><b>تاريخ الاحتساب:</b> {{ $result['computed_at'] ? \Illuminate\Support\Carbon::parse($result['computed_at'])->format('Y-m-d H:i') : '-' }}</div>
            </div>
            @foreach($result['suggestions'] as $suggestion)
                <p class="small">{{ \App\Services\Results\ResultLabels::suggestion(is_array($suggestion) ? ($suggestion['type'] ?? null) : $suggestion) }}</p>
            @endforeach

            <div class="wrap" style="margin-top:10px">
                <table>
                    <thead>
                    <tr><th>المقرر</th><th>الأعمال</th><th>الامتحان</th><th>الدرجة</th><th>النهاية العظمى</th><th>النتيجة</th><th>ملاحظة</th></tr>
                    </thead>
                    <tbody>
                    @foreach($result['subjects'] as $s)
                        <tr class="{{ $s['outcome'] === 'FAIL' ? 'fail' : '' }}">
                            <td>{{ $s['subject_name'] ?? '-' }}</td>
                            <td class="num">{{ $fmt($s['detail']['coursework'] ?? null) }}</td>
                            <td class="num">{{ $fmt($s['detail']['exam'] ?? null) }}</td>
                            <td class="num">{{ $fmt($s['detail']['mark'] ?? null) }}</td>
                            <td class="num">{{ $fmt($s['detail']['max'] ?? null) }}</td>
                            <td>{{ \App\Services\Results\ResultLabels::subjectOutcome($s['outcome']) }}</td>
                            <td class="small">
                                @if(! empty($s['detail']['raised'])) رُفعت الدرجة إلى الحد الأدنى للنجاح وفق القواعد @endif
                                @if($s['state'] === 'STALE') تحتاج إلى إعادة احتساب @endif
                                @php($fx = $s['detail']['first_round_exam'] ?? null)
                                @if($fx)
                                    <div class="first-round-exam-excluded">
                                        <s>امتحان الدور الأول: {{ $fx['value'] !== null ? $fmt($fx['value']) : (($fx['absence'] ?? null) ? 'غياب' : '-') }}</s>
                                        (مُلغى من الاحتساب) - المحتسب امتحان الدور الثاني: {{ $fmt($s['detail']['exam'] ?? null) }}
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @empty
        <div class="card" id="results-none"><p>لم تُحتسب نتيجة لهذا القيد بعد.</p></div>
    @endforelse
</div>
</body>
</html>
