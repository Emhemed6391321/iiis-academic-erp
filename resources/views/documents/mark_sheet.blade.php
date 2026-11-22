@extends('documents._sheet_layout')
@section('context')
<table class="ctx">
    <tr>
        <td>المادة: <strong>{{ $p['context']['subject'] }}</strong></td>
        <td>المرحلة الدراسية: <strong>{{ $p['context']['level'] }}</strong></td>
        <td>العام الدراسي: <strong>{{ $p['context']['year'] }}</strong></td>
    </tr>
    <tr>
        <td>الفرع: {{ $p['context']['branch'] }}</td>
        <td>الفترة: {{ $p['context']['period'] }} - {{ $p['context']['component'] }}</td>
        <td>{{ $p['context']['round'] }} - حالة الكشف: {{ $p['context']['status'] }}</td>
    </tr>
    <tr><td colspan="3">مدرس المادة: {{ $p['context']['teacher'] }}</td></tr>
</table>
@endsection
@section('body')
<table class="grid" style="margin-top: 8px;">
    <thead><tr><th style="width: 40px;">م</th><th>اسم الطالب</th><th>الرقم الأكاديمي</th><th>رقم الجلوس</th><th>الدرجة</th><th>ملاحظات</th></tr></thead>
    <tbody>
        @forelse ($p['rows'] as $row)
            <tr><td class="num">{{ $row['index'] }}</td><td>{{ $row['name'] }}</td><td class="num">{{ $row['academic_number'] }}</td><td class="num">{{ $row['seat_number'] }}</td><td class="num">{{ $row['mark'] }}</td><td>{{ $row['note'] }}</td></tr>
        @empty
            <tr><td colspan="6" class="center">لا يوجد طلبة في هذا الكشف.</td></tr>
        @endforelse
    </tbody>
</table>
@endsection
