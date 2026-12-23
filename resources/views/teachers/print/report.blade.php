@extends('documents._print_layout')

@section('body')
@php
    // a date or a year range keeps its order inside Arabic text
    $ltr = fn ($text) => new \Illuminate\Support\HtmlString(preg_replace('/\d{4}-\d{2,4}(-\d{2})?/', '<span dir="ltr">$0</span>', e($text)));
@endphp
<table class="ctx">
    <tr><td><strong>الفرع:</strong> {{ $p['branch'] }}</td></tr>
    @if ($applied)
        <tr><td>
            @foreach ($applied as $label => $value)
                <strong>{{ $label }}:</strong> {{ $ltr($value) }}@if (! $loop->last) - @endif
            @endforeach
        </td></tr>
    @endif
    @if ($report['summary'])
        <tr><td>
            @foreach ($report['summary'] as $item)
                <strong>{{ $item['label'] }}:</strong> <span class="num">{{ $item['value'] }}</span>@if (! $loop->last) - @endif
            @endforeach
        </td></tr>
    @endif
</table>
<table class="grid">
    <thead>
        <tr>
            <th>م</th>
            @foreach ($report['columns'] as $column)
                <th>{{ $column['label'] }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        @forelse ($report['rows'] as $row)
            <tr>
                <td class="center">{{ $loop->iteration }}</td>
                @foreach ($report['columns'] as $column)
                    <td @class(['center' => $column['num']])>{{ $ltr($row[$column['key']] ?? '') }}</td>
                @endforeach
            </tr>
        @empty
            <tr><td class="center" colspan="{{ count($report['columns']) + 1 }}">لا توجد بيانات.</td></tr>
        @endforelse
    </tbody>
</table>
@foreach ($report['notes'] as $note)
    <p class="muted">{{ $ltr($note) }}</p>
@endforeach
@endsection
