<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>الاستعلام عن النتيجة</title>
    @include('partials.appearance')
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: var(--app-font-family); }
        body { background: rgb(var(--shade-50, 240 249 255)); color: #0f172a; min-height: 100vh; padding: 24px 16px; }
        .box { max-width: 680px; margin: 0 auto; }
        h1 { color: rgb(var(--shade-700, 3 105 161)); font-size: 1.5rem; margin-bottom: 16px; text-align: center; }
        .card { background: #fff; border: 1px solid rgb(var(--shade-200, 186 230 253)); border-radius: 12px; padding: 20px; margin-bottom: 16px; }
        label { display: block; font-weight: 600; margin: 12px 0 6px; }
        input { width: 100%; padding: 10px; border: 1px solid rgb(var(--shade-300, 125 211 252)); border-radius: 8px; font-size: 1rem; }
        button { margin-top: 16px; width: 100%; padding: 12px; background: rgb(var(--shade-600, 2 132 199)); color: #fff; border: 0; border-radius: 8px; font-size: 1rem; font-weight: 600; cursor: pointer; }
        .msg { background: #fef3c7; border: 1px solid #f59e0b; border-radius: 8px; padding: 12px; margin-bottom: 16px; }
        dl { display: grid; grid-template-columns: max-content 1fr; gap: 8px 16px; }
        dt { color: #475569; }
        dd { font-weight: 600; }
        table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        th, td { border: 1px solid rgb(var(--shade-200, 186 230 253)); padding: 8px; text-align: center; }
        th { background: rgb(var(--shade-100, 224 242 254)); }
        .note { color: #475569; font-size: .9rem; text-align: center; }
    </style>
</head>
<body>
<div class="box">
    <h1>الاستعلام عن النتيجة</h1>
    <form class="card" method="POST" action="{{ route('results.lookup.search') }}" autocomplete="off">
        @csrf
        <label for="seat_number">رقم الجلوس</label>
        <input id="seat_number" name="seat_number" value="{{ $seat }}" required maxlength="40" inputmode="numeric">
        <label for="identity">الرقم الوطني (أو رقم جواز السفر)</label>
        <input id="identity" name="identity" required maxlength="40" autocomplete="off">
        <button type="submit">عرض النتيجة</button>
    </form>

    @if ($message)
        <div class="msg">{{ $message }}</div>
    @endif

    @if ($result)
        <div class="card">
            <dl>
                <dt>الاسم</dt><dd>{{ $result['name'] }}</dd>
                <dt>المستوى</dt><dd>{{ $result['level'] }}</dd>
                <dt>العام الدراسي</dt><dd>{{ $result['year'] }}</dd>
                <dt>الدور</dt><dd>{{ $result['round'] }}</dd>
                <dt>النتيجة</dt><dd>{{ $result['outcome'] }}</dd>
                <dt>النسبة</dt><dd>{{ $result['percentage'] }}</dd>
                <dt>التقدير</dt><dd>{{ $result['band'] }}</dd>
            </dl>
            <table>
                <thead><tr><th>المقرر</th><th>الدرجة</th><th>من</th><th>الحالة</th></tr></thead>
                <tbody>
                @foreach ($result['rows'] as $row)
                    <tr><td>{{ $row['subject'] }}</td><td>{{ $row['total'] }}</td><td>{{ $row['max'] }}</td><td>{{ $row['status'] }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <p class="note">هذه نتيجة للاطلاع؛ الوثيقة الرسمية تُطلب من الفرع.</p>
    @endif
</div>
</body>
</html>
