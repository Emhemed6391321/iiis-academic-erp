@extends('documents._sheet_layout')
@section('context')
<table class="ctx">
    <tr>
        <td>السنة الدراسية: <strong>{{ $p['context']['level'] }}</strong></td>
        <td>العام الدراسي: <strong>{{ $p['context']['year'] }}</strong></td>
        <td>عدد الطلبة: <strong>{{ $p['context']['total'] }}</strong></td>
        <td>{{ $p['context']['branch'] ? 'الفرع: ' . $p['context']['branch'] : $p['context']['scope'] }}</td>
    </tr>
</table>
@endsection
@section('body')
<style>
    .secret td { padding: 3px 6px; font-size: 11pt; }
    .secret td.code { font-weight: 700; color: #075985; letter-spacing: 1px; }
    .secret td.gap, .secret th.gap { background: #ffffff !important; border-top-color: transparent !important; border-bottom-color: transparent !important; width: 5mm; padding: 0; }
</style>
<p class="center" style="margin: 0 0 4px; font-weight: 700; color: #b91c1c;">سري: للجنة الامتحانات المركزية فقط</p>
<table class="grid secret">
    <thead><tr><th style="width: 11mm;">م</th><th>رقم الجلوس</th><th>الرقم السري</th><th class="gap"></th><th style="width: 11mm;">م</th><th>رقم الجلوس</th><th>الرقم السري</th></tr></thead>
    <tbody>
        @forelse (array_chunk($p['rows'], 2) as $pair)
            <tr>
                @foreach ($pair as $row)
                    <td class="num">{{ $row['index'] }}</td><td class="num">{{ $row['seat_number'] }}</td><td class="num code">{{ $row['secret_number'] ?? '—' }}</td>
                    @if ($loop->first)<td class="gap"></td>@endif
                @endforeach
                @if (count($pair) === 1)<td></td><td></td><td></td>@endif
            </tr>
        @empty
            <tr><td colspan="7" class="center">لا توجد أرقام جلوس مركزية لهذا العام.</td></tr>
        @endforelse
    </tbody>
</table>
@endsection
