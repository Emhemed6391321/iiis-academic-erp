@extends('teachers._layout', ['active' => 'reserves'])
@section('title', 'جدول الاحتياط')

@section('content')
<div x-data="pageFn()">
    @include('teachers._messages')
    @include('partials.page-guide', ['key' => 'teachers.reserves', 'steps' => [
        'اختر الخانة حسب اليوم والحصة.',
        'أضف معلماً لا حصة له في ذلك الوقت.',
        'يظهر معلمو الاحتياط أولاً عند تكليف البدلاء.',
    ]])

    <div class="card filters">
        @if ($branches->count() > 1)
            <label>الفرع
                <select :value="branchId" :disabled="busy" @change="branchId = $event.target.value ? Number($event.target.value) : null; load()">
                    <option value="">اختر الفرع</option>
                    @foreach ($branches as $branch)
                        <option value="{{ $branch->id }}" @selected($branch->id === $branchId)>{{ $branch->name }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <a class="btn sec" target="_blank" x-show="branchId && periods.length" x-cloak :href="'/teachers/reserves/print' + TeachersApi.query({ branch_id: branchId })">طباعة الجدول</a>
    </div>

    <p class="empty" x-show="!branchId" x-cloak>اختر الفرع لعرض جدول الاحتياط.</p>
    <p class="empty" x-show="busy && !loaded" x-cloak>جارٍ التحميل...</p>
    <p class="empty" x-show="loaded && periods.length === 0" x-cloak>لم تُضبط أوقات الحصص لهذا الفرع. تُضبط من صفحة الإعدادات.</p>

    <div class="wrap" x-show="loaded && periods.length > 0" x-cloak>
        <table class="week">
            <thead>
                <tr><th>الحصة</th><template x-for="day in weekdays" :key="day.n"><th x-text="day.label"></th></template></tr>
            </thead>
            <tbody>
                <template x-for="period in periods" :key="period.id">
                    <tr>
                        <th><span x-text="'الحصة ' + period.period_no"></span><div class="small ltr" x-text="period.start_time + ' - ' + period.end_time"></div></th>
                        <template x-for="day in weekdays" :key="day.n">
                            <td>
                                <template x-for="item in at(day.n, period.id)" :key="item.id">
                                    <div class="lesson">
                                        <b x-text="item.teacher.full_name"></b>
                                        <button type="button" class="btn bad sm" x-show="canManage" :disabled="busy" @click="ending = item; $refs.end.showModal()" :aria-label="'إنهاء احتياط ' + item.teacher.full_name">إنهاء</button>
                                    </div>
                                </template>
                                <button type="button" class="slot-add" x-show="canManage && period.is_active" :disabled="busy" @click="openAdd(day, period)" :aria-label="'إضافة معلم يوم ' + day.label + ' الحصة ' + period.period_no">إضافة</button>
                            </td>
                        </template>
                    </tr>
                </template>
            </tbody>
        </table>
    </div>

    <dialog x-ref="add" aria-labelledby="add-title">
        <h2 id="add-title">إضافة معلم إلى الاحتياط</h2>
        <p class="small" x-text="slot ? 'يوم ' + slot.day.label + '، الحصة ' + slot.period.period_no : ''"></p>
        <div class="msg err" role="alert" x-show="error" x-text="error"></div>
        <form @submit.prevent="add()">
            <label>المعلم
                <select x-model="teacherId" required>
                    <option value="">اختر المعلم</option>
                    <template x-for="t in teachers" :key="t.id"><option :value="t.id" x-text="t.full_name"></option></template>
                </select>
            </label>
            <div class="foot">
                <button type="submit" class="btn" :disabled="busy || !teacherId">إضافة</button>
                <button type="button" class="btn sec" @click="$refs.add.close()">إغلاق</button>
            </div>
        </form>
    </dialog>

    <dialog x-ref="end" aria-labelledby="end-title">
        <h2 id="end-title">إنهاء الاحتياط</h2>
        <p x-text="ending ? 'يخرج ' + ending.teacher.full_name + ' من احتياط هذه الحصة في كل أسبوع، ويبقى ما مضى في السجل.' : ''"></p>
        <div class="foot">
            <button type="button" class="btn bad" :disabled="busy" @click="end()">إنهاء الاحتياط</button>
            <button type="button" class="btn sec" @click="$refs.end.close()">رجوع</button>
        </div>
    </dialog>
</div>
@endsection

@push('scripts')
<script>
window.pageFn = function () {
    return {
        ...teachersPage(),
        branchId: @js($branchId),
        weekdays: [], periods: [], items: [], teachers: [], canManage: false, loaded: false,
        slot: null, teacherId: '', ending: null,

        init() { this.load(); },

        async fetchRoster() {
            const data = await TeachersApi.get('/reserves', { branch_id: this.branchId });
            this.weekdays = data.weekdays; this.periods = data.periods; this.items = data.items; this.canManage = data.can_manage;
            this.loaded = true;
        },

        load() {
            this.loaded = false; this.periods = []; this.items = []; this.teachers = [];
            if (this.branchId) { this.run(() => this.fetchRoster(), false); }
        },

        at(weekday, periodId) { return this.items.filter(i => i.weekday === weekday && i.period_id === periodId); },

        openAdd(day, period) {
            this.slot = { day: day, period: period }; this.teacherId = ''; this.error = '';
            this.$refs.add.showModal();
            if (!this.teachers.length) {
                this.run(async () => { this.teachers = (await TeachersApi.get('', { mode: 'pick', branch_id: this.branchId })).items; }, false);
            }
        },

        async add() {
            const done = await this.run(async () => {
                await TeachersApi.post('/reserves', { branch_id: this.branchId, teacher_id: Number(this.teacherId), weekday: this.slot.day.n, period_id: this.slot.period.id });
                await this.fetchRoster();
            }, 'أضيف المعلم إلى الاحتياط.');
            if (done) { this.$refs.add.close(); }
        },

        end() {
            this.$refs.end.close();
            this.run(async () => {
                await TeachersApi.post('/reserves/' + this.ending.id + '/end');
                await this.fetchRoster();
            }, 'أُنهي الاحتياط.');
        },
    };
};
</script>
@endpush
