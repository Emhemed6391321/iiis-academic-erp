{{-- Term marks of a branch level (S1, P1, or P1 and P2): one row per student by name, the subject totals of the term report card.
     Prints values only: every cell, header and span comes from OperationalSheetService::termMarks. --}}
@extends('documents._sheet_layout')
@section('context')
<style>
    @page { size: A4 landscape; margin: 10mm 10mm; }
    .marks td, .marks th { font-size: 8.5pt; padding: 1px 3px; }
    .marks .follow { color: #9a3412; font-weight: 700; }
</style>
<table class="ctx">
    <tr>
        <td>المرحلة الدراسية: <strong>{{ $p['context']['level'] }}</strong></td>
        <td>العام الدراسي: <strong>{{ $p['context']['year'] }}</strong></td>
        <td>الفرع: {{ $p['context']['branch'] }}</td>
    </tr>
</table>
@endsection
@section('body')
<table class="grid marks" style="margin-top: 8px;">
    <thead>
        <tr>
            <th rowspan="{{ $p['head_rows'] }}" style="width: 28px;">م</th>
            <th rowspan="{{ $p['head_rows'] }}">اسم الطالب</th>
            <th rowspan="{{ $p['head_rows'] }}">رقم القيد</th>
            @foreach ($p['heads'] as $head)
                <th colspan="{{ $head['span'] }}">{{ $head['name'] }} <span class="num">{{ $head['max'] }}</span></th>
            @endforeach
            <th rowspan="{{ $p['head_rows'] }}">المجموع</th>
            <th rowspan="{{ $p['head_rows'] }}">النسبة</th>
            @if ($p['year_end'] ?? false)
                <th rowspan="{{ $p['head_rows'] }}">التقدير</th>
                <th rowspan="{{ $p['head_rows'] }}">النتيجة</th>
            @endif
        </tr>
        @if ($p['sub_heads'])
            <tr>
                @foreach ($p['sub_heads'] as $head)
                    <th>{{ $head['label'] }} <span class="num">{{ $head['max'] }}</span></th>
                @endforeach
            </tr>
        @endif
    </thead>
    <tbody>
        @forelse ($p['rows'] as $row)
            <tr data-row="student">
                <td class="num">{{ $row['index'] }}</td>
                <td>{{ $row['name'] }}</td>
                <td class="num">{{ $row['number'] }}</td>
                @foreach ($row['cells'] as $cell)
                    <td class="num {{ $cell['follow_up'] ? 'follow' : '' }}">{{ $cell['value'] }}</td>
                @endforeach
                <td class="num"><b>{{ $row['mark'] }}</b></td>
                <td class="num">{{ $row['percentage'] }}</td>
                @if ($p['year_end'] ?? false)
                    <td>{{ $row['grade'] }}</td>
                    <td>{{ $row['result'] }}</td>
                @endif
            </tr>
        @empty
            <tr><td colspan="{{ $p['columns'] }}" class="center">لا يوجد طلبة مقيدون لهذه المرحلة.</td></tr>
        @endforelse
    </tbody>
</table>
@if ($p['year_end'] ?? false)
<p style="margin-top: 6px;">عدد الطلبة: {{ $p['total'] }}. نتيجة الدور الأول كما اعتُمدت مركزياً، و«—» تعني أن نتيجة الطالب لم تُعتمد بعد.</p>
@else
<p style="margin-top: 6px;">عدد الطلبة: {{ $p['total'] }}. تظهر الدرجات المعتمدة فقط، و«—» تعني أن كشف المقرر لم يُعتمد بعد. الدرجة باللون البرتقالي: يحتاج إلى متابعة.</p>
@endif
@endsection
