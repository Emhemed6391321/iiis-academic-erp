{{-- Generic official document (feature 006, stub until the family templates of US1/US4/US5). It prints values; it never computes any. --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<title>{{ $p['doc']['title'] }} {{ $p['doc']['serial'] }}</title>
<style>
    @page { size: A4; margin: 12mm; }
    body { font-family: {{ config('documents.font_family') }}, 'Segoe UI', Tahoma, sans-serif; font-size: 12pt; direction: rtl; text-align: right; }
    table { width: 100%; border-collapse: collapse; }
    td, th { padding: 3px 6px; }
    .grid td, .grid th { border: 1px solid #444; }
    .center { text-align: center; }
    .title { font-size: 16pt; font-weight: bold; margin: 10px 0; }
    .muted { color: #555; font-size: 10pt; }
</style>
</head>
<body>
<table>
    <tr>
        <td class="center">
            <div>{{ $p['header']['gov'] }}</div>
            <div>{{ $p['header']['ministry'] }}</div>
            <div>{{ $p['header']['department'] }}</div>
            <div>{{ $p['header']['institute'] }}</div>
        </td>
    </tr>
</table>

<div class="center title">{{ $p['doc']['title'] }}</div>
@if (($p['doc']['intro'] ?? '') !== '')
    <p>{{ $p['doc']['intro'] ?? '' }}</p>
@endif

<table class="grid">
    <tr><th>الاسم</th><td>{{ $p['student']['full_name'] }}</td><th>اسم الأم</th><td>{{ $p['student']['mother_name'] }}</td></tr>
    <tr><th>الجنسية</th><td>{{ $p['student']['nationality'] }}</td><th>تاريخ الميلاد</th><td><span class="num">{{ $p['student']['birth_date'] }}</span></td></tr>
    <tr><th>الرقم الوطني / جواز السفر</th><td><span class="num">{{ $p['student']['national_or_passport'] }}</span></td><th>رقم القيد</th><td><span class="num">{{ $p['student']['academic_number'] ?? '' }}</span></td></tr>
    <tr><th>السنة الدراسية</th><td>{{ $p['enrollment']['level'] }}</td><th>العام الدراسي</th><td><span class="num">{{ $p['enrollment']['year_hijri'] }}</span> هـ / <span class="num">{{ $p['enrollment']['year_gregorian'] }}</span> م</td></tr>
</table>

@if (count($p['rows']) > 0)
<table class="grid">
    @foreach ($p['rows'] as $row)
        <tr>
            <td>{{ $row['no'] ?? '' }}</td>
            <td>{{ $row['subject'] ?? '' }}</td>
            <td>{{ $row['total'] ?? '' }}</td>
        </tr>
    @endforeach
</table>
@endif

<table style="margin-top: 24px;">
    <tr>
        @foreach ($p['signatories'] as $signatory)
            <td class="center">
                @if ($signatory['show_title'])
                    <div>{{ $signatory['title'] }}</div>
                @endif
                @if ($signatory['show_name'])
                    <div>{{ $signatory['name'] }}</div>
                @endif
                <div style="height: 40px;"></div>
                @if (! empty($signatory['stamp']))
                    <div style="border: 1px dashed #777; width: 70px; height: 70px; margin: 4px auto 0;"></div>
                @endif
            </td>
        @endforeach
    </tr>
</table>

<table style="margin-top: 16px;">
    <tr>
        <td class="muted">
            <div>الرقم التسلسلي: {{ $p['doc']['serial'] }}</div>
            <div>تاريخ الإصدار: <span class="num">{{ $p['doc']['issued_hijri'] }}</span> هـ / <span class="num">{{ $p['doc']['issued_gregorian'] }}</span> م</div>
            <div>{{ $p['footer']['text'] }}</div>
        </td>
        <td style="width: 110px;">{!! $p['doc']['qr_svg'] !!}</td>
    </tr>
</table>
</body>
</html>
