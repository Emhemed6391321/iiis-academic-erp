{{-- Books with a quantity box each, by study year. $books, $balances. --}}
<div class="wrap">
    <table>
        <thead><tr><th>الكتاب</th><th>المقرر</th><th class="num">رصيد المخزن المركزي</th><th>العدد</th></tr></thead>
        @foreach ($books->groupBy(fn ($b) => $b->subject->studyYear->name) as $levelName => $group)
            <tbody>
                <tr><th colspan="4" scope="rowgroup">{{ $levelName }}</th></tr>
                @foreach ($group as $book)
                    <tr>
                        <td>{{ $book->title }}</td>
                        <td>{{ $book->subject->default_name }}</td>
                        <td class="num">{{ $balances[$book->id][0] ?? 0 }}</td>
                        <td><input type="number" min="0" step="1" inputmode="numeric" class="qty" name="qty[{{ $book->id }}]" value="{{ old('qty.' . $book->id) }}" aria-label="عدد {{ $book->title }} - {{ $levelName }}"></td>
                    </tr>
                @endforeach
            </tbody>
        @endforeach
    </table>
</div>
@push('head')
<style>input[type=number].qty { width: 110px; }</style>
@endpush
