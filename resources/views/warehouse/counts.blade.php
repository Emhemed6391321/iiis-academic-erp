@extends('teachers._layout', ['active' => 'counts', 'nav' => 'warehouse._nav'])
@section('title', 'جرد المخازن')

@section('content')
    @include('books._messages')
    @if ($stores->isNotEmpty())
        <form class="card form-row" method="post" action="/warehouse/counts">
            @csrf
            <label style="min-width: 240px">المخزن <select name="branch_id">@foreach ($stores as $store)<option value="{{ $store['id'] }}">{{ $store['name'] }}</option>@endforeach</select></label>
            <button class="btn">بدء جرد</button>
        </form>
        <p class="small">لا يقبل المخزن أذونات حتى يُعتمد الجرد أو يُلغى.</p>
    @endif
    <div class="wrap">
        <table>
            <thead><tr><th>الرقم</th><th>المخزن</th><th>بدأ</th><th>بدأه</th><th class="num">أصناف معدودة</th><th class="num">فيها فرق</th><th>الحالة</th></tr></thead>
            <tbody>
                @forelse ($counts as $count)
                    <tr>
                        <td><a class="link" href="/warehouse/counts/{{ $count->id }}">جرد رقم {{ $count->id }}</a></td><td>{{ $count->storeName() }}</td>
                        <td><span class="ltr">{{ \App\Support\InstituteClock::show($count->created_at) }}</span></td><td>{{ $count->creator?->name }}</td>
                        <td class="num">{{ $count->lines_count }}</td><td class="num">{{ $count->status === 'CLOSED' ? $count->differences_count : '-' }}</td>
                        <td><span class="tag {{ ['OPEN' => 'warn', 'CLOSED' => 'ok', 'CANCELLED' => ''][$count->status] }}">{{ \App\Models\Warehouse\WarehouseCount::STATUSES[$count->status] }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="empty">لم يُجرد أي مخزن بعد.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @include('warehouse._pager', ['rows' => $counts])
@endsection
