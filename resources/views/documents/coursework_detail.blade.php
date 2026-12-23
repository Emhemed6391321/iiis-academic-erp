@extends('documents._sheet_layout')
@section('context')
<table class="ctx">
    <tr>
        <td>المقرر: <strong>{{ $p['context']['subject'] }}</strong></td>
        <td>السنة الدراسية: <strong>{{ $p['context']['level'] }}</strong></td>
        <td>العام الدراسي: <strong>{{ $p['context']['year'] }}</strong></td>
    </tr>
    <tr>
        <td>الفرع: {{ $p['context']['branch'] }}</td>
        <td>{{ $p['context']['period'] }}</td>
        <td>مدرس المقرر: {{ $p['context']['teacher'] }}</td>
    </tr>
</table>
<p style="margin-top: 6px;">يملأ المدرس هذا الكشف، ثم يُرصد {{ $p['context']['work_label'] }} وحده في المنظومة.</p>
@endsection
@section('body')
<table class="grid" style="margin-top: 8px;">
    <thead><tr><th style="width: 40px;">م</th><th>اسم الطالب</th><th>رقم القيد</th><th style="width: 95px;">الأنشطة اليومية<br>{{ $p['context']['part_max'] }}</th><th style="width: 95px;">الاختبارات التحريرية<br>{{ $p['context']['part_max'] }}</th><th style="width: 95px;">{{ $p['context']['work_label'] }}<br>{{ $p['context']['work_max'] }}</th></tr></thead>
    <tbody>
        @forelse ($p['rows'] as $row)
            <tr><td class="num">{{ $row['index'] }}</td><td>{{ $row['name'] }}</td><td class="num">{{ $row['academic_number'] }}</td><td></td><td></td><td></td></tr>
        @empty
            <tr><td colspan="6" class="center">لا يوجد طلبة في هذا الكشف.</td></tr>
        @endforelse
    </tbody>
</table>
@endsection
