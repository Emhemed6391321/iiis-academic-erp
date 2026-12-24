@extends('teachers._layout', ['active' => 'students', 'nav' => 'books._nav'])
@section('title', 'تسليم الكتب للطلبة')
@section('actions')
    @if ($students->isNotEmpty() && $books->isNotEmpty())
        <a class="btn sec" target="_blank" href="/books/students/print?{{ http_build_query(['branch_id' => $branch->id, 'year_id' => $year->id, 'level_id' => $level->id]) }}">طباعة كشف الاستلام</a>
    @endif
@endsection
@push('head')
<style>
    .register { max-height: 68vh; overflow: auto; border: 1px solid #e3e8ef; }
    .register table { border: 0; border-radius: 0; overflow: visible; }
    .register thead th { position: sticky; top: 0; z-index: 2; vertical-align: bottom; }
    .register th.book { white-space: normal; min-width: 84px; max-width: 110px; text-align: center; font-size: 12.5px; line-height: 1.4; }
    .register td.pick { text-align: center; }
    .register input[type=checkbox] { width: 18px; height: 18px; }
    .register .held { font: inherit; font-size: 15px; background: none; border: 0; color: #166534; cursor: pointer; padding: 2px 8px; }
    .register .over { color: #b42318; font-weight: 600; }
    .send { display: flex; gap: 12px; align-items: center; margin: 12px 0; }
</style>
@endpush

@section('content')
<div x-data="{ handout: { id: 0, text: '' } }">
    @include('books._messages')
    @include('partials.page-guide', ['key' => 'books.students', 'steps' => [
        'اختر السنة الدراسية، ثم أشّر أمام كل طالب على الكتب التي يستلمها.',
        'مربع رأس العمود يؤشر كتاباً لكل الطلبة، ومربع أول الصف يؤشر كل الكتب لطالب.',
        'اضغط «تسجيل التسليم»، ثم اطبع كشف الاستلام ليوقّعه الطلبة.',
    ], 'tips' => ['علامة ✓ تعني أن الطالب استلم الكتاب. اضغطها لإلغاء تسليم سُجل خطأ.', 'الطالب المنقول من فرع آخر تظهر له الكتب التي استلمها هناك.']])

    <form class="card filters" method="get">
        @if ($branches->count() > 1)
            <label>الفرع
                <select name="branch_id" onchange="this.form.submit()">
                    @foreach ($branches as $item)<option value="{{ $item->id }}" @selected($item->id === $branch->id)>{{ $item->name }}</option>@endforeach
                </select>
            </label>
        @endif
        <label>السنة الدراسية
            <select name="level_id" onchange="this.form.submit()">
                @foreach ($levels as $item)<option value="{{ $item->id }}" @selected($item->id === $level->id)>{{ $item->name }}</option>@endforeach
            </select>
        </label>
        <label>العام الدراسي
            <select name="year_id" onchange="this.form.submit()">
                @foreach ($years as $item)<option value="{{ $item->id }}" @selected($item->id === $year->id)>{{ $item->name }}</option>@endforeach
            </select>
        </label>
        <noscript><button class="btn">عرض</button></noscript>
    </form>

    @if ($books->isEmpty())
        <p class="empty">لا توجد كتب لهذه السنة في القائمة.</p>
    @elseif ($students->isEmpty())
        <p class="empty">لا يوجد طلبة مقيدون في هذه السنة لهذا العام.</p>
    @else
        <form method="post" action="/books/students" id="register">
            @csrf
            <input type="hidden" name="branch_id" value="{{ $branch->id }}"><input type="hidden" name="year_id" value="{{ $year->id }}"><input type="hidden" name="level_id" value="{{ $level->id }}">
            <input type="hidden" name="picks" value="">
            <div class="wrap register">
                <table>
                    <thead>
                        <tr>
                            <th><span class="small">الكل</span></th><th>الطالب ({{ $students->count() }})</th>
                            @foreach ($books as $book)
                                <th class="book">{{ $book->title }}
                                    <div class="small" data-left="{{ $book->id }}" data-balance="{{ $balances[$book->id][$branch->id] ?? 0 }}">الرصيد {{ $balances[$book->id][$branch->id] ?? 0 }}</div>
                                    <input type="checkbox" data-column="{{ $book->id }}" aria-label="كل الطلبة: {{ $book->title }}">
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($students as $enrollment)
                            @php($has = $holdings[$enrollment->student_id] ?? [])
                            <tr>
                                <td class="pick">@if ($books->contains(fn ($b) => ! isset($has[$b->id])))<input type="checkbox" data-row aria-label="كل كتب {{ $enrollment->student->full_name }}">@endif</td>
                                <td>{{ $enrollment->student->full_name }}<div class="small"><span class="ltr">{{ $enrollment->student->academic_number }}</span></div></td>
                                @foreach ($books as $book)
                                    <td class="pick">
                                        @if ($row = $has[$book->id] ?? null)
                                            @if ($row->branch_id === $branch->id)
                                                <button type="button" class="held" title="سُلّم في {{ $row->created_at->format('Y-m-d') }}. اضغط للإلغاء" aria-label="{{ $enrollment->student->full_name }} استلم {{ $book->title }}. إلغاء التسليم"
                                                        @click="handout = { id: {{ $row->id }}, text: @js($enrollment->student->full_name . ' - ' . $book->title) }; $refs.cancel.showModal()">✓</button>
                                            @else
                                                <span title="استلمه في فرع آخر">✓</span>
                                            @endif
                                        @else
                                            <input type="checkbox" data-pick="{{ $enrollment->id }}:{{ $book->id }}" data-book="{{ $book->id }}" aria-label="{{ $enrollment->student->full_name }}: {{ $book->title }}">
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="send"><button class="btn" disabled>تسجيل التسليم</button><span role="status" data-total>لم تؤشر على أي كتاب.</span></div>
        </form>
    @endif

    <dialog x-ref="cancel" aria-labelledby="cancel-title">
        <h2 id="cancel-title">إلغاء تسليم كتاب</h2>
        <p x-text="handout.text"></p>
        <p class="small">تعود النسخة إلى رصيد الفرع، ويبقى التسليم الملغى في السجل.</p>
        <form method="post" :action="'/books/students/' + handout.id + '/cancel'">
            @csrf
            <label>السبب <input type="text" name="cancel_reason" minlength="5" maxlength="200" required></label>
            <div class="foot"><button class="btn bad">إلغاء التسليم</button><button type="button" class="btn sec" @click="$refs.cancel.close()">رجوع</button></div>
        </form>
    </dialog>
</div>
@endsection

@push('scripts')
<script>
(function () {
    var form = document.getElementById('register');
    if (!form) { return; }
    var picks = Array.from(form.querySelectorAll('[data-pick]'));
    function refresh() {
        var perBook = {}, total = 0, over = false;
        picks.forEach(function (box) { if (box.checked) { perBook[box.dataset.book] = (perBook[box.dataset.book] || 0) + 1; total++; } });
        form.querySelectorAll('[data-left]').forEach(function (cell) {
            var left = cell.dataset.balance - (perBook[cell.dataset.left] || 0);
            cell.textContent = left < 0 ? 'ينقص ' + (-left) : (perBook[cell.dataset.left] ? 'يبقى ' : 'الرصيد ') + left;
            cell.classList.toggle('over', left < 0);
            over = over || left < 0;
        });
        form.querySelector('.send button').disabled = total === 0 || over;
        form.querySelector('[data-total]').textContent = total === 0 ? 'لم تؤشر على أي كتاب.' : (over ? 'الرصيد لا يكفي لما أشّرت عليه.' : 'النسخ المؤشر عليها: ' + total);
    }
    form.addEventListener('change', function (e) {
        var box = e.target;
        if (box.dataset.column) { picks.forEach(function (p) { if (p.dataset.book === box.dataset.column) { p.checked = box.checked; } }); }
        if ('row' in box.dataset) { box.closest('tr').querySelectorAll('[data-pick]').forEach(function (p) { p.checked = box.checked; }); }
        refresh();
    });
    form.addEventListener('submit', function () {
        form.elements.picks.value = picks.filter(function (p) { return p.checked; }).map(function (p) { return p.dataset.pick; }).join(',');
    });
    refresh();
})();
</script>
@endpush
