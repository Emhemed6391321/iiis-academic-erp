@extends('teachers._layout', ['active' => 'home', 'nav' => 'books._nav'])
@section('title', 'مخزن الكتب المدرسية')

@section('content')
    @include('books._messages')
    @include('partials.page-guide', ['key' => 'books.home', 'steps' => [
        'تسجل الإدارة العامة ما وصل من المطبعة في «التوريد»، ثم تصرفه للفروع من «أذونات الصرف».',
        'يؤكد الفرع عدد ما وصله من صفحة الإذن، فيدخل رصيده.',
        'يسلّم الفرع الكتب من «التسليم للطلبة» ويطبع كشف الاستلام.',
    ], 'tips' => ['«في الطريق»: كتب صُرفت لفرع ولم يؤكد استلامها بعد.', 'اضغط عنوان الكتاب لترى حركاته.']])

    @if ($waiting > 0)
        <div class="msg warn">أذونات صرف لم يؤكد الفرع استلامها: {{ $waiting }}. <a href="/books/issues?status=PENDING">عرض الأذونات</a></div>
    @endif

    @if ($books->isEmpty())
        <p class="empty">لم تُضف كتب بعد. تضيفها الإدارة العامة من «قائمة الكتب».</p>
    @else
        <div class="wrap">
            <table>
                <thead>
                    <tr>
                        <th>الكتاب</th>
                        @if ($branch)
                            <th class="num">رصيد الفرع</th>
                        @else
                            <th class="num">المخزن المركزي</th><th class="num">لدى الفروع</th>
                        @endif
                        <th class="num">في الطريق</th><th class="num">استلمه الطلبة ({{ $year->name }})</th>
                    </tr>
                </thead>
                @foreach ($books->groupBy(fn ($b) => $b->subject->studyYear->name) as $levelName => $group)
                    <tbody>
                        <tr><th colspan="{{ $branch ? 4 : 5 }}" scope="rowgroup">{{ $levelName }}</th></tr>
                        @foreach ($group as $book)
                            @php
                                $mine = $balances[$book->id] ?? [];
                                $way = $onTheWay[$book->id] ?? [];
                                $given = $held[$book->id] ?? [];
                            @endphp
                            <tr>
                                <td><a class="link" href="/books/movements?book_id={{ $book->id }}">{{ $book->title }}</a> @unless ($book->is_active)<span class="tag">موقوف</span>@endunless</td>
                                @if ($branch)
                                    <td class="num">{{ $mine[$branch->id] ?? 0 }}</td>
                                    <td class="num">{{ $way[$branch->id] ?? 0 }}</td>
                                    <td class="num">{{ $given[$branch->id] ?? 0 }}</td>
                                @else
                                    <td class="num">{{ $mine[0] ?? 0 }}</td>
                                    <td class="num">{{ array_sum($mine) - ($mine[0] ?? 0) }}</td>
                                    <td class="num">{{ array_sum($way) }}</td>
                                    <td class="num">{{ array_sum($given) }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                @endforeach
            </table>
        </div>
    @endif
@endsection
