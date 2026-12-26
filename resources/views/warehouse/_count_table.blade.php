<table class="{{ $class ?? '' }}">
    <thead><tr><th>م</th><th>الصنف</th><th>الباركود</th><th>الوحدة</th><th class="num">الرصيد</th><th class="num">المعدود</th><th class="num">الفرق</th><th>سبب الفرق</th></tr></thead>
    <tbody>
        @forelse ($count->lines->sortBy(fn ($l) => [$l->item->category, $l->item->name]) as $line)
            @php($difference = $line->expected === null ? null : $line->counted - $line->expected)
            <tr>
                <td class="num">{{ $loop->iteration }}</td><td>{{ $line->item->name }}</td><td class="num">{{ $line->item->item_code }}</td><td>{{ $line->item->unit }}</td>
                <td class="num">{{ $line->expected ?? '-' }}</td><td class="num">{{ $line->counted }}</td><td class="num">{{ $difference === null ? '-' : ($difference > 0 ? '+' : '') . $difference }}</td><td>{{ $line->reason }}</td>
            </tr>
        @empty
            <tr><td colspan="8">لم يُعدّ أي صنف.</td></tr>
        @endforelse
    </tbody>
</table>
