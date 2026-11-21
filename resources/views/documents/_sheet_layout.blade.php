{{-- K-1: shell of the print-only operational sheets (seat-numbers list, mark sheet). No serial, no QR, no archive: tables only so the browser prints it as shown. --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<title>{{ $p['title'] }}</title>
<style>
    @page { size: A4; margin: 10mm; }
    body { font-family: {{ config('documents.font_family') }}, 'Segoe UI', Tahoma, sans-serif; font-size: 10pt; direction: rtl; text-align: right; }
    table { width: 100%; border-collapse: collapse; }
    td, th { padding: 2px 5px; }
    .grid td, .grid th { border: 1px solid #444; }
    .grid th { background: #eee; }
    .center { text-align: center; }
    .title { font-size: 13pt; font-weight: bold; margin: 6px 0; }
    .muted { color: #555; font-size: 9pt; }
    .num { text-align: center; direction: ltr; }
</style>
</head>
<body>
<table>
    <tr>
        <td class="center">
            <div>{{ $p['header']['gov'] }}</div>
            <div>{{ $p['header']['ministry'] }}</div>
            <div>{{ $p['header']['department'] }}</div>
            <div><strong>{{ $p['header']['institute'] }}</strong></div>
        </td>
    </tr>
</table>
<div class="center title">{{ $p['title'] }}</div>
@yield('context')
@yield('body')
<table style="margin-top: 14px;">
    <tr>
        @if (array_key_exists('teacher', $p['context'] ?? []))
            <td class="center" data-signature="teacher">
                <div>توقيع مدرس المادة</div>
                <div>{{ $p['context']['teacher'] ?? '' }}</div>
                <div style="height: 38px;"></div>
            </td>
        @endif
        @foreach ($p['signatories'] as $signatory)
            <td class="center" data-signature="1">
                <div>{{ $signatory['title'] }}</div>
                <div>{{ $signatory['name'] }}</div>
                <div style="height: 38px;"></div>
                <div data-stamp="1" style="border: 1px dashed #777; width: 70px; height: 70px; margin: 4px auto 0;"></div>
            </td>
        @endforeach
    </tr>
</table>
<div class="muted" style="margin-top: 8px;">طُبعت بواسطة: {{ $p['printed_by'] }} - {{ $p['printed_at'] }} (ورقة تشغيلية للطباعة فقط، غير مؤرشفة ولا تحمل رقماً تسلسلياً)</div>
</body>
</html>
