{{-- K-1: shell of the print-only operational sheets (seat-numbers list, mark sheet). No serial, no QR, no archive: tables only so the browser prints it as shown. --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<title>{{ $p['title'] }}</title>
@include('documents._style')
<style>@page { @bottom-center { content: "صفحة " counter(page) " من " counter(pages); font: 8pt 'IBM Plex Sans Arabic', sans-serif; color: #64748b; } }</style>
</head>
<body>
@include('documents._header')
<div class="title"><span>{{ $p['title'] }}</span></div>
@yield('context')
@yield('body')
<div class="tail">{{-- the footer never goes to a page of its own --}}
<table class="sign" style="margin-top: 8px;">
    <tr>
        @if (array_key_exists('teacher', $p['context'] ?? []))
            <td class="center" data-signature="teacher">
                <div class="who">توقيع مدرس المقرر</div>
                <div class="name">{{ $p['context']['teacher'] ?? '' }}</div>
                <div class="line"></div>
            </td>
        @endif
        @foreach ($p['blank_signatures'] ?? [] as $who)
            <td class="center" data-signature="blank">
                <div class="who">توقيع {{ $who }}</div>
                <div class="name">&nbsp;</div>
                <div class="line"></div>
            </td>
        @endforeach
        @foreach ($p['signatories'] as $signatory)
            <td class="center" data-signature="1">
                <div class="who">{{ $signatory['title'] }}</div>
                <div class="name">{{ $signatory['name'] }}</div>
                <div class="line"></div>
                <div data-stamp="1" class="stamp"></div>
                <div class="stamp-label">الختم</div>
            </td>
        @endforeach
    </tr>
</table>
<div class="muted doc-foot" style="padding-top: 6px;">طُبعت بواسطة: {{ $p['printed_by'] }} - {{ $p['printed_at'] }} (ورقة تشغيلية للطباعة فقط، غير مؤرشفة ولا تحمل رقماً تسلسلياً)</div>
</div>
</body>
</html>
