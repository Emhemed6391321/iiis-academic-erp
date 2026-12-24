@extends('teachers._layout', ['active' => 'issues', 'nav' => 'books._nav'])
@section('title', 'أذونات صرف الكتب')
@section('actions')
    @if ($central)<a class="btn" href="/books/issues/new">إذن صرف جديد</a>@endif
@endsection

@section('content')
    @include('books._messages')
    <form class="card filters" method="get">
        @if (auth()->user()->hasGlobalAccessScope())
            <label>الفرع
                <select name="branch_id" onchange="this.form.submit()">
                    <option value="">كل الفروع</option>
                    @foreach ($branches as $item)
                        <option value="{{ $item->id }}" @selected($item->id === $branch?->id)>{{ $item->name }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <label>الحالة
            <select name="status" onchange="this.form.submit()">
                <option value="">الكل</option>
                @foreach (\App\Models\Books\BookIssue::STATUSES as $key => $label)
                    <option value="{{ $key }}" @selected($key === $status)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <noscript><button class="btn">عرض</button></noscript>
    </form>
    <div class="wrap">
        <table>
            <thead><tr><th>رقم الإذن</th><th>الفرع</th><th>التاريخ</th><th class="num">المصروف</th><th class="num">المستلم</th><th>الحالة</th></tr></thead>
            <tbody>
                @forelse ($issues as $issue)
                    @php($received = $issue->status === 'RECEIVED' ? $issue->items->sum('received_quantity') : null)
                    <tr>
                        <td><a class="link ltr" href="/books/issues/{{ $issue->id }}">{{ $issue->number }}</a></td>
                        <td>{{ $issue->branch->name }}</td>
                        <td><span class="ltr">{{ $issue->created_at->format('Y-m-d') }}</span></td>
                        <td class="num">{{ $issue->items->sum('quantity') }}</td>
                        <td class="num">{{ $received ?? '-' }}</td>
                        <td>
                            <span class="tag {{ ['PENDING' => 'warn', 'RECEIVED' => 'ok', 'CANCELLED' => ''][$issue->status] }}">{{ \App\Models\Books\BookIssue::STATUSES[$issue->status] }}</span>
                            @if ($received !== null && $received < $issue->items->sum('quantity'))<span class="tag bad">ناقص {{ $issue->items->sum('quantity') - $received }}</span>@endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="empty">لا توجد أذونات.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($issues->hasPages())
        <div class="pager">
            @if ($issues->previousPageUrl())<a href="{{ $issues->previousPageUrl() }}">السابق</a>@else<span></span>@endif
            <span class="small">صفحة {{ $issues->currentPage() }} من {{ $issues->lastPage() }}</span>
            @if ($issues->nextPageUrl())<a href="{{ $issues->nextPageUrl() }}">التالي</a>@else<span></span>@endif
        </div>
    @endif
@endsection
