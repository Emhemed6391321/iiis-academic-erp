@extends('teachers._layout', ['active' => 'count', 'nav' => 'books._nav'])
@section('title', 'جرد ' . ($branch ? 'مخزن ' . $branch->name : 'المخزن المركزي'))

@section('content')
    @include('books._messages')
    @if ($branches->count() > 1)
        <form class="card filters" method="get">
            <label>المخزن
                <select name="branch_id" onchange="this.form.submit()">
                    @if ($central)<option value="">المخزن المركزي</option>@endif
                    @foreach ($branches as $item)<option value="{{ $item->id }}" @selected($item->id === $branch?->id)>{{ $item->name }}</option>@endforeach
                </select>
            </label>
            <noscript><button class="btn">عرض</button></noscript>
        </form>
    @endif
    <p class="small">عُدّ الكتب واكتب العدد الموجود. إذا اختلف عن الرصيد فاكتب السبب، فيُعدّل الرصيد ويُسجل الفرق. اترك ما لم تعدّه فارغاً.</p>
    @if ($books->isEmpty())
        <p class="empty">لا توجد كتب في القائمة.</p>
    @else
        <form method="post" action="/books/count">
            @csrf
            <input type="hidden" name="branch_id" value="{{ $branch?->id }}">
            <div class="wrap">
                <table>
                    <thead><tr><th>الكتاب</th><th class="num">الرصيد المسجل</th><th>العدد الموجود</th><th class="num">الفرق</th><th>سبب الفرق</th></tr></thead>
                    @foreach ($books->groupBy(fn ($b) => $b->subject->studyYear->name) as $levelName => $group)
                        <tbody>
                            <tr><th colspan="5" scope="rowgroup">{{ $levelName }}</th></tr>
                            @foreach ($group as $book)
                                @php($balance = $balances[$book->id][$branch?->id ?? 0] ?? 0)
                                <tr x-data="{ n: @js((string) old('counted.' . $book->id, '')), get diff() { return this.n === '' ? '' : this.n - {{ $balance }}; } }">
                                    <td>{{ $book->title }}</td>
                                    <td class="num">{{ $balance }}<input type="hidden" name="seen[{{ $book->id }}]" value="{{ $balance }}"></td>
                                    <td><input type="number" min="0" style="width: 110px" name="counted[{{ $book->id }}]" x-model="n" aria-label="العدد الموجود من {{ $book->title }} - {{ $levelName }}"></td>
                                    <td class="num" x-text="diff > 0 ? '+' + diff : diff"></td>
                                    <td><input type="text" style="min-width: 180px" maxlength="300" name="reason[{{ $book->id }}]" value="{{ old('reason.' . $book->id) }}" :required="!!diff" aria-label="سبب الفرق في {{ $book->title }}"></td>
                                </tr>
                            @endforeach
                        </tbody>
                    @endforeach
                </table>
            </div>
            <p><button class="btn">حفظ الجرد</button></p>
        </form>
    @endif
@endsection
