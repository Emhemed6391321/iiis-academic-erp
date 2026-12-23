{{-- Term marks of a branch level (S1, P1, or P1 and P2), A3 landscape: students by name, under each subject the coursework, the exam and
     the total. Prints values only: every cell and span comes from OperationalSheetService::termMarks. --}}
@extends('documents._sheet_layout')
@section('context')
<style>
    @page { size: A3 landscape; margin: 9mm 8mm 11mm; }
    .marks { table-layout: fixed; }
    .marks td, .marks th { font-size: 8pt; padding: 1.5px 0; line-height: 1.45; text-align: center; }
    .marks thead th { font-size: 7.5pt; line-height: 1.3; border-color: #7dd3fc; }
    .marks thead tr + tr th { background: #e0f2fe; color: #0c4a6e; font-size: 7pt; border-color: #bae6fd; }
    .marks td.name { text-align: right; padding: 1.5px 5px; font-weight: 600; }
    .marks .edge { border-right: 1.4px solid #0284c7; }
    .marks td.tot { font-weight: 700; background: #e0f2fe !important; }
    .marks td.follow { color: #b91c1c; }
    .marks td.grand { font-weight: 800; font-size: 9pt; color: #075985; }
    .marks tr.sum td { background: #f0f9ff; font-weight: 700; }
    .marks tbody { page-break-inside: avoid; }
    .marks tbody tr:nth-child(even) td { background: transparent; }
    .marks tbody:nth-of-type(even) td { background: #f8fcff; }
</style>
<table class="ctx">
    <tr>
        <td>السنة الدراسية: <strong>{{ $p['context']['level'] }}</strong></td>
        <td>العام الدراسي: <strong>{{ $p['context']['year'] }}</strong></td>
        <td>الفرع: <strong>{{ $p['context']['branch'] }}</strong></td>
        <td>عدد الطلبة: <strong>{{ $p['total'] }}</strong></td>
    </tr>
</table>
@endsection
@section('body')
<table class="grid marks">
    <colgroup>
        <col style="width: 8mm;"><col style="width: 48mm;"><col style="width: 16mm;">
        @if ($p['split'])<col style="width: 13mm;">@endif
        @foreach ($p['heads'] as $head)<col><col><col>@endforeach
        <col style="width: 14mm;"><col style="width: 11mm;"><col style="width: 23mm;">
    </colgroup>
    <thead>
        <tr>
            <th rowspan="2">م</th>
            <th rowspan="2">اسم الطالب</th>
            <th rowspan="2">رقم القيد</th>
            @if ($p['split'])<th rowspan="2">الفترة</th>@endif
            @foreach ($p['heads'] as $head)
                <th colspan="3" class="edge">{{ $head['name'] }}@if ($head['max'] !== '') <span class="num">({{ $head['max'] }})</span>@endif</th>
            @endforeach
            <th rowspan="2" class="edge">المجموع</th>
            <th rowspan="2">النسبة</th>
            <th rowspan="2">التقدير</th>
        </tr>
        <tr>
            @foreach ($p['heads'] as $head)
                <th class="edge">أعمال</th><th>امتحان</th><th>مجموع</th>
            @endforeach
        </tr>
    </thead>
    @forelse ($p['rows'] as $row)
        <tbody>
        @foreach ($row['lines'] as $line)
            <tr class="{{ $line['class'] }}" @if ($loop->first) data-row="student" @endif>
                @if ($loop->first)
                    <td rowspan="{{ $row['line_count'] }}">{{ $row['index'] }}</td>
                    <td rowspan="{{ $row['line_count'] }}" class="name">{{ $row['name'] }}</td>
                    <td rowspan="{{ $row['line_count'] }}" class="num">{{ $row['number'] }}</td>
                @endif
                @if ($p['split'])<td>{{ $line['label'] }}</td>@endif
                @foreach ($line['cells'] as $cell)
                    <td class="num {{ $cell['class'] }}">{{ $cell['value'] }}</td>
                @endforeach
                <td class="num grand edge">{{ $line['mark'] }}</td>
                <td class="num">{{ $line['percentage'] }}</td>
                <td>{{ $line['grade'] }}</td>
            </tr>
        @endforeach
        </tbody>
    @empty
        <tbody><tr><td colspan="{{ $p['columns'] }}">لا يوجد طلبة مقيدون لهذه المرحلة.</td></tr></tbody>
    @endforelse
</table>
<p class="muted" style="margin: 6px 0 0;">@if (($p['intisab'] ?? 0) > 0)طلبة الانتساب ({{ $p['intisab'] }}) لا تظهر أسماؤهم لأن لهم امتحان نهاية العام فقط. @endif تظهر الدرجات المعتمدة فقط، و«—» تعني أن كشف المقرر لم يُعتمد بعد. «غ»: غائب، «غ ع»: غائب بعذر. المجموع الأحمر: يحتاج إلى متابعة.</p>
@endsection
