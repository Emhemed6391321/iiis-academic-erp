<table class="{{ $class }}">
    <thead><tr>@foreach ($columns as $column)<th style="white-space: normal">{{ $column }}</th>@endforeach</tr></thead>
    <tbody>
        @forelse ($rows as $row)
            <tr>@foreach ($row as $cell)<td @class(['num' => is_int($cell)])>{{ $cell }}</td>@endforeach</tr>
        @empty
            <tr><td class="center empty" colspan="{{ count($columns) }}">لا يوجد ما يُعرض.</td></tr>
        @endforelse
    </tbody>
</table>
