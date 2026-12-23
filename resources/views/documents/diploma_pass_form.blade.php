{{-- Diploma pass form (استمارة نجاح الدبلوم), after the owner's sample of 2026-12-23 in the dark blue of the system: QR, letterhead and
     photo on top, the student in labelled boxes, one table of marks with its total, then the result, the serial and the signatures.
     Central document; values only, tables only. --}}
@extends('documents._layout')
@section('sheet')
<style>
    @page { size: A4; margin: 9mm 10mm; }
    .pf-head td { padding: 0; }
    .pf-side { width: 30mm; }
    .pf-side svg { width: 27mm; height: 27mm; }
    .pf-side div { font-size: 7.5pt; color: #475569; }
    .pf-photo { width: 26mm; height: 32mm; border: 1mm solid #cbd5e1; }
    td.pf-photo { text-align: center; color: #94a3b8; font-size: 8.5pt; }
    .pf-gov { font-size: 9.5pt; font-weight: 600; color: #123f8f; line-height: 1.6; }
    .pf-inst { font-size: 14pt; font-weight: 700; color: #0b2a63; line-height: 1.5; }
    .pf-logo img { width: 25mm; height: 25mm; }
    .pf-rule { border-top: 0.8mm solid #123f8f; margin: 2mm 0 2.5mm; }
    .pf-title { text-align: center; font-size: 16pt; font-weight: 700; color: #1e293b; margin: 0 0 2.5mm; }
    .pf-title span { background: #123f8f; color: #ffffff; border-radius: 5mm; padding: 0.5mm 4mm 1mm; font-size: 12pt; font-weight: 600; white-space: nowrap; }
    .pf-row { table-layout: fixed; margin-bottom: 1mm; }
    .pf-row > tbody > tr > td { padding: 0 0 0 1.2mm; }
    .pf-row > tbody > tr > td:last-child { padding-left: 0; }
    .pf-box { border-collapse: separate; border-spacing: 0; }
    .pf-box th { background: #123f8f; background-image: linear-gradient(to left, #1a56b8, #0b2a63); color: #ffffff; font-weight: 600; font-size: 11pt; padding: 1mm 1mm; border-radius: 0 1.2mm 1.2mm 0; text-align: center; white-space: nowrap; }
    .pf-box td { border: 0.8px solid #b8c7e0; border-right: 0; border-radius: 1.2mm 0 0 1.2mm; text-align: center; font-size: 11pt; font-weight: 600; padding: 1mm 1mm; }
    .pf-box.big th, .pf-box.big td { font-size: 13.5pt; font-weight: 700; padding: 1.4mm; }
    .pf-line { font-size: 10.5pt; margin: 3mm 0 1.5mm; }
    .pf-marks { border-collapse: separate; border-spacing: 0; border: 1px solid #7f95bd; border-radius: 1.5mm; }
    .pf-marks th { background: #e3ebf8; color: #0b2a63; font-weight: 700; font-size: 10.5pt; padding: 1.4mm 1mm; border-bottom: 1px solid #7f95bd; text-align: center; }
    .pf-marks td { font-size: 11.5pt; line-height: 1.4; text-align: center; padding: 0.85mm 1mm; border-bottom: 0.8px solid #d5deec; }
    .pf-marks tr.sum td { background: #cfddf5; color: #0b2a63; font-weight: 700; border-bottom: 0; }
    .pf-note { border: 0.8px dashed #64748b; font-size: 10pt; line-height: 1.7; padding: 1mm 2mm; margin: 2mm 0 0; }
    .pf-note b { color: #0b2a63; }
    .pf-sign { margin-top: 13mm; table-layout: fixed; }
    .pf-sign td { text-align: center; vertical-align: top; font-size: 12pt; line-height: 1.7; }
    .pf-sign .name { font-weight: 700; }
    .pf-sign .who { color: #334155; font-weight: 600; }
    .pf-foot { border-top: 0.8px dashed #94a3b8; font-size: 8.5pt; color: #334155; }
    .pf-foot td { padding: 1mm 1mm 0; white-space: nowrap; }
    .pf-foot b { color: #123f8f; }
    @media print { .pf-foot { position: fixed; bottom: 0; right: 0; } }
</style>
<table class="pf-head">
    <tr>
        <td class="pf-side center" data-qr="verify">{!! $p['doc']['qr_svg'] !!}<div>امسح الرمز للتحقق</div></td>
        <td>
            <table style="width: auto; margin: 0 auto;">
                <tr>
                    <td class="pf-logo" style="padding-left: 4mm;">@include('documents._logo')</td>
                    <td class="center">
                        <div class="pf-gov">{{ $p['header']['gov'] }}</div>
                        <div class="pf-gov">{{ $p['header']['ministry'] }}</div>
                        <div class="pf-gov">{{ $p['header']['department'] }}</div>
                        <div class="pf-inst">{{ $p['header']['institute'] }}</div>
                    </td>
                </tr>
            </table>
        </td>
        <td class="pf-side" style="text-align: left;">
            @if (! empty($p['student']['photo']))
                <img class="pf-photo" src="{{ $p['student']['photo'] }}" alt="صورة الطالب" style="object-fit: cover;">
            @else
                <table style="width: 26mm; margin-right: auto;"><tr><td class="pf-photo">صورة الطالب</td></tr></table>
            @endif
        </td>
    </tr>
</table>
<div class="pf-rule"></div>
<div class="pf-title">{{ $p['doc']['title'] }}@if ($p['enrollment']['section'] !== '') <span>{{ $p['enrollment']['section'] }}</span>@endif</div>

<table class="pf-row"><tr><td><table class="pf-box big"><tr><th style="width: 18%;">اسم {{ $p['doc']['gender_forms']['student'] }}</th><td>{{ $p['student']['full_name'] }}</td></tr></table></td></tr></table>
<table class="pf-row">
    <tr>
        <td style="width: 41%;"><table class="pf-box"><tr><th style="width: 32%;">اسم الأم</th><td>{{ $p['student']['mother_name'] }}</td></tr></table></td>
        <td style="width: 32%;"><table class="pf-box"><tr><th style="width: 38%;">تاريخ الميلاد</th><td><span class="num">{{ $p['student']['birth_date'] }}</span></td></tr></table></td>
        <td style="width: 27%;"><table class="pf-box"><tr><th style="width: 38%;">الجنسية</th><td>{{ $p['student']['nationality'] }}</td></tr></table></td>
    </tr>
</table>
<table class="pf-row">
    <tr>
        <td style="width: 41%;"><table class="pf-box"><tr><th style="width: 32%;">الفرع</th><td>{{ $p['enrollment']['branch'] }}</td></tr></table></td>
        <td style="width: 32%;"><table class="pf-box"><tr><th style="width: 38%;">صفة القيد</th><td>{{ $p['enrollment']['type_label'] }}</td></tr></table></td>
        <td style="width: 27%;"><table class="pf-box"><tr><th style="width: 38%;">رقم القيد</th><td><span class="num">{{ $p['student']['academic_number'] }}</span></td></tr></table></td>
    </tr>
</table>

<p class="pf-line">{{ $p['doc']['gender_forms']['student'] }} {{ $p['doc']['gender_forms']['mentioned'] }} أعلاه {{ $p['doc']['gender_forms']['examined'] }} في {{ $p['doc']['round_label'] ?? '' }} للعام الدراسي <span class="num">{{ $p['enrollment']['year_hijri'] }}</span> هـ - <span class="num">{{ $p['enrollment']['year_gregorian'] }}</span> م، و{{ $p['doc']['gender_forms']['obtained'] }} على الدرجات التالية:</p>

<table class="pf-marks">
    <thead>
        <tr>
            @foreach ($p['columns'] ?? [] as $column)
                @if ($column === 'subject')<th style="width: 30%;">المقررات الدراسية</th>
                @elseif ($column === 'max')<th>النهاية الكبرى</th>
                @elseif ($column === 'min')<th>النهاية الصغرى</th>
                @elseif ($column === 'coursework')<th>أعمال السنة</th>
                @elseif ($column === 'round1')<th>{{ ($p['doc']['round'] ?? 'FIRST') === 'FIRST' ? 'الامتحان النهائي' : 'امتحان الدور الأول' }}</th>
                @elseif ($column === 'round2' && ($p['doc']['round'] ?? 'FIRST') !== 'FIRST')<th>امتحان الدور الثاني</th>
                @elseif ($column === 'total')<th>المجموع</th>
                @endif
            @endforeach
        </tr>
    </thead>
    <tbody>
        @foreach ($p['rows'] as $row)
            <tr data-row="subject">
                @foreach ($p['columns'] as $column)
                    @if ($column === 'subject')<td>{{ $row['subject'] }}</td>
                    @elseif ($column === 'round1' && $row['round1_excluded'])<td style="white-space: nowrap;"><span class="num">{{ $row['round1'] }}</span> (مستبعد)</td>
                    @elseif ($column === 'no' || ($column === 'round2' && ($p['doc']['round'] ?? 'FIRST') === 'FIRST'))
                    @else<td class="num">{{ $row[$column] ?? '' }}</td>
                    @endif
                @endforeach
            </tr>
        @endforeach
        <tr class="sum">
            @foreach ($p['columns'] ?? [] as $column)
                @if ($column === 'subject')<td>المجموع العام</td>
                @elseif ($column === 'max')<td class="num">{{ $p['totals']['max'] }}</td>
                @elseif ($column === 'min')<td class="num">{{ $p['totals']['min'] ?? '' }}</td>
                @elseif ($column === 'total')<td class="num">{{ $p['totals']['mark'] }}</td>
                @elseif ($column === 'no' || ($column === 'round2' && ($p['doc']['round'] ?? 'FIRST') === 'FIRST'))
                @else<td>---</td>
                @endif
            @endforeach
        </tr>
    </tbody>
</table>

<table class="pf-row" style="margin-top: 1.2mm;">
    <tr>
        <td><table class="pf-box"><tr><th style="width: 40%;">النتيجة</th><td>{{ $p['totals']['result'] ?? '' }}</td></tr></table></td>
        <td><table class="pf-box"><tr><th style="width: 40%;">النسبة</th><td><span class="num">{{ $p['totals']['percentage'] ?? '' }}%</span></td></tr></table></td>
        <td><table class="pf-box"><tr><th style="width: 40%;">التقدير</th><td>{{ $p['totals']['band'] ?? '' }}</td></tr></table></td>
    </tr>
</table>

<p class="pf-note">استُخرجت هذه الاستمارة من البيانات المسجلة في منظومة المعهد والمعتمدة بسجلاته، وتعد وثيقة رسمية تستخدم فيما يخوله القانون، وسُجلت تحت رقم: <b class="num">{{ $p['doc']['serial'] }}</b>.</p>

<table class="pf-sign">
    <tr>
        @foreach ($p['signatories'] as $signatory)
            <td data-signature="{{ $signatory['slot_key'] }}">
                <div>.................</div>
                @if ($signatory['show_name'])<div class="name">{{ $signatory['name'] }}</div>@endif
                @if ($signatory['show_title'])<div class="who">{{ $signatory['title'] }}</div>@endif
            </td>
        @endforeach
    </tr>
</table>

<table class="pf-foot">
    <tr>
        <td><b>الرقم التسلسلي:</b> <span class="num">{{ $p['doc']['serial'] }}</span></td>
        <td class="center">{{ ($p['footer']['text'] ?? '') !== '' ? $p['footer']['text'] : 'تنبيه: أي كشط أو تعديل في بيانات هذه الاستمارة يلغيها.' }}</td>
        <td style="text-align: left;"><b>تاريخ الإصدار:</b> <span class="num">{{ $p['doc']['issued_hijri'] }}</span> هـ / <span class="num">{{ $p['doc']['issued_gregorian'] }}</span> م</td>
    </tr>
</table>
@endsection
