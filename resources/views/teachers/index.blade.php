{{-- 010: the teachers list. --}}
@extends('teachers._layout', ['active' => 'list'])
@section('title', 'المعلمون')
@section('actions')
    @if (auth()->user()->hasPermission('teachers.manage'))
        <a class="btn" href="/teachers/new">إضافة معلم</a>
        <a class="btn sec" href="/teachers/import">استيراد من Excel</a>
    @endif
@endsection

@section('content')
<div x-data="pageFn()">
    @include('teachers._messages')
    @include('partials.page-guide', ['key' => 'teachers.list', 'steps' => [
        'اختر الفرع أو اكتب الاسم أو رقم الملف أو رقم الهوية ثم اضغط «عرض».',
        'اضغط اسم المعلم لفتح ملفه.',
        'يصدّر زر «تصدير Excel» القائمة المعروضة بنفس خيارات البحث.',
    ]])

    <form class="card filters" @submit.prevent="load(1)">
        @if ($central)
            <label>الفرع
                <select x-model="filters.branch_id">
                    <option value="">كل الفروع</option>
                    @foreach ($branches as $branch)
                        <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <label>بحث
            <input type="search" x-model="filters.q" placeholder="الاسم أو رقم الملف أو الهوية أو الهاتف" maxlength="100">
        </label>
        @foreach (['status' => ['الحالة', 'statuses', null], 'job_title' => ['المسمى الوظيفي', 'job_titles', 'الكل'], 'contract_type' => ['نوع التعاقد', 'contract_types', 'الكل'], 'gender' => ['الجنس', 'genders', 'الكل']] as $key => [$label, $list, $all])
            <label>{{ $label }}
                <select x-model="filters.{{ $key }}">
                    @if ($all)<option value="">{{ $all }}</option>@endif
                    @foreach (config("teachers.{$list}") as $code => $text)
                        <option value="{{ $code }}">{{ $text }}</option>
                    @endforeach
                </select>
            </label>
        @endforeach
        <label>التوثيق
            <select x-model="filters.verified">
                <option value="">الكل</option>
                <option value="1">موثق</option>
                <option value="0">غير موثق</option>
            </select>
        </label>
        <button class="btn" :disabled="busy">عرض</button>
    </form>

    <div class="bar">
        <span class="small" x-show="list" x-text="list ? 'العدد: ' + list.total : ''"></span>
        <a class="btn sec sm" x-show="list" :href="'/api/v1/teachers/export' + applied">تصدير Excel</a>
    </div>

    <div class="empty" x-show="busy" x-cloak>جار التحميل...</div>
    <template x-if="list && list.items.length === 0">
        <div class="empty">لا يوجد معلمون بهذه الخيارات.</div>
    </template>
    <template x-if="list && list.items.length">
        <div>
            <div class="wrap">
                <table>
                    <thead>
                        <tr><th>رقم الملف</th><th>الاسم</th><th>رقم الهوية</th><th>الهاتف</th><th>التخصص</th><th>المسمى</th><th>التعاقد</th><th>الفرع</th><th>التوثيق</th></tr>
                    </thead>
                    <tbody>
                        <template x-for="row in list.items" :key="row.id">
                            <tr>
                                <td class="ltr" x-text="row.file_number"></td>
                                <td>
                                    <a :href="'/teachers/' + row.id" x-text="row.full_name"></a>
                                    <span class="tag info" x-show="!row.is_primary_here">تكليف إضافي</span>
                                </td>
                                <td class="ltr" x-text="row.identity_number"></td>
                                <td class="ltr" x-text="row.phone"></td>
                                <td x-text="row.specialization || '-'"></td>
                                <td x-text="row.job_title_label || '-'"></td>
                                <td x-text="row.contract_type_label || '-'"></td>
                                <td>
                                    <span x-text="row.branch_name"></span>
                                    <span class="small" x-show="row.additional_branches.length" x-text="'وأيضاً: ' + row.additional_branches.join('، ')"></span>
                                </td>
                                <td><span class="tag" :class="row.is_verified ? 'ok' : 'warn'" x-text="row.is_verified ? 'موثق' : 'غير موثق'"></span></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <div class="pager">
                <button type="button" class="btn sec sm" :disabled="busy || list.page <= 1" @click="load(list.page - 1)">السابق</button>
                <span class="small" x-text="'صفحة ' + list.page + ' من ' + list.pages"></span>
                <button type="button" class="btn sec sm" :disabled="busy || list.page >= list.pages" @click="load(list.page + 1)">التالي</button>
            </div>
        </div>
    </template>
</div>
@endsection

@push('scripts')
<script>
window.pageFn = function () {
    return {
        ...teachersPage(),
        list: null,
        applied: '',
        filters: { branch_id: '', q: '', status: 'ACTIVE', job_title: '', contract_type: '', gender: '', verified: '' },
        init() {
            if (window.PageState) { this.filters = PageState.restore('teachers.list', this.filters); }
            this.load(1);
        },
        load(page) {
            if (window.PageState) { PageState.save('teachers.list', this.filters); }
            return this.run(async () => {
                const used = { ...this.filters };
                this.list = await TeachersApi.get('', { ...used, page: page });
                this.applied = TeachersApi.query(used);
            }, false);
        },
    };
};
</script>
@endpush
