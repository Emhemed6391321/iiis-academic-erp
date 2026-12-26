@extends('teachers._layout', ['active' => 'permits', 'nav' => 'warehouse._nav'])
@section('title', \App\Models\Warehouse\WarehousePermit::KINDS[$kind] . ' جديد')

@section('content')
    @include('books._messages')
    @if (auth()->user()->hasGlobalAccessScope())
        <form class="card filters" method="get">
            <input type="hidden" name="kind" value="{{ $kind }}">
            <label>المخزن
                <select name="branch_id" onchange="this.form.submit()">
                    @if ($central)<option value="">المخزن المركزي</option>@endif
                    @if (auth()->user()->hasPermission('warehouse.branch'))@foreach ($branches as $item)<option value="{{ $item->id }}" @selected($item->id === $store?->id)>{{ $item->name }}</option>@endforeach @endif
                </select>
            </label>
            <noscript><button class="btn">عرض</button></noscript>
        </form>
    @endif
    @if ($items->isEmpty())
        <p class="empty">{{ $kind === 'IN' ? 'لا توجد أصناف. يضيفها أمين المخزن المركزي من «الأصناف».' : 'لا يوجد رصيد في هذا المخزن.' }}</p>
    @else
        <form method="post" action="/warehouse/permits" x-data="{ q: '' }">
            @csrf
            <input type="hidden" name="kind" value="{{ $kind }}"><input type="hidden" name="branch_id" value="{{ $store?->id }}">
            <div class="card form-row">
                @if ($kind !== 'TRANSFER')
                    <label style="min-width: 240px">{{ $kind === 'IN' ? 'المورّد' : 'المستلم أو القسم' }} <input type="text" name="party" maxlength="200" required></label>
                @elseif ($store)
                    <label style="min-width: 240px">إلى <input type="text" value="المخزن المركزي" disabled></label>
                @else
                    <label style="min-width: 240px">إلى
                        <select name="to_branch_id" required><option value="">اختر الفرع</option>@foreach ($branches as $item)<option value="{{ $item->id }}">{{ $item->name }}</option>@endforeach</select>
                    </label>
                @endif
                <label style="flex: 1 1 260px">ملاحظات <input type="text" name="notes" maxlength="300"></label>
                <button class="btn">تسجيل الإذن</button>
            </div>
            @if ($kind === 'TRANSFER')<p class="small">تخرج الكمية من هذا المخزن عند التسجيل، وتدخل المخزن الآخر بعد تأكيد الاستلام.</p>@endif
            <label style="max-width: 360px; margin-bottom: 10px">بحث بالاسم أو الباركود <input type="search" x-model="q" @keydown.enter.prevent></label>
            <div class="wrap">
                <table>
                    <thead><tr><th>الصنف</th><th>الباركود</th><th class="num">الرصيد</th><th>الكمية</th><th>الوحدة</th></tr></thead>
                    <tbody>
                        @foreach ($items as $item)
                            <tr x-show="@js($item->name . ' ' . $item->item_code).includes(q.trim())">
                                <td>{{ $item->name }}</td><td><span class="ltr">{{ $item->item_code }}</span></td><td class="num">{{ $balances[$item->id] ?? 0 }}</td>
                                <td><input type="number" min="0" step="1" inputmode="numeric" @if ($kind !== 'IN') max="{{ $balances[$item->id] }}" @endif style="width: 110px" name="qty[{{ $item->id }}]" @keydown.enter.prevent aria-label="كمية {{ $item->name }}"></td>
                                <td>{{ $item->unit }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </form>
    @endif
@endsection
