@extends('teachers._layout', ['nav' => 'digital_books._nav'])
@section('title', 'المكتبة الرقمية')
@section('actions')@if (auth()->user()->hasPermission('digital_books.manage'))<a class="btn sm" href="/digital-books/new">إضافة</a>@endif @endsection

@push('head')
<style>
    .library { display: grid; grid-template-columns: 230px minmax(0, 1fr); gap: 16px; align-items: start; }
    .tree { padding: 10px; }
    .tree a { display: flex; justify-content: space-between; gap: 8px; padding: 6px 10px; border-radius: 8px; color: #111827; text-decoration: none; }
    .tree a:hover { background: #f1f4f8; }
    .tree a[aria-current] { background: rgb(var(--shade-d-50, 243 245 253)); color: var(--primary-dark); font-weight: 600; }
    .title-btn { background: none; border: 0; padding: 0; font: inherit; color: var(--primary-dark); text-decoration: underline; cursor: pointer; text-align: start; }
    @media (max-width: 900px) { .library { grid-template-columns: minmax(0, 1fr); } }
</style>
@endpush

@section('content')
@php
    $approves = auth()->user()->hasPermission('digital_books.approve');
    $manages = auth()->user()->hasPermission('digital_books.manage');
    $link = fn (array $with) => '/digital-books?' . http_build_query(array_filter($with + $filters, fn ($v) => $v !== ''));
@endphp
<div x-data="{ doc: {}, show(d) { this.doc = d; this.$refs.preview.showModal(); } }">
    @include('books._messages')
    <form class="card filters" method="get" action="/digital-books">
        <input type="hidden" name="category" value="{{ $filters['category'] }}">
        <label style="flex: 1 1 240px">بحث <input type="search" name="q" maxlength="100" value="{{ $filters['q'] }}" placeholder="العنوان أو المؤلف أو الرقم أو الوصف"></label>
        <label>السنة والمقرر
            <select name="class">
                <option value="">الكل</option>
                @foreach ($years as $yearId => $subjects)
                    <optgroup label="{{ $subjects->first()->studyYear->name }}">
                        <option value="y{{ $yearId }}" @selected($filters['class'] === "y{$yearId}")>كل وثائق {{ $subjects->first()->studyYear->name }}</option>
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
        <label>صدرت من <input type="date" name="from" value="{{ $filters['from'] }}"></label>
        <label>إلى <input type="date" name="to" value="{{ $filters['to'] }}"></label>
        @if ($staff)
            <label>الحالة
                <select name="status">
                    <option value="">الكل</option>
                    @foreach (['waiting' => 'ينتظر الاعتماد', 'approved' => 'معتمد', 'stopped' => 'موقوف'] as $key => $label)<option value="{{ $key }}" @selected($filters['status'] === $key)>{{ $label }}</option>@endforeach
                </select>
            </label>
        @endif
        <label>الترتيب
            <select name="sort">@foreach (['' => 'الأحدث', 'used' => 'الأكثر استعمالاً', 'title' => 'العنوان'] as $key => $label)<option value="{{ $key }}" @selected($filters['sort'] === $key)>{{ $label }}</option>@endforeach</select>
        </label>
        <button class="btn">بحث</button>
        @if (array_filter($filters))<a href="/digital-books" class="small">مسح البحث</a>@endif
    </form>
    <div class="library">
        <nav class="card tree" aria-label="التصنيفات">
            <a href="{{ $link(['category' => '']) }}" @if ($filters['category'] === '') aria-current="true" @endif>كل الوثائق</a>
            @foreach ($tree as $c)
                <a href="{{ $link(['category' => $c->id]) }}" style="padding-inline-start: {{ 10 + ($c->level - 1) * 16 }}px" @if ($filters['category'] === (string) $c->id) aria-current="true" @endif><span>{{ $c->name }}</span> <span class="small">{{ $c->books }}</span></a>
            @endforeach
        </nav>
        <div>
            <div class="wrap">
                <table>
                    <thead><tr><th>العنوان</th><th>النوع</th><th>السنة والمقرر</th><th>الرقم والتاريخ</th>@if ($staff)<th>الحالة</th>@endif<th></th></tr></thead>
                    <tbody>
                        @forelse ($books as $b)
                            @php($place = implode(' - ', array_filter([$b->studyYear?->name, $b->subject?->default_name])) ?: 'كل السنوات')
                            <tr>
                                <td><button type="button" class="title-btn" aria-haspopup="dialog" @click="show(@js([
                                    'id' => $b->id, 'title' => $b->title, 'kind' => \App\Models\DigitalBook::KINDS[$b->kind], 'category' => $tree[$b->category_id]->path ?? 'بلا تصنيف', 'author' => $b->author ?: '-', 'place' => $place,
                                    'reference' => $b->reference_no ?: '-', 'issued' => $b->issued_on?->format('Y-m-d') ?? '-', 'description' => (string) $b->description, 'size' => number_format(max(0.1, $b->file_size / 1048576), 1) . ' ميغابايت',
                                    'approved' => $b->approved_at && $b->status === 'approved' ? $b->approver?->name . '، ' . $b->approved_at->format('Y-m-d') : 'لم تُعتمد', 'opens' => $b->opens, 'downloads' => $b->downloads,
                                ]))">{{ $b->title }}</button>@if ($b->hq_only) <span class="tag">للإدارة العامة</span>@endif</td>
                                <td>{{ \App\Models\DigitalBook::KINDS[$b->kind] }}</td><td>{{ $place }}</td>
                                <td>{{ $b->reference_no }} <span class="ltr">{{ $b->issued_on?->format('Y-m-d') }}</span></td>
                                @if ($staff)<td>@if ($b->status === 'approved')<span class="tag ok">معتمد</span>@elseif ($b->status === 'waiting')<span class="tag warn">ينتظر الاعتماد</span>@else<span class="tag">موقوف</span>@endif</td>@endif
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
                            <tr><td colspan="6" class="empty">{{ array_filter($filters) ? 'لا توجد وثائق بهذا البحث.' : 'لا توجد وثائق بعد.' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @include('videos._pager', ['rows' => $books])
        </div>
    </div>

    <dialog x-ref="preview" aria-labelledby="preview-title" @click="if ($event.target === $el) { $el.close(); }">
        <h2 id="preview-title" x-text="doc.title"></h2>
        <p x-show="doc.description" x-text="doc.description" style="white-space: pre-line"></p>
        <dl class="facts">
            @foreach (['kind' => 'النوع', 'category' => 'التصنيف', 'place' => 'السنة والمقرر', 'author' => 'المؤلف أو الجهة', 'reference' => 'رقم الوثيقة', 'issued' => 'تاريخ الإصدار', 'size' => 'الحجم', 'approved' => 'الاعتماد', 'opens' => 'مرات القراءة', 'downloads' => 'مرات التنزيل'] as $key => $label)
                <div><dt>{{ $label }}</dt><dd x-text="doc.{{ $key }}"></dd></div>
            @endforeach
        </dl>
        <div class="foot">
            <a class="btn" target="_blank" rel="noopener" :href="'/digital-books/' + doc.id + '/file'">قراءة</a>
            <a class="btn sec" :href="'/digital-books/' + doc.id + '/file?dl=1'">تنزيل</a>
            <button type="button" class="btn sec" @click="$refs.preview.close()">إغلاق</button>
        </div>
    </dialog>
</div>
@endsection
