@extends('teachers._layout', ['active' => 'counts', 'nav' => 'warehouse._nav'])
@section('title', "جرد رقم {$count->id} - " . $count->storeName())
@section('actions')
    @if ($count->status === 'CLOSED')<a class="btn sec" target="_blank" href="/warehouse/counts/{{ $count->id }}/print">طباعة الكشف</a>@endif
@endsection

@section('content')
    @include('books._messages')
    <div class="card">
        <dl class="facts">
            <div><dt>الحالة</dt><dd>{{ \App\Models\Warehouse\WarehouseCount::STATUSES[$count->status] }}</dd></div>
            <div><dt>بدأه</dt><dd>{{ $count->creator?->name }}، <span class="ltr">{{ \App\Support\InstituteClock::show($count->created_at) }}</span></dd></div>
            @if ($count->closed_at)<div><dt>{{ $count->status === 'CLOSED' ? 'اعتمده' : 'ألغاه' }}</dt><dd>{{ $count->closer?->name }}، <span class="ltr">{{ \App\Support\InstituteClock::show($count->closed_at) }}</span></dd></div>@endif
        </dl>
    </div>
    <div class="wrap">@include('warehouse._count_table')</div>
@endsection
