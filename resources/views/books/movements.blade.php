@extends('teachers._layout', ['active' => 'home', 'nav' => 'books._nav'])
@section('title', 'حركات الكتاب')

@section('content')
    @include('books._messages')
    <form class="card filters" method="get">
        <label>الكتاب
            <select name="book_id" onchange="this.form.submit()">
                @foreach ($books as $item)
                    <option value="{{ $item->id }}" @selected($item->id === $book?->id)>{{ $item->title }} - {{ $item->subject->studyYear->name }}</option>
                @endforeach
            </select>
        </label>
        @if (auth()->user()->hasGlobalAccessScope())
            <label>المخزن
                <select name="branch_id" onchange="this.form.submit()">
                    <option value="">المخزن المركزي</option>
                    @foreach ($branches as $item)
                        <option value="{{ $item->id }}" @selected($item->id === $branch?->id)>{{ $item->name }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <noscript><button class="btn">عرض</button></noscript>
    </form>
    <div class="wrap">
        <table>
            <thead><tr><th>التاريخ</th><th>الحركة</th><th class="num">العدد</th><th class="num">الرصيد بعدها</th><th>البيان</th><th>سجّلها</th></tr></thead>
            <tbody>
                @forelse ($rows as ['row' => $row, 'balance' => $after])
                    <tr>
                        <td><span class="ltr">{{ \App\Support\InstituteClock::show($row->created_at) }}</span></td>
                        <td>{{ \App\Models\Books\BookMovement::TYPES[$row->type] }}</td>
                        <td class="num">{{ $row->quantity > 0 ? '+' : '' }}{{ $row->quantity }}</td>
                        <td class="num">{{ $after }}</td>
                        <td>@if ($row->textbook_issue_id)<a class="link" href="/books/issues/{{ $row->textbook_issue_id }}">{{ $row->note }}</a>@else{{ $row->note }}@endif</td>
                        <td>{{ $row->creator?->name }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="empty">لا توجد حركات في هذا المخزن.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
