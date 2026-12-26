{{-- The store of the page, for an account that sees all of them. $store, $branches. --}}
@if (auth()->user()->hasGlobalAccessScope())
    <form class="card filters" method="get">
        <label>المخزن
            <select name="branch_id" onchange="this.form.submit()">
                <option value="">المخزن المركزي</option>
                @foreach ($branches as $item)<option value="{{ $item->id }}" @selected($item->id === $store?->id)>{{ $item->name }}</option>@endforeach
            </select>
        </label>
        <noscript><button class="btn">عرض</button></noscript>
    </form>
@endif
