@extends('teachers._layout', ['active' => 'permits', 'nav' => 'warehouse._nav'])
@section('title', 'أذونات المخازن')
@section('actions')
    @if (auth()->user()->hasPermission('warehouse.branch') || (auth()->user()->hasGlobalAccessScope() && auth()->user()->hasPermission('warehouse.central')))
        @foreach (\App\Models\Warehouse\WarehousePermit::KINDS as $key => $label)<a class="btn {{ $loop->first ? '' : 'sec' }}" href="/warehouse/permits/new?kind={{ $key }}{{ $branchId ? '&branch_id=' . $branchId : '' }}">{{ $label }}</a>@endforeach
    @endif
@endsection

@section('content')
    @include('books._messages')
    <form class="card filters" method="get">
        @if (auth()->user()->hasGlobalAccessScope())
            <label>الفرع
                <select name="branch_id" onchange="this.form.submit()">
                    <option value="">كل المخازن</option>
                    @foreach ($branches as $item)<option value="{{ $item->id }}" @selected($item->id === $branchId)>{{ $item->name }}</option>@endforeach
                </select>
            </label>
        @endif
        <label>الحالة
            <select name="status" onchange="this.form.submit()">
                <option value="">الكل</option>
                @foreach (\App\Models\Warehouse\WarehousePermit::STATUSES as $key => $label)<option value="{{ $key }}" @selected($key === $status)>{{ $label }}</option>@endforeach
            </select>
        </label>
        <noscript><button class="btn">عرض</button></noscript>
    </form>
    <div class="wrap">
        <table>
            <thead><tr><th>الرقم</th><th>النوع</th><th>المخزن</th><th>الجهة</th><th>التاريخ</th><th>الحالة</th></tr></thead>
            <tbody>
                @forelse ($permits as $permit)
                    <tr>
                        <td><a class="link ltr" href="/warehouse/permits/{{ $permit->id }}">{{ $permit->number }}</a></td>
                        <td>{{ \App\Models\Warehouse\WarehousePermit::KINDS[$permit->kind] }}</td><td>{{ $permit->storeName() }}</td><td>{{ $permit->targetName() }}</td>
                        <td><span class="ltr">{{ $permit->created_at->format('Y-m-d') }}</span></td>
                        <td><span class="tag {{ ['PENDING' => 'warn', 'DONE' => 'ok', 'CANCELLED' => ''][$permit->status] }}">{{ \App\Models\Warehouse\WarehousePermit::STATUSES[$permit->status] }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="empty">لا توجد أذونات.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @include('warehouse._pager', ['rows' => $permits])
@endsection
