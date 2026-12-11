{{-- Report card of the first semester (years 1-2) or the first period (year 3). Branch document; values only, no pass or fail.
     Own page (design 2 chosen by the owner 2027-02-28): a navy and gold double frame filling one A4 page, Amiri headings.
     Tables only (no flex/grid). Prints values, never computes: row height and the totals span come from the payload. --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<title>{{ $p['doc']['title'] }} {{ $p['doc']['serial'] }}</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@400;500;600;700&family=Amiri:wght@400;700&display=swap" rel="stylesheet">
<style>
    @page { size: A4; margin: 0; }
    * { -webkit-print-color-adjust: exact; print-color-adjust: exact; box-sizing: border-box; }
    html { background: #cbd5e1; }
    body { margin: 0; direction: rtl; text-align: right; font-family: 'IBM Plex Sans Arabic', {{ config('documents.font_family') }}, 'Segoe UI', Tahoma, sans-serif; color: #1f2937; font-size: 11pt; }
    @media print { html { background: #ffffff; } .page { margin: 0 !important; box-shadow: none !important; } }
    table { width: 100%; border-collapse: collapse; }
    td, th { vertical-align: middle; }
    .num { direction: ltr; unicode-bidi: isolate; }
    .c { text-align: center; }

    .page { width: 210mm; height: 297mm; margin: 8mm auto; padding: 9mm; background: #ffffff; box-shadow: 0 2px 12px rgba(0,0,0,.25); position: relative; overflow: hidden; }
    .frame { border: 2.5px solid #1e3a5f; padding: 1.5mm; height: 279mm; }
    .inner { border: 1px solid #b08d57; height: 100%; padding: 5mm 8mm; position: relative; }

    .head img { width: 22mm; height: 22mm; }
    .gov { font-family: 'Amiri', serif; font-size: 12pt; font-weight: 700; color: #1e3a5f; line-height: 1.35; }
    .inst { font-family: 'Amiri', serif; font-size: 13.5pt; font-weight: 700; color: #1e3a5f; line-height: 1.5; }
    .meta { font-size: 9.5pt; color: #4b5563; line-height: 1.8; }
    .orn { text-align: center; color: #b08d57; font-size: 10pt; letter-spacing: 6px; margin: 1mm 0 0; line-height: 1.2; }
    .title { text-align: center; margin: 1mm 0 4mm; font-family: 'Amiri', serif; font-size: 21pt; font-weight: 700; color: #1e3a5f; }

    .info td { padding: 4px; font-size: 11.5pt; border-bottom: 1px dotted #b08d57; }
    .info .k { color: #8a6d3b; font-weight: 600; width: 16%; }

    .marks { margin-top: 4mm; }
    .marks th, .marks td { border: 1px solid #c9b48a; padding: 0 8px; font-size: 11.5pt; }
    .marks thead th { background: #1e3a5f; color: #f5e9d3; border-color: #1e3a5f; font-weight: 600; text-align: center; height: 11mm; line-height: 1.25; }
    .marks .tot { font-weight: 700; }
    .marks .grade { white-space: nowrap; }
    .marks .follow { color: #9a3412; font-weight: 700; font-size: 10.5pt; }
    .marks tfoot td { background: #f7f1e6; color: #1e3a5f; font-weight: 700; font-size: 12pt; height: 8mm; }

    .note { color: #6b7280; font-size: 9.5pt; margin: 4mm 0 0; text-align: center; }
    .sign { margin-top: 3mm; }
    .sign td { text-align: center; vertical-align: top; }
    .who { font-family: 'Amiri', serif; font-weight: 700; color: #1e3a5f; font-size: 14pt; }
    .name { font-size: 11.5pt; }
    .line { border-bottom: 1px solid #b08d57; height: 9mm; margin: 0 26%; }
    .stamp { border: 1.5px double #b08d57; border-radius: 50%; width: 22mm; height: 22mm; margin: 0 auto; color: #b08d57; font-size: 8pt; text-align: center; line-height: 22mm; }

    .foot { position: absolute; left: 9mm; right: 9mm; bottom: 5mm; border-top: 1px solid #b08d57; }
    .foot td { padding-top: 4px; color: #6b7280; font-size: 8.5pt; }
    .foot .qr { width: 24mm; text-align: left; }
    .foot .qr svg { width: 19mm; height: 19mm; }
</style>
</head>
<body>
<div class="page">
@if (! empty($p['doc']['preview']))
<div data-preview="1" style="position: absolute; top: 38%; left: 0; right: 0; text-align: center; font-size: 96pt; font-weight: bold; color: #d9d9d9; transform: rotate(-30deg);">معاينة</div>
@endif
<div class="frame"><div class="inner">

<table class="head">
    <tr>
        <td style="width: 38%;" class="c">
            <div class="gov">{{ $p['header']['gov'] }}</div>
            <div class="gov">{{ $p['header']['ministry'] }}</div>
            <div class="gov">{{ $p['header']['department'] }}</div>
        </td>
        <td style="width: 24%;" class="c">@include('documents._logo')</td>
        <td style="width: 38%;" class="c">
            <div class="inst">{{ $p['header']['institute'] }}</div>
            @if (($p['doc']['serial'] ?? '') !== '')
                <div class="meta">الرقم التسلسلي: <span class="num">{{ $p['doc']['serial'] }}</span></div>
            @endif
            @if (($p['doc']['issued_gregorian'] ?? '') !== '')
                <div class="meta">التاريخ: <span class="num">{{ $p['doc']['issued_hijri'] }}</span> هـ الموافق <span class="num">{{ $p['doc']['issued_gregorian'] }}</span> م</div>
            @endif
        </td>
    </tr>
</table>
<div class="orn">◆ ◆ ◆</div>
<div class="title">{{ $p['doc']['title'] }}</div>

<table class="info">
    <tr><td class="k">الاسم</td><td style="width: 34%;"><b>{{ $p['student']['full_name'] }}</b></td><td class="k">رقم القيد</td><td><span class="num">{{ $p['student']['academic_number'] }}</span></td></tr>
    <tr><td class="k">السنة الدراسية</td><td>{{ $p['enrollment']['level'] }}</td><td class="k">العام الدراسي</td><td><span class="num">{{ $p['enrollment']['year_hijri'] }}</span> هـ / <span class="num">{{ $p['enrollment']['year_gregorian'] }}</span> م</td></tr>
    <tr><td class="k">القسم</td><td>{{ $p['enrollment']['section'] }}</td><td class="k">رقم الجلوس</td><td><span class="num">{{ $p['student']['seat_no'] }}</span></td></tr>
</table>

<table class="marks">
    <thead>
        <tr>
            <th style="width: 7%;">م</th><th style="width: 31%;">المقرر</th><th>الدرجة العظمى</th>
            @if ($p['card']['show_coursework'])<th>{{ $p['card']['coursework_label'] }}</th>@endif
            @if ($p['card']['show_exam'])<th>{{ $p['card']['exam_label'] }}</th>@endif
            @if ($p['card']['show_total'] ?? true)<th>المجموع</th>@endif<th style="width: 19%;">التقدير</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($p['rows'] as $row)
            <tr data-row="subject" style="height: {{ $p['card']['row_height'] ?? '7.5' }}mm;">
                <td class="c"><span class="num">{{ $row['no'] }}</span></td><td>{{ $row['subject'] }}</td><td class="c"><span class="num">{{ $row['max'] }}</span></td>
                @if ($p['card']['show_coursework'])<td class="c"><span class="num">{{ $row['coursework'] }}</span></td>@endif
                @if ($p['card']['show_exam'])<td class="c"><span class="num">{{ $row['exam'] }}</span></td>@endif
                @if ($p['card']['show_total'] ?? true)<td class="c tot"><span class="num">{{ $row['total'] }}</span></td>@endif
                <td class="c grade">@if (! empty($row['follow_up']))<span class="follow">{{ $row['grade'] }}</span>@else{{ $row['grade'] }}@endif</td>
            </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr data-row="totals">
            <td colspan="2" class="c">المجموع الكلي</td>
            <td class="c"><span class="num">{{ $p['totals']['max'] }}</span></td>
            @if (($p['card']['gap_span'] ?? 0) > 0)<td colspan="{{ $p['card']['gap_span'] }}"></td>@endif
            <td class="c"><span class="num">{{ $p['totals']['mark'] }}</span></td>
            <td class="c">النسبة <span class="num">{{ $p['totals']['percentage'] }}%</span></td>
        </tr>
    </tfoot>
</table>

<p class="note" data-card-note>{{ $p['card']['note'] }}</p>

<table class="sign">
    <tr>
        @foreach ($p['signatories'] as $signatory)
            <td data-signature="{{ $signatory['slot_key'] }}">
                @if ($signatory['show_title'])
                    <div class="who">{{ $signatory['title'] }}</div>
                @endif
                @if ($signatory['show_name'])
                    <div class="name">{{ $signatory['name'] }}</div>
                @endif
                <div class="line"></div>
            </td>
            @if (! empty($signatory['stamp']))
                <td><div class="stamp">الختم</div></td>
            @endif
        @endforeach
    </tr>
</table>

<div class="foot"><table style="table-layout: fixed;">
    <tr>
        <td>
            <div>الرقم التسلسلي: <span class="num">{{ $p['doc']['serial'] }}</span> &nbsp;|&nbsp; تاريخ الإصدار: <span class="num">{{ $p['doc']['issued_hijri'] }}</span> هـ / <span class="num">{{ $p['doc']['issued_gregorian'] }}</span> م</div>
            <div>للتحقق من صحة الوثيقة امسح الرمز.</div>
            @if (($p['footer']['text'] ?? '') !== '')
                <div>{{ $p['footer']['text'] }}</div>
            @endif
        </td>
        <td class="qr" data-qr="verify">{!! $p['doc']['qr_svg'] !!}</td>
    </tr>
</table></div>

</div></div>
</div>
</body>
</html>
