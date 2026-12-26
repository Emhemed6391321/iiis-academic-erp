@extends('teachers._layout', ['active' => 'items', 'nav' => 'warehouse._nav'])
@section('title', 'الأصناف')
@section('actions')
    @if ($items->isNotEmpty())<a class="btn sec" target="_blank" href="/warehouse/labels">طباعة ملصقات الباركود</a>@endif
@endsection

@section('content')
<div x-data="{ item: { is_active: true }, edit(i) { this.item = i; this.$refs.form.showModal(); } }">
    @include('books._messages')
    <div class="bar">
        <p class="small">إن كان على العبوة باركود من المصنع فاستعمله، وإلا اترك الخانة فارغة ليعطي النظام رقماً يُطبع ملصقاً.</p>
        <div class="actions"><button type="button" class="btn" @click="edit({ id: null, name: '', category: '', unit: 'قطعة', item_code: '', is_active: true })">إضافة صنف</button></div>
    </div>
    <div class="wrap">
        <table>
            <thead><tr><th>الصنف</th><th>التصنيف</th><th>الوحدة</th><th>الباركود</th><th>الحالة</th><th></th></tr></thead>
            <tbody>
                @forelse ($items as $item)
                    <tr>
                        <td>{{ $item->name }}</td><td>{{ $item->category }}</td><td>{{ $item->unit }}</td><td><span class="ltr">{{ $item->item_code }}</span></td>
                        <td><span class="tag {{ $item->status === 'active' ? 'ok' : '' }}">{{ $item->status === 'active' ? 'مستعمل' : 'موقوف' }}</span></td>
                        <td><div class="row-actions">
                            <button type="button" class="btn sec sm" @click="edit(@js($item->only(['id', 'name', 'category', 'unit', 'item_code']) + ['is_active' => $item->status === 'active']))" aria-label="تعديل {{ $item->name }}">تعديل</button>
                            @if (\App\Services\Warehouse\Ean13::valid($item->item_code))<a class="btn sec sm" target="_blank" href="/warehouse/labels?item_id={{ $item->id }}&copies=24" aria-label="ملصقات {{ $item->name }}">ملصقات</a>@endif
                        </div></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="empty">القائمة فارغة. ابدأ بزر «إضافة صنف».</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <dialog x-ref="form" aria-labelledby="item-form-title">
        <h2 id="item-form-title" x-text="item.id ? 'تعديل صنف' : 'إضافة صنف'"></h2>
        <form method="post" :action="'/warehouse/items' + (item.id ? '/' + item.id : '')">
            @csrf
            <div class="grid2">
                {{-- a reader ends the code with Enter: that must not save a half-filled form --}}
                <label class="wide">الباركود <input type="text" name="item_code" maxlength="40" dir="ltr" autocomplete="off" x-model="item.item_code" @keydown.enter.prevent="$refs.name.focus()"></label>
                <label class="wide">اسم الصنف <input type="text" name="name" maxlength="200" required x-ref="name" x-model="item.name"></label>
                <label>التصنيف <input type="text" name="category" maxlength="100" required list="categories" x-model="item.category"></label>
                <label>الوحدة <input type="text" name="unit" maxlength="50" required x-model="item.unit"></label>
                <label class="check wide" x-show="item.id"><input type="checkbox" name="is_active" value="1" x-model="item.is_active"> مستعمل. الصنف الموقوف لا يُورَّد، ويبقى ظاهراً حتى ينفد رصيده.</label>
            </div>
            <datalist id="categories">@foreach ($categories as $category)<option value="{{ $category }}"></option>@endforeach</datalist>
            <div class="foot"><button class="btn">حفظ</button><button type="button" class="btn sec" @click="$refs.form.close()">إغلاق</button></div>
        </form>
    </dialog>
</div>
@endsection
