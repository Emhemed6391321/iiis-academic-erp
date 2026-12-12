@extends('documents._sheet_layout')
@section('context')
<table class="ctx">
    <tr>
        <td>المرحلة الدراسية: <strong>{{ $p['context']['level'] }}</strong></td>
        <td>العام الدراسي: <strong>{{ $p['context']['year'] }}</strong></td>
        <td>الفرع: {{ $p['context']['branch'] }}</td>
    </tr>
</table>
@endsection
@section('body')
<table class="grid" style="margin-top: 8px;">
    <thead><tr><th style="width: 40px;">م</th><th>اسم الطالب</th><th>الرقم الأكاديمي</th><th>صفة القيد</th><th>ملاحظات</th></tr></thead>
    <tbody>
        @forelse ($p['rows'] as $row)
            <tr><td class="num">{{ $row['index'] }}</td><td>{{ $row['name'] }}</td><td class="num">{{ $row['academic_number'] }}</td><td class="center">{{ $row['enrollment_type'] }}</td><td></td></tr>
        @empty
            <tr><td colspan="5" class="center">لا يوجد طلبة مقيدون لهذه المرحلة.</td></tr>
        @endforelse
    </tbody>
</table>
<p style="margin-top: 6px;">عدد الطلبة: {{ $p['total'] }}</p>
@endsection
