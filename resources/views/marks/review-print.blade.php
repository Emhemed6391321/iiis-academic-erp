<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>كشف رصد الدرجات للمراجعة - {{ $print['sheet']['subject_name'] }}</title>
    <style>
        @page { size: A4 portrait; margin: 14mm 12mm; }
        * { box-sizing: border-box; }
        body { font-family: Cairo, Tahoma, Arial, sans-serif; color: #000; background: #fff; margin: 0; line-height: 1.5; font-size: 13px; }
        .sheet { max-width: 190mm; margin: 0 auto; padding: 8px; }
        .head { text-align: center; margin-bottom: 8px; }
        .head .l1 { font-size: 12px; }
        .head .l2 { font-size: 16px; font-weight: 700; }
        h1 { text-align: center; font-size: 18px; margin: 8px 0; border: 2px solid #000; padding: 4px; }
        .meta { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        .meta td { border: 1px solid #000; padding: 3px 8px; }
        .meta td.k { background: #eee; font-weight: 700; width: 16%; }
        .teacher { font-size: 14px; margin: 6px 0; }
        table.marks { width: 100%; border-collapse: collapse; }
        table.marks th, table.marks td { border: 1px solid #000; padding: 3px 6px; text-align: right; }
        table.marks th { background: #e5e5e5; }
        table.marks td.c { text-align: center; white-space: nowrap; }
        table.marks td.mark { text-align: center; font-weight: 700; font-size: 14px; }
        table.marks tr { page-break-inside: avoid; }
        thead { display: table-header-group; }
        .note { font-size: 11px; margin-top: 6px; }
        .signs { display: flex; justify-content: space-between; gap: 12px; margin-top: 26px; page-break-inside: avoid; }
        .sign { flex: 1; text-align: center; }
        .sign .line { border-bottom: 1px solid #000; height: 34px; margin: 4px 12px 2px; }
        .sign .t { font-weight: 700; }
        .sign .n { font-size: 12px; min-height: 18px; }
        .stamp { flex: 0 0 90px; height: 90px; border: 1px dashed #555; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 12px; color: #555; align-self: center; }
        .foot { margin-top: 14px; font-size: 11px; color: #333; display: flex; justify-content: space-between; }
        .toolbar { text-align: center; padding: 10px; background: #f1f5f9; border-bottom: 1px solid #cbd5e1; }
        .toolbar button { padding: 7px 18px; font-size: 14px; border-radius: 8px; border: 1px solid #14268d; background: #14268d; color: #fff; cursor: pointer; font-family: inherit; }
        @media print { .toolbar { display: none; } body { font-size: 12px; } }
    </style>
</head>
<body>
<div class="toolbar">
    <button type="button" onclick="window.print()">طباعة الكشف</button>
</div>
<div class="sheet">
    <div class="head">
        <div class="l1">{{ $print['institute']['supervising_body'] }} - {{ $print['institute']['department_body'] }}</div>
        <div class="l2">{{ $print['institute']['name'] }}</div>
    </div>
    <h1>كشف رصد الدرجات للمراجعة</h1>

    <table class="meta">
        <tr>
            <td class="k">المقرر</td><td>{{ $print['sheet']['subject_name'] }}</td>
            <td class="k">الدور</td><td>{{ $print['sheet']['round_label'] }}</td>
        </tr>
        <tr>
            <td class="k">فترة الرصد</td><td>{{ $print['sheet']['period_label'] }} ({{ $print['sheet']['component_label'] }})</td>
            <td class="k">العام الدراسي</td><td>{{ $print['sheet']['academic_year_name'] }}</td>
        </tr>
        <tr>
            <td class="k">الفرع</td><td>{{ $print['sheet']['branch_name'] }}</td>
            <td class="k">المرحلة</td><td>{{ $print['sheet']['level_name'] }}</td>
        </tr>
    </table>
    <div class="teacher"><b>اسم المدرس:</b> {{ $print['sheet']['teacher_name'] ?: '........................................' }}</div>

    <table class="marks">
        <thead>
            <tr>
                <th style="width:36px">م</th>
                <th>اسم الطالب</th>
                <th style="width:90px">الرقم الأكاديمي</th>
                <th style="width:70px">الدرجة</th>
                <th style="width:60px">الحد الأعلى</th>
                <th style="width:90px">ملاحظات</th>
            </tr>
        </thead>
        <tbody>
        @forelse ($print['students'] as $row)
            <tr>
                <td class="c">{{ $row['index'] }}</td>
                <td>{{ $row['name'] }}</td>
                <td class="c">{{ $row['academic_number'] }}</td>
                <td class="mark">{{ $row['mark'] }}</td>
                <td class="c">{{ $row['max_value'] ?? '-' }}</td>
                <td>{{ $row['note'] }}@if (! $row['is_required']) غير مطلوب @endif</td>
            </tr>
        @empty
            <tr><td colspan="6" class="c">لا يوجد طلاب في هذا الكشف.</td></tr>
        @endforelse
        </tbody>
    </table>
    <div class="note">عدد الطلبة: {{ $print['summary']['students'] }}. «غ» تعني غائب، و«غش» تعني حالة غش (تُحتسب صفراً). تُطبع الدرجات كما أُدخلت دون أي حساب.</div>

    <div class="signs">
        <div class="sign">
            <div class="t">{{ $print['signatures']['teacher']['label'] }}</div>
            <div class="n">{{ $print['signatures']['teacher']['name'] }}</div>
            <div class="line"></div>
        </div>
        <div class="sign">
            <div class="t">{{ $print['signatures']['department_head']['label'] }}</div>
            <div class="n">{{ $print['signatures']['department_head']['title'] }} {{ $print['signatures']['department_head']['name'] }}</div>
            <div class="line"></div>
        </div>
        <div class="sign">
            <div class="t">{{ $print['signatures']['branch_director']['label'] }}</div>
            <div class="n">{{ $print['signatures']['branch_director']['title'] }} {{ $print['signatures']['branch_director']['name'] }}</div>
            <div class="line"></div>
        </div>
        <div class="stamp">{{ $print['signatures']['stamp']['label'] }}</div>
    </div>

    <div class="foot">
        <span>حالة الكشف: {{ $print['sheet']['status_label'] }}</span>
        <span>طُبع بتاريخ {{ $print['printed_at'] }} بواسطة {{ $print['printed_by'] }}</span>
    </div>
</div>
</body>
</html>
