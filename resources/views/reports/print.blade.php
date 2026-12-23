{{-- 008 US8: printable / PDF source of a report. Tables only (no flex / grid) so mPDF renders it. --}}
@extends('documents._print_layout')

@section('body')
<style>.grid td, .grid th { font-size: {{ count($header) > 12 ? '7.5pt' : '9pt' }}; } .grid tfoot td { background: #e0f2fe; color: #075985; font-weight: 700; }</style>
<table class="ctx">
    @foreach ($meta as $line)
        <tr><td>{{ $line }}</td></tr>
    @endforeach
</table>
<table class="grid">
    <thead><tr>@foreach ($header as $h)<th>{{ $h }}</th>@endforeach</tr></thead>
    <tbody>
        @forelse ($rows as $row)
            <tr>@foreach ($row as $cell)<td @class(['num' => preg_match('/^[\d\s.,%:\/+-]+$/', (string) $cell)])>{{ $cell }}</td>@endforeach</tr>
        @empty
            <tr><td colspan="{{ max(1, count($header)) }}" class="center">لا توجد بيانات مطابقة للمرشحات.</td></tr>
        @endforelse
    </tbody>
    @if ($totals)
        <tfoot style="display: table-row-group;">{{-- once, under the last row, not at the foot of every page --}}
            <tr>@foreach ($totals as $cell)<td @class(['num' => preg_match('/^[\d\s.,%:\/+-]+$/', (string) $cell)])>{{ $cell }}</td>@endforeach</tr>
        </tfoot>
    @endif
</table>
@foreach ($notes as $n)
    <p class="muted" style="margin: 4px 0 0;">{{ $n }}</p>
@endforeach
@endsection
