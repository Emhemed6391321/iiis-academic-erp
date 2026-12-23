@extends('documents._sheet_layout')
@section('context')
<table class="ctx">
    <tr>
        <td>المادة: <strong>{{ $p['context']['subject'] }}</strong></td>
        <td>السنة الدراسية: <strong>{{ $p['context']['level'] }}</strong></td>
        <td>العام الدراسي: <strong>{{ $p['context']['year'] }}</strong></td>
    </tr>
    <tr>
        <td>الفرع: {{ $p['context']['branch'] }}</td>
        <td>{{ $p['context']['period'] }}</td>
        <td>{{ $p['context']['round'] === $p['context']['period'] ? '' : $p['context']['round'] }}</td>
    </tr>
    <tr><td colspan="3">تاريخ الامتحان: ............................ &nbsp; القاعة: ....................</td></tr>
</table>
@endsection
@section('body')
<table class="grid" style="margin-top: 8px;">
    <thead><tr><th style="width: 40px;">م</th><th>رقم الجلوس</th><th>اسم الطالب</th><th>رقم القيد</th><th style="width: 120px;">توقيع الطالب</th><th style="width: 90px;">ملاحظات</th></tr></thead>
    <tbody>
        @forelse ($p['rows'] as $row)
            <tr><td class="num">{{ $row['index'] }}</td><td class="num">{{ $row['seat_number'] }}</td><td>{{ $row['name'] }}</td><td class="num">{{ $row['academic_number'] }}</td><td></td><td></td></tr>
        @empty
            <tr><td colspan="6" class="center">لا يوجد طلبة في هذا الكشف.</td></tr>
        @endforelse
    </tbody>
</table>
<p style="margin-top: 6px;">عدد الطلبة: {{ $p['total'] }} &nbsp; الحاضرون: ........ &nbsp; الغائبون: ........</p>
@endsection
