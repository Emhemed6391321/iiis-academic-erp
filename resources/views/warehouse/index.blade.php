@extends('teachers._layout', ['active' => 'home', 'nav' => 'warehouse._nav'])
@section('title', 'أرصدة ' . ($store?->name ?? 'المخزن المركزي'))

@section('content')
    @include('books._messages')
    @include('warehouse._store')
    @if ($incoming)<p class="msg warn">تحويلات تنتظر تأكيد الاستلام في هذا المخزن: {{ $incoming }}. <a href="/warehouse/permits?status=PENDING{{ $store ? '&branch_id=' . $store->id : '' }}">عرضها</a></p>@endif
    <p class="small">آخر جرد: @if ($lastCount)<span class="ltr">{{ substr($lastCount, 0, 10) }}</span>@else لم يُجرد بعد @endif</p>
    <div class="wrap">
        <table>
            <thead><tr><th>الصنف</th><th>التصنيف</th><th>الباركود</th><th class="num">الرصيد</th><th>الوحدة</th></tr></thead>
            <tbody>
                @forelse ($items as $item)
                    <tr>
                        <td><a class="link" href="/warehouse/items/{{ $item->id }}{{ $store ? '?branch_id=' . $store->id : '' }}">{{ $item->name }}</a>@if ($item->status !== 'active') <span class="tag">موقوف</span>@endif</td>
                        <td>{{ $item->category }}</td><td><span class="ltr">{{ $item->item_code }}</span></td>
                        <td class="num">{{ $balances[$item->id] ?? 0 }}</td><td>{{ $item->unit }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="empty">لا توجد أصناف. يضيفها أمين المخزن المركزي من «الأصناف».</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
