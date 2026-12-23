<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>بطاقة الفصل الأول والفترة الأولى</title>
    @include('partials.appearance')
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: var(--app-font-family); }
        body { background: rgb(var(--shade-50, 240 249 255)); color: #0f172a; min-height: 100vh; padding: 24px 16px; }
        .box { max-width: 720px; margin: 0 auto; }
        h1 { color: rgb(var(--shade-700, 3 105 161)); font-size: 1.5rem; margin-bottom: 16px; text-align: center; }
        .card { background: #fff; border: 1px solid rgb(var(--shade-200, 186 230 253)); border-radius: 12px; padding: 20px; margin-bottom: 16px; }
        label { display: block; font-weight: 600; margin: 12px 0 6px; }
        input { width: 100%; padding: 10px; border: 1px solid rgb(var(--shade-300, 125 211 252)); border-radius: 8px; font-size: 1rem; }
        button { margin-top: 16px; width: 100%; padding: 12px; background: rgb(var(--shade-600, 2 132 199)); color: #fff; border: 0; border-radius: 8px; font-size: 1rem; font-weight: 600; cursor: pointer; }
        .msg { background: #fef3c7; border: 1px solid #f59e0b; border-radius: 8px; padding: 12px; margin-bottom: 16px; }
        dl { display: grid; grid-template-columns: max-content 1fr; gap: 8px 16px; }
        dt { color: #475569; }
        dd { font-weight: 600; }
        .scroll { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        th, td { border: 1px solid rgb(var(--shade-200, 186 230 253)); padding: 8px; text-align: center; }
        th { background: rgb(var(--shade-100, 224 242 254)); }
        td.follow { color: #b45309; font-weight: 600; }
        tfoot td { font-weight: 700; background: #f8fafc; }
        .note { color: #475569; font-size: .9rem; text-align: center; }
    </style>
</head>
<body>
<div class="box">
    <h1>بطاقة الفصل الدراسي الأول والفترة الأولى</h1>
    <form class="card" method="POST" action="{{ route('term-card.lookup.search') }}" autocomplete="off">
        @csrf
        <label for="academic_number">رقم القيد</label>
        <input id="academic_number" name="academic_number" value="{{ $number }}" required maxlength="40" inputmode="numeric">
        <label for="identity">الرقم الوطني (أو رقم جواز السفر)</label>
        <input id="identity" name="identity" required maxlength="40" autocomplete="off">
        <button type="submit">عرض البطاقة</button>
    </form>

    @if ($message)
        <div class="msg">{{ $message }}</div>
    @endif

    @if ($card)
        @php($l = $card['labels'])
        <div class="card">
            <dl>
                <dt>الاسم</dt><dd>{{ $card['name'] }}</dd>
                <dt>رقم القيد</dt><dd>{{ $card['academic_number'] }}</dd>
                <dt>المستوى</dt><dd>{{ $card['level'] }}</dd>
                <dt>العام الدراسي</dt><dd>{{ $card['year'] }}</dd>
                <dt>البطاقة</dt><dd>{{ $card['term_name'] }}</dd>
            </dl>
            <div class="scroll">
                <table>
                    <thead>
                    <tr>
                        <th>م</th><th>المقرر</th>
                        @if ($l['show_coursework'])<th>{{ $l['coursework_label'] }}</th>@endif
                        @if ($l['show_exam'])<th>{{ $l['exam_label'] }}</th>@endif
                        @if ($l['show_total'])<th>المجموع</th>@endif
                        <th>من</th><th>التقدير</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($card['rows'] as $row)
                        <tr>
                            <td>{{ $row['no'] }}</td><td>{{ $row['subject'] }}</td>
                            @if ($l['show_coursework'])<td>{{ $row['coursework'] }}</td>@endif
                            @if ($l['show_exam'])<td>{{ $row['exam'] }}</td>@endif
                            @if ($l['show_total'])<td>{{ $row['total'] }}</td>@endif
                            <td>{{ $row['max'] }}</td>
                            <td @class(['follow' => $row['follow_up']])>{{ $row['grade'] }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                    <tfoot>
                    <tr>
                        <td colspan="{{ 2 + ($l['show_coursework'] ? 1 : 0) + ($l['show_exam'] ? 1 : 0) + ($l['show_total'] ? 1 : 0) }}">المجموع: {{ $card['totals']['mark'] }}</td>
                        <td>{{ $card['totals']['max'] }}</td>
                        <td>@if ($card['totals']['percentage'] !== ''){{ $card['totals']['percentage'] }}%@endif</td>
                    </tr>
                    </tfoot>
                </table>
            </div>
        </div>
        <p class="note">{{ $l['note'] }} هذه البطاقة للاطلاع؛ النسخة الرسمية تُطلب من الفرع.</p>
    @endif
</div>
</body>
</html>
