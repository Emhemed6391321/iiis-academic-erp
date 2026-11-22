@extends('documents._sheet_layout')
@section('context')
<table class="ctx">
    <tr>
        <td>المرحلة الدراسية: <strong>{{ $p['context']['level'] }}</strong></td>
        <td>العام الدراسي: <strong>{{ $p['context']['year'] }}</strong></td>
        <td>{{ $p['context']['branch'] ? 'الفرع: ' . $p['context']['branch'] : $p['context']['scope'] }}</td>
    </tr>
</table>
@if (($p['excluded'] ?? 0) > 0)
    <p style="margin-top: 6px;">استُثني {{ $p['excluded'] }} طالب (موقوف أو محروم بالغياب).</p>
@endif
@endsection
@section('body')
<table class="grid" style="margin-top: 8px;">
    <thead><tr><th style="width: 40px;">م</th><th>رقم الجلوس</th><th>اسم الطالب</th><th>الرقم الأكاديمي</th><th>صفة القيد</th></tr></thead>
    <tbody>
        @forelse ($p['rows'] as $row)
            <tr><td class="num">{{ $row['index'] }}</td><td class="num">{{ $row['seat_number'] }}</td><td>{{ $row['name'] }}</td><td class="num">{{ $row['academic_number'] }}</td><td class="center">{{ $row['enrollment_type'] }}</td></tr>
        @empty
            <tr><td colspan="5" class="center">لا يوجد مرشحون لهذه المرحلة.</td></tr>
        @endforelse
    </tbody>
</table>
@if (($p['excluded'] ?? 0) > 0)
    <p style="margin-top: 6px;">استُثني {{ $p['excluded'] }} طالب (موقوف أو محروم بالغياب).</p>
@endif
@endsection
