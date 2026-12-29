@extends('teachers._layout', ['active' => 'issues', 'nav' => 'books._nav'])
@section('title', 'إذن صرف ' . $issue->number)
@section('actions')
    <a class="btn sec" target="_blank" href="/books/issues/{{ $issue->id }}/print">طباعة الإذن</a>
@endsection

@section('content')
<div x-data>
    @include('books._messages')
    <div class="card">
        <dl class="facts">
            <div><dt>الفرع</dt><dd>{{ $issue->branch->name }}</dd></div>
            <div><dt>الحالة</dt><dd>{{ \App\Models\Books\BookIssue::STATUSES[$issue->status] }}</dd></div>
            <div><dt>صرفه</dt><dd>{{ $issue->creator?->name }}، <span class="ltr">{{ \App\Support\InstituteClock::show($issue->created_at) }}</span></dd></div>
            @if ($issue->received_at)<div><dt>أكد الاستلام</dt><dd>{{ $issue->receiver?->name }}، <span class="ltr">{{ \App\Support\InstituteClock::show($issue->received_at) }}</span></dd></div>@endif
            @if ($issue->notes)<div><dt>ملاحظات</dt><dd>{{ $issue->notes }}</dd></div>@endif
            @if ($issue->cancelled_at)<div><dt>سبب الإلغاء</dt><dd>{{ $issue->cancel_reason }}</dd></div>@endif
        </dl>
    </div>

    <form method="post" action="/books/issues/{{ $issue->id }}/receive">
        @csrf
        @if ($canReceive)<p class="small">عُدّ الكتب واكتب ما وصل فعلاً. إذا نقص كتاب فاكتب السبب، ثم اضغط «تأكيد الاستلام». لا يُعدّل التأكيد بعد تسجيله.</p>@endif
        <div class="wrap">
            <table>
                <thead><tr><th>الكتاب</th><th>السنة</th><th class="num">المصروف</th><th class="num">ما وصل</th><th>سبب النقص</th></tr></thead>
                <tbody>
                    @foreach ($issue->items as $item)
                        <tr>
                            <td>{{ $item->book->title }}</td><td>{{ $item->book->subject->studyYear->name }}</td><td class="num">{{ $item->quantity }}</td>
                            @if ($canReceive)
                                <td><input type="number" min="0" max="{{ $item->quantity }}" required style="width: 110px" name="received[{{ $item->textbook_id }}]" value="{{ old('received.' . $item->textbook_id, $item->quantity) }}" aria-label="ما وصل من {{ $item->book->title }}"></td>
                                <td><input type="text" style="min-width: 180px" maxlength="300" name="reason[{{ $item->textbook_id }}]" value="{{ old('reason.' . $item->textbook_id) }}" aria-label="سبب نقص {{ $item->book->title }}"></td>
                            @else
                                <td class="num">{{ $item->received_quantity ?? '-' }}</td><td>{{ $item->difference_reason }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="row-actions" style="margin-top: 14px">
            @if ($canReceive)<button class="btn">تأكيد الاستلام</button>@endif
            @if ($canCancel)<button type="button" class="btn bad" @click="$refs.cancel.showModal()">إلغاء الإذن</button>@endif
        </div>
    </form>

    @if ($canCancel)
        <dialog x-ref="cancel" aria-labelledby="cancel-title">
            <h2 id="cancel-title">إلغاء إذن الصرف</h2>
            <p>تعود الكتب إلى رصيد المخزن المركزي، ويبقى الإذن في السجل ملغى.</p>
            <form method="post" action="/books/issues/{{ $issue->id }}/cancel">
                @csrf
                <label>السبب <input type="text" name="cancel_reason" minlength="5" maxlength="250" required></label>
                <div class="foot"><button class="btn bad">إلغاء الإذن</button><button type="button" class="btn sec" @click="$refs.cancel.close()">رجوع</button></div>
            </form>
        </dialog>
    @endif
</div>
@endsection
