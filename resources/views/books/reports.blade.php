@extends('teachers._layout', ['active' => 'reports', 'nav' => 'books._nav'])
@section('title', 'تقارير الكتب')
@section('actions')
    <a class="btn sec" target="_blank" href="/books/reports/print?{{ http_build_query(array_filter(['report' => $key, 'branch_id' => $branch?->id, 'level_id' => $level->id, 'next' => $next ? 1 : null])) }}">طباعة</a>
@endsection

@section('content')
    @include('books._messages')
    <form class="card filters" method="get">
        <label>التقرير
            <select name="report" onchange="this.form.submit()">
                @foreach ($tabs as $tabKey => $label)<option value="{{ $tabKey }}" @selected($tabKey === $key)>{{ $label }}</option>@endforeach
            </select>
        </label>
        @if ($key !== 'branches' && $branches->count() > 1)
            <label>الفرع
                <select name="branch_id" onchange="this.form.submit()">
                    @if ($key === 'shortage')<option value="">كل الفروع</option>@endif
                    @foreach ($branches as $item)<option value="{{ $item->id }}" @selected($item->id === $branch?->id)>{{ $item->name }}</option>@endforeach
                </select>
            </label>
        @endif
        @if ($key === 'shortage')
            <label>الحساب
                <select name="next" onchange="this.form.submit()">
                    <option value="0" @selected(! $next)>العام الحالي: من لم يستلم</option>
                    <option value="1" @selected($next)>عام جديد بأعداد الطلبة الحالية</option>
                </select>
            </label>
        @else
            <label>السنة الدراسية
                <select name="level_id" onchange="this.form.submit()">
                    @foreach ($levels as $item)<option value="{{ $item->id }}" @selected($item->id === $level->id)>{{ $item->name }}</option>@endforeach
                </select>
            </label>
        @endif
        <noscript><button class="btn">عرض</button></noscript>
    </form>
    <h2>{{ $title }}</h2>
    @if ($key === 'shortage')
        <p class="small">{{ $branch ? 'ما لدى الفرع يشمل الكتب التي في الطريق إليه.' : 'ما لدى الفروع يشمل الكتب التي في الطريق. زيادة فرع لا تغطي نقص فرع آخر، والمطلوب طباعته هو نقص الفروع بعد رصيد المخزن المركزي.' }}</p>
    @endif
    <div class="wrap">@include('books._report_table', ['class' => ''])</div>
@endsection
