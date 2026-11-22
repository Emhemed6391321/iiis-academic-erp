@extends('documents._sheet_layout')
@section('context')
<table class="ctx">
    <tr>
        <td>المرحلة الدراسية: <strong>{{ $p['context']['level'] }}</strong></td>
        <td>العام الدراسي: <strong>{{ $p['context']['year'] }}</strong></td>
        <td>{{ $p['context']['branch'] ? 'الفرع: ' . $p['context']['branch'] : $p['context']['scope'] }}</td>
    </tr>
</table>
@endsection
@section('body')
<table class="grid" style="margin-top: 8px;">
    <thead><tr><th style="width: 40px;">م</th><th>رقم الجلوس</th><th>الرقم السري</th></tr></thead>
    <tbody>
        @forelse ($p['rows'] as $row)
            <tr><td class="num">{{ $row['index'] }}</td><td class="num">{{ $row['seat_number'] }}</td><td class="num">{{ $row['secret_number'] }}</td></tr>
        @empty
            <tr><td colspan="3" class="center">لا توجد أرقام جلوس مركزية لهذا العام.</td></tr>
        @endforelse
    </tbody>
</table>
@endsection
