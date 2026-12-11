{{-- Public verification page of an archived official document (feature 006 US2). Whitelisted fields only; no external assets.
     A VALID term report card also shows the whole card ($card, from VerificationService::reportCard); no other document shows marks. --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>التحقق من وثيقة رسمية — {{ $instituteName }}</title>
<style>
    * { box-sizing: border-box; }
    body { font-family: 'Segoe UI', Tahoma, 'Noto Naskh Arabic', sans-serif; background: #eef1f6; color: #1f2937; margin: 0; padding: 20px 12px 32px; line-height: 1.6; }
    .wrap { max-width: 760px; margin: 0 auto; }
    .card { background: #fff; border: 1px solid #d9dfeb; border-radius: 16px; overflow: hidden; box-shadow: 0 6px 18px rgba(15, 23, 42, .06); }
    .card + .card { margin-top: 14px; }
    .top { background: #1e3a5f; color: #fff; padding: 16px 18px; border-bottom: 3px solid #b08d57; }
    .top table { width: 100%; border-collapse: collapse; }
    .top td { vertical-align: middle; padding: 0; }
    .top img { width: 52px; height: 52px; background: #fff; border-radius: 50%; padding: 3px; display: block; }
    .top .inst { font-size: 17px; font-weight: 800; }
    .top .sub { font-size: 12.5px; color: #e6d6b8; margin-top: 2px; }
    .body { padding: 18px; }
    .status { border-radius: 12px; padding: 14px 16px; font-weight: 800; font-size: 16px; }
    .status small { display: block; font-weight: 600; font-size: 13px; margin-top: 4px; }
    .ok { background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0; }
    .bad { background: #fff1f2; color: #9f1239; border: 1px solid #fecdd3; }
    .wait { background: #fffbeb; color: #92400e; border: 1px solid #fde68a; }
    .facts { width: 100%; border-collapse: collapse; margin-top: 14px; }
    .facts th, .facts td { text-align: right; padding: 9px 6px; border-top: 1px solid #edf0f5; font-size: 14px; vertical-align: top; }
    .facts th { width: 36%; color: #8a6d3b; font-weight: 700; }
    .num { direction: ltr; unicode-bidi: isolate; }
    h2 { margin: 0 0 4px; font-size: 19px; color: #1e3a5f; }
    .meta { color: #64748b; font-size: 13px; }
    .scroll { overflow-x: auto; margin-top: 14px; border: 1px solid #e3d7bf; border-radius: 12px; }
    .marks { width: 100%; border-collapse: collapse; min-width: 520px; }
    .marks th, .marks td { padding: 9px 8px; font-size: 14px; border-top: 1px solid #efe6d4; text-align: center; white-space: nowrap; }
    .marks thead th { background: #1e3a5f; color: #f5e9d3; font-weight: 700; border-top: none; }
    .marks td.subj { text-align: right; white-space: normal; }
    .marks tbody tr:nth-child(even) td { background: #fbf8f2; }
    .marks .tot { font-weight: 800; }
    .marks .follow { color: #9a3412; font-weight: 800; }
    .marks tfoot td { background: #f7f1e6; color: #1e3a5f; font-weight: 800; border-top: 2px solid #c9b48a; }
    .sum { width: 100%; border-collapse: separate; border-spacing: 8px 0; margin: 14px -8px 0; width: calc(100% + 16px); }
    .sum td { background: #f7f1e6; border: 1px solid #e3d7bf; border-radius: 12px; text-align: center; padding: 10px 4px; }
    .sum b { display: block; font-size: 22px; color: #1e3a5f; }
    .sum span { font-size: 12.5px; color: #6b7280; }
    .note { color: #6b7280; font-size: 13px; margin: 12px 0 0; }
    /* a phone: every subject becomes a small block (name on top, the marks beside their labels) */
    @media (max-width: 600px) {
        body { padding: 12px 8px 24px; }
        .scroll { border: none; overflow: visible; }
        .marks { min-width: 0; }
        .marks thead { display: none; }
        .marks, .marks tbody, .marks tr { display: block; width: 100%; }
        .marks tr { border: 1px solid #e3d7bf; border-radius: 12px; padding: 8px 10px; margin-bottom: 8px; background: #fff; }
        .marks tbody tr:nth-child(even) td { background: transparent; }
        .marks td { display: inline-block; border: none; padding: 3px 0; margin-left: 12px; font-size: 13.5px; }
        .marks td.subj { display: block; font-weight: 800; color: #1e3a5f; font-size: 15px; margin: 0 0 2px; }
        .marks td[data-label]::before { content: attr(data-label) ": "; color: #8a6d3b; font-weight: 600; }
        .sum b { font-size: 19px; }
        .facts th { width: 40%; }
    }
    .foot { text-align: center; color: #94a3b8; font-size: 12px; margin-top: 16px; }
</style>
</head>
<body>
<div class="wrap">
<div class="card" data-verify-status="{{ $found['status'] }}">
    <div class="top">
        <table><tr>
            <td style="width: 64px;">@include('documents._logo')</td>
            <td>
                <div class="inst">{{ $instituteName }}</div>
                <div class="sub">التحقق من وثيقة رسمية</div>
            </td>
        </tr></table>
    </div>
    <div class="body">
        @if ($found['status'] === 'VALID')
            <div class="status ok">وثيقة صحيحة وسارية<small>هذه الوثيقة مطابقة للنسخة المحفوظة في سجل المعهد.</small></div>
        @elseif ($found['status'] === 'PENDING_CENTRAL')
            <div class="status wait">بانتظار الاعتماد المركزي<small>هذه الوثيقة صادرة لكنها لم تعتمد مركزياً بعد، فلا تعد سارية.</small></div>
        @elseif ($found['status'] === 'REVOKED')
            <div class="status bad">وثيقة ملغاة<small>لا يُعتمد على هذه الوثيقة.</small></div>
        @elseif ($found['status'] === 'REISSUED')
            <div class="status bad">وثيقة مستبدلة بإصدار أحدث<small>اطلب النسخة الأحدث من المعهد.</small></div>
        @else
            <div class="status bad">تحذير: الوثيقة لا تطابق السجل الرسمي<small>لا تعتمد هذه الوثيقة، وراجع إدارة المعهد.</small></div>
        @endif

        @if ($found['document'])
            <table class="facts">
                <tr><th>نوع الوثيقة</th><td>{{ $found['document']['type'] }}</td></tr>
                <tr><th>الرقم التسلسلي</th><td><span class="num">{{ $found['document']['serial'] }}</span></td></tr>
                <tr><th>اسم الطالب</th><td>{{ $found['document']['student_name'] }}</td></tr>
                @if ($found['document']['result'] !== '')
                    <tr><th>النتيجة</th><td>{{ $found['document']['result'] }}</td></tr>
                @endif
                <tr><th>العام الدراسي</th><td>{{ $found['document']['academic_year'] }}</td></tr>
                <tr><th>الجهة المصدرة</th><td>{{ $found['document']['issuer'] }}</td></tr>
                <tr><th>تاريخ الإصدار</th><td><span class="num">{{ $found['document']['issued_on'] }}</span></td></tr>
                @if ($found['document']['revoked_on'])
                    <tr><th>تاريخ الإلغاء</th><td><span class="num">{{ $found['document']['revoked_on'] }}</span></td></tr>
                @endif
            </table>
        @endif
    </div>
</div>

@if (! empty($card))
<div class="card" data-verify-card>
    <div class="body">
        <h2>{{ $card['title'] }}</h2>
        <div class="meta">{{ $card['level'] }}@if ($card['section'] !== '') · {{ $card['section'] }}@endif · {{ $card['year'] }}</div>

        <table class="sum"><tr>
            <td><b class="num">{{ $card['totals']['mark'] }}</b><span>المجموع</span></td>
            <td><b class="num">{{ $card['totals']['max'] }}</b><span>الدرجة العظمى</span></td>
            <td><b class="num">{{ $card['totals']['percentage'] }}%</b><span>النسبة</span></td>
        </tr></table>

        <div class="scroll">
            <table class="marks">
                <thead>
                    <tr>
                        <th style="text-align: right;">المقرر</th><th>الدرجة العظمى</th>
                        @if ($card['show']['coursework'])<th>{{ $card['labels']['coursework'] }}</th>@endif
                        @if ($card['show']['exam'])<th>{{ $card['labels']['exam'] }}</th>@endif
                        @if ($card['show']['total'])<th>المجموع</th>@endif
                        <th>التقدير</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($card['rows'] as $row)
                        <tr data-verify-row>
                            <td class="subj">{{ $row['subject'] }}</td><td data-label="العظمى"><span class="num">{{ $row['max'] }}</span></td>
                            @if ($card['show']['coursework'])<td data-label="{{ $card['labels']['coursework'] }}"><span class="num">{{ $row['coursework'] }}</span></td>@endif
                            @if ($card['show']['exam'])<td data-label="{{ $card['labels']['exam'] }}"><span class="num">{{ $row['exam'] }}</span></td>@endif
                            @if ($card['show']['total'])<td class="tot" data-label="المجموع"><span class="num">{{ $row['total'] }}</span></td>@endif
                            <td data-label="التقدير">@if ($row['follow_up'])<span class="follow">{{ $row['grade'] }}</span>@else{{ $row['grade'] }}@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($card['note'] !== '')
            <p class="note">{{ $card['note'] }}</p>
        @endif
    </div>
</div>
@endif

<div class="foot">صفحة التحقق الرسمية — لا تحتاج إلى تسجيل دخول.</div>
</div>
</body>
</html>
