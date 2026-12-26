@extends('teachers._layout', ['nav' => 'digital_books._nav'])
@section('title', 'الكتب الرقمية')
@section('actions')@if (auth()->user()->hasPermission('digital_books.manage'))<a class="btn sm" href="/digital-books/new">إضافة</a>@endif @endsection

@section('content')
    @include('books._messages')
    @php($approves = auth()->user()->hasPermission('digital_books.approve'))
    @php($manages = auth()->user()->hasPermission('digital_books.manage'))
    <form class="card filters" method="get" action="/digital-books">
        <label style="flex: 1 1 220px">بحث في العنوان والمؤلف <input type="search" name="q" maxlength="100" value="{{ $filters['q'] }}"></label>
        <label>المقرر
            <select name="class">
                <option value="">الكل</option>
                @foreach ($years as $yearId => $subjects)
                    <optgroup label="{{ $subjects->first()->studyYear->name }}">
                        <option value="y{{ $yearId }}" @selected($filters['class'] === "y{$yearId}")>كل مقررات {{ $subjects->first()->studyYear->name }}</option>
                        @foreach ($subjects as $subject)
                            <option value="s{{ $subject->id }}" @selected($filters['class'] === "s{$subject->id}")>{{ $subject->default_name }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
        </label>
        <label>النوع
            <select name="kind">
                <option value="">الكل</option>
                @foreach (\App\Models\DigitalBook::KINDS as $key => $label)<option value="{{ $key }}" @selected($filters['kind'] === $key)>{{ $label }}</option>@endforeach
            </select>
        </label>
        @if ($staff)
            <label>الحالة
                <select name="status">
                    <option value="">الكل</option>
                    @foreach (['waiting' => 'ينتظر الاعتماد', 'approved' => 'معتمد', 'stopped' => 'موقوف'] as $key => $label)<option value="{{ $key }}" @selected($filters['status'] === $key)>{{ $label }}</option>@endforeach
                </select>
            </label>
        @endif
        <button class="btn">بحث</button>
    </form>
    <div class="wrap">
        <table>
            <thead><tr><th>العنوان</th><th>النوع</th><th>المقرر</th><th>المؤلف</th><th class="num">الحجم (م.ب)</th>@if ($staff)<th class="num">مرات الفتح</th><th>الحالة</th>@endif<th></th></tr></thead>
            <tbody>
                @forelse ($books as $b)
                    <tr>
                        <td><a href="/digital-books/{{ $b->id }}/file" target="_blank" rel="noopener" title="يفتح الملف في نافذة جديدة">{{ $b->title }}</a></td><td>{{ \App\Models\DigitalBook::KINDS[$b->kind] }}</td>
                        <td>{{ $b->subject->default_name }} - {{ $b->subject->studyYear->name }}</td><td>{{ $b->author ?: '-' }}</td>
                        <td class="num">{{ number_format(max(0.1, $b->file_size / 1048576), 1) }}</td>
                        @if ($staff)
                            <td class="num">{{ $b->opens }}</td>
                            <td>@if ($b->status === 'approved')<span class="tag ok" title="اعتمده {{ $b->approver?->name }} في {{ $b->approved_at?->format('Y-m-d') }}">معتمد</span>@elseif ($b->status === 'waiting')<span class="tag warn">ينتظر الاعتماد</span>@else<span class="tag">موقوف</span>@endif</td>
                        @endif
                        <td><div class="row-actions">
                            @if ($manages)<a class="btn sec sm" href="/digital-books/{{ $b->id }}/edit" aria-label="تعديل {{ $b->title }}">تعديل</a>@endif
                            @if ($approves)
                                @foreach (array_filter(['approved' => 'اعتماد', 'stopped' => 'إيقاف'], fn ($s) => $s !== $b->status, ARRAY_FILTER_USE_KEY) as $to => $label)
                                    <form method="post" action="/digital-books/{{ $b->id }}/status">
                                        @csrf
                                        <input type="hidden" name="version" value="{{ $b->version }}">
                                        <input type="hidden" name="status" value="{{ $to }}">
                                        <button class="btn sm {{ $to === 'stopped' ? 'bad' : '' }}" aria-label="{{ $label }} {{ $b->title }}">{{ $label }}</button>
                                    </form>
                                @endforeach
                            @endif
                        </div></td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="empty">{{ array_filter($filters) ? 'لا توجد كتب بهذا البحث.' : 'لا توجد كتب بعد.' }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @include('videos._pager', ['rows' => $books])
@endsection
