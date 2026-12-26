@extends('teachers._layout', ['active' => 'visits'])
@section('title', 'تقرير ' . $visit->kindLabel())
@section('actions')<a class="btn sec sm" href="/teachers/visits/{{ $visit->id }}/print" target="_blank" rel="noopener">طباعة</a> <a class="btn sec sm" href="/teachers/visits">القائمة</a>@endsection

@section('content')
    @include('books._messages')
    @if ($visit->cancelled_at)
        <div class="msg err">أُلغي هذا التقرير في {{ $visit->cancelled_at->format('Y-m-d') }} بواسطة {{ $visit->canceller?->name }}. السبب: {{ $visit->cancel_reason }}</div>
    @endif
    <div class="card">
        <dl class="facts">
            <div><dt>الفرع</dt><dd>{{ $visit->branch->name }}</dd></div>
            <div><dt>تاريخ الزيارة</dt><dd class="ltr">{{ $visit->visit_date->format('Y-m-d') }}</dd></div>
            <div><dt>الموجه</dt><dd>{{ $visit->supervisor_name }}</dd></div>
            @if ($visit->teacher)
                <div><dt>المعلم</dt><dd>{{ $visit->teacher->full_name }}</dd></div>
                <div><dt>التقدير</dt><dd>{{ $visit->ratingLabel() }}</dd></div>
            @endif
            <div><dt>{{ $visit->teacher ? 'المقرر أو موضوع الدرس' : 'غرض الزيارة' }}</dt><dd>{{ $visit->topic ?: '-' }}</dd></div>
            <div><dt>سجله</dt><dd>{{ $visit->creator?->name }}</dd></div>
            @if ($visit->file_path)<div><dt>التقرير الموقّع</dt><dd><a href="/teachers/visits/{{ $visit->id }}/file" target="_blank" rel="noopener">فتح الملف</a></dd></div>@endif
        </dl>
    </div>
    <div class="card"><h2>الملاحظات</h2><div style="white-space: pre-line; overflow-wrap: anywhere">{{ $visit->findings }}</div></div>
    <div class="card"><h2>التوصيات</h2><div style="white-space: pre-line; overflow-wrap: anywhere">{{ $visit->recommendations ?: '-' }}</div></div>
    @if (! $visit->cancelled_at && auth()->user()->hasPermission('teachers.visits'))
        <form class="card form-row" method="post" action="/teachers/visits/{{ $visit->id }}/cancel">
            @csrf
            <label style="flex: 1 1 260px">سبب الإلغاء <input type="text" name="reason" minlength="5" maxlength="500" required></label>
            <button class="btn bad">إلغاء التقرير</button>
        </form>
    @endif
@endsection
