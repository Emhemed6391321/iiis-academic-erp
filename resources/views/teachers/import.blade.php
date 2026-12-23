{{-- 010: import of teachers from the Excel template: check first, then all or nothing. --}}
@extends('teachers._layout', ['active' => 'list'])
@section('title', 'استيراد المعلمين')
@section('actions')
    <a class="btn sec" href="/api/v1/teachers/import/template">تنزيل القالب</a>
@endsection

@section('content')
<div x-data="pageFn()">
    @include('teachers._messages')
    @include('partials.page-guide', ['key' => 'teachers.import', 'steps' => [
        'نزّل القالب واكتب كل معلم في سطر، دون تغيير عناوين الأعمدة.',
        $central ? 'اكتب اسم الفرع أو رمزه في عمود «الفرع».' : 'اترك عمود «الفرع» فارغاً.',
        'اختر الملف واضغط «فحص الملف»، وصحّح الأخطاء إن ظهرت.',
        'اضغط «استيراد». لا يُحفظ أي سطر إذا بقي في الملف خطأ.',
    ]])

    <form class="card filters" @submit.prevent="check()">
        <label>ملف Excel (بحد أقصى 500 سطر)
            <input type="file" accept=".xlsx" x-ref="file" @change="result = null" required>
        </label>
        <button class="btn sec" :disabled="busy">فحص الملف</button>
        <button type="button" class="btn" :disabled="busy || !result || result.invalid > 0 || result.valid === 0" @click="save()">استيراد</button>
    </form>

    <div class="empty" x-show="busy" x-cloak>جار المعالجة...</div>
    <template x-if="result">
        <div>
            <div class="figures">
                <div><b x-text="result.valid"></b><span>سطر صحيح</span></div>
                <div><b x-text="result.invalid"></b><span>سطر فيه خطأ</span></div>
            </div>
            <div class="wrap">
                <table>
                    <thead><tr><th class="num">السطر</th><th>الاسم</th><th>رقم الهوية</th><th>النتيجة</th></tr></thead>
                    <tbody>
                        <template x-for="row in result.rows" :key="row.line">
                            <tr>
                                <td class="num" x-text="row.line"></td>
                                <td x-text="row.values.full_name"></td>
                                <td class="ltr" x-text="row.values.identity_number"></td>
                                <td>
                                    <span class="tag ok" x-show="!row.errors.length">صحيح</span>
                                    <template x-for="line in row.errors"><div class="tag bad" x-text="line" style="white-space: normal"></div></template>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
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
        result: null,
        body() {
            const form = new FormData();
            form.append('file', this.$refs.file.files[0]);
            return form;
        },
        check() {
            return this.run(async () => { this.result = await TeachersApi.upload('/import/check', this.body()); }, false);
        },
        save() {
            return this.run(async () => {
                await TeachersApi.upload('/import', this.body());
                this.result = null;
                this.$refs.file.value = '';
            });
        },
    };
};
</script>
@endpush
