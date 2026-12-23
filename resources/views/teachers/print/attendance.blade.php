@extends('documents._print_layout')

@section('body')
<style>
    .month td, .month th { padding: 1px 2px; font-size: 7.5pt; }
</style>
<table class="ctx"><tr><td><strong>الفرع:</strong> {{ $p['branch'] }}</td><td><strong>الشهر:</strong> <span dir="ltr">{{ $p['month'] }}</span></td><td><strong>أيام الدراسة:</strong> {{ count($p['days']) }}</td></tr></table>
<table class="grid month">
    <thead>
        <tr>
            <th>م</th><th>المعلم</th>
            @foreach ($p['days'] as $day)
                <th>{{ (int) substr($day['date'], 8) }}</th>
            @endforeach
            @foreach (config('teachers.attendance_statuses') as $code => $label)
                <th title="{{ $label }}">{{ $p['marks'][$code] }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        @forelse ($p['rows'] as $row)
            <tr>
                <td class="center">{{ $loop->iteration }}</td>
                <td>{{ $row['teacher']['full_name'] }}</td>
                @foreach ($p['days'] as $day)
                    <td class="center">{{ $p['marks'][((array) $row['marks'])[$day['date']] ?? ''] ?? '' }}</td>
                @endforeach
                @foreach (array_keys(config('teachers.attendance_statuses')) as $code)
                    <td class="num">{{ $row['totals'][$code] }}</td>
                @endforeach
            </tr>
        @empty
            <tr><td class="center" colspan="{{ count($p['days']) + 8 }}">لا يوجد معلمون في الفرع في هذا الشهر.</td></tr>
        @endforelse
    </tbody>
</table>
<div class="muted" style="margin-top: 4px;">
    @foreach (config('teachers.attendance_statuses') as $code => $label)
        {{ $p['marks'][$code] }} = {{ $label }}@unless ($loop->last)، @endunless
    @endforeach
</div>
@endsection
