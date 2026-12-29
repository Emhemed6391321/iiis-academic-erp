@extends('teachers._layout', ['active' => 'home', 'nav' => 'warehouse._nav'])
@section('title', 'حركات: ' . $item->name)

@section('content')
    @include('warehouse._store')
    <div class="wrap">
        <table>
            <thead><tr><th>التاريخ</th><th>الحركة</th><th class="num">الكمية</th><th class="num">الرصيد بعدها</th><th>البيان</th><th>سجّلها</th></tr></thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        <td><span class="ltr">{{ \App\Support\InstituteClock::show($row->created_at) }}</span></td>
                        <td>{{ \App\Models\InventoryTransaction::TYPES[$row->transaction_type] ?? $row->transaction_type }}</td>
                        <td class="num">{{ $row->quantity > 0 ? '+' : '' }}{{ $row->quantity }}</td>
                        <td class="num">{{ $row->new_quantity }}</td>
                        <td>
                            @if ($row->permit)<a class="link" href="/warehouse/permits/{{ $row->permit_id }}">{{ $row->permit->number }}</a> {{ $row->transaction_type === 'transfer_in' ? $row->permit->storeName() : $row->permit->targetName() }}
                            @elseif ($row->count_id)<a class="link" href="/warehouse/counts/{{ $row->count_id }}">جرد رقم {{ $row->count_id }}</a>@endif
                        </td>
                        <td>{{ $row->user?->name }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="empty">لا توجد حركات في هذا المخزن.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @include('warehouse._pager')
@endsection
