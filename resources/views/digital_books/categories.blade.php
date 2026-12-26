@extends('teachers._layout', ['active' => 'categories', 'nav' => 'digital_books._nav'])
@section('title', 'تصنيفات المكتبة')

@section('content')
<div x-data="{ row: { is_active: true }, edit(r) { this.row = r; this.$refs.form.showModal(); } }">
    @include('books._messages')
    <div class="bar">
        <p class="small">التصنيف ثلاثة مستويات. الموقوف لا تُضاف إليه وثائق جديدة، وتبقى وثائقه فيه.</p>
        <div class="actions"><button type="button" class="btn" @click="edit({ id: null, parent_id: '', under: '', name: '', is_active: true })">إضافة تصنيف رئيسي</button></div>
    </div>
    <div class="wrap">
        <table>
            <thead><tr><th>التصنيف</th><th>المستوى</th><th>الحالة</th><th></th></tr></thead>
            <tbody>
                @forelse ($tree as $c)
                    <tr>
                        <td style="padding-inline-start: {{ 12 + ($c->level - 1) * 28 }}px">{{ $c->name }}</td><td>{{ $c->level }}</td>
                        <td><span class="tag {{ $c->is_active ? 'ok' : '' }}">{{ $c->is_active ? 'مستعمل' : 'موقوف' }}</span></td>
                        <td><div class="row-actions">
                            <button type="button" class="btn sec sm" @click="edit(@js(['id' => $c->id, 'parent_id' => '', 'under' => '', 'name' => $c->name, 'is_active' => $c->is_active]))" aria-label="تعديل {{ $c->name }}">تعديل</button>
                            @if ($c->level < \App\Models\LibraryCategory::MAX_LEVEL && $c->is_active)<button type="button" class="btn sec sm" @click="edit(@js(['id' => null, 'parent_id' => $c->id, 'under' => $c->path, 'name' => '', 'is_active' => true]))" aria-label="إضافة تحت {{ $c->name }}">إضافة تحته</button>@endif
                        </div></td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="empty">لا توجد تصنيفات.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <dialog x-ref="form" aria-labelledby="category-title">
        <h2 id="category-title" x-text="row.id ? 'تعديل تصنيف' : (row.under ? 'تصنيف تحت: ' + row.under : 'تصنيف رئيسي')"></h2>
        <form method="post" :action="'/digital-books/categories' + (row.id ? '/' + row.id : '')">
            @csrf
            <input type="hidden" name="parent_id" :value="row.parent_id">
            <label>الاسم <input type="text" name="name" maxlength="100" required x-model="row.name"></label>
            <label class="check" x-show="row.id" style="margin-top: 10px"><input type="checkbox" name="is_active" value="1" x-model="row.is_active"> مستعمل</label>
            <div class="foot"><button class="btn">حفظ</button><button type="button" class="btn sec" @click="$refs.form.close()">إغلاق</button></div>
        </form>
    </dialog>
</div>
@endsection
