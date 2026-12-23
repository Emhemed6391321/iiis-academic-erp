@extends('teachers._layout', ['active' => 'settings'])
@section('title', 'إعدادات شؤون المعلمين')

@section('content')
<div x-data="pageFn()">
    @include('teachers._messages')
    @include('partials.page-guide', ['key' => 'teachers.settings', 'steps' => array_merge(
        $settings ? ['اضبط النصاب واستقبال طلبات النقل ثم احفظ.'] : [],
        $canPeriods ? ['اختر الفرع واكتب بداية كل حصة ونهايتها.', 'ألغ تفعيل الحصة التي لم تعد تُستعمل.', 'احفظ الأوقات.'] : ['تسري الإعدادات على كل الفروع.', 'اكتب سبب التعديل ليظهر في سجل التدقيق.'],
    )])

    @if ($settings)
        <form class="card" @submit.prevent="saveSettings()">
            <h2>الإعدادات العامة</h2>
            <div class="grid2">
                <label>النصاب الأسبوعي العام (حصة)
                    <input type="number" min="1" max="40" required x-model.number="form.default_weekly_quota">
                </label>
                <label class="check">
                    <input type="checkbox" x-model="form.transfer_window_open">
                    استقبال طلبات النقل من الفروع
                </label>
                <label class="wide">سبب التعديل (اختياري)
                    <textarea maxlength="500" x-model="form.reason"></textarea>
                </label>
            </div>
            <p class="small">يسري النصاب العام على كل معلم لم يُحدد له نصاب في ملفه. عند إيقاف طلبات النقل لا تستطيع الفروع طلب نقل جديد.</p>
            <button type="submit" class="btn" :disabled="busy">حفظ الإعدادات</button>
        </form>
    @endif

    @if ($canPeriods)
        <div class="card">
            <h2>أوقات الحصص</h2>
            @if (auth()->user()->hasGlobalAccessScope())
                <div class="filters">
                    <label>الفرع
                        <select x-model="branchId" :disabled="busy" @change="loadPeriods()">
                            <option value="">اختر الفرع</option>
                            @foreach ($branches as $branch)
                                <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
            @endif
            <div class="empty" x-show="! branchId">اختر الفرع لعرض أوقات حصصه.</div>
            <div class="empty" x-show="branchId && busy && periods === null">جارٍ التحميل…</div>
            <template x-if="periods !== null">
                <form @submit.prevent="savePeriods()">
                    <div class="empty" x-show="! periods.length">لا توجد حصص لهذا الفرع. أضف الحصة الأولى.</div>
                    <div class="wrap" x-show="periods.length">
                        <table>
                            <thead><tr><th class="num">الحصة</th><th>تبدأ</th><th>تنتهي</th><th>مفعلة</th><th></th></tr></thead>
                            <tbody>
                                <template x-for="(period, i) in periods" :key="period.period_no">
                                    <tr>
                                        <td class="num" x-text="period.period_no"></td>
                                        <td><input type="time" required x-model="period.start_time" :disabled="! canEdit" :aria-label="'بداية الحصة ' + period.period_no"></td>
                                        <td><input type="time" required x-model="period.end_time" :disabled="! canEdit" :aria-label="'نهاية الحصة ' + period.period_no"></td>
                                        <td><input type="checkbox" x-model="period.is_active" :disabled="! canEdit" :aria-label="'تفعيل الحصة ' + period.period_no"></td>
                                        <td><button type="button" class="btn sec sm" x-show="period.added" @click="periods.splice(i, 1)">إزالة</button></td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                    <div class="row-actions" x-show="canEdit">
                        <button type="button" class="btn sec" @click="addPeriod()" :disabled="nextNumber() > 12">إضافة حصة</button>
                        <button type="submit" class="btn" :disabled="busy || ! periods.length">حفظ الأوقات</button>
                    </div>
                </form>
            </template>
        </div>
    @endif
</div>
@endsection

@push('scripts')
<script>
    window.pageFn = function () {
        return {
            ...teachersPage(),
            form: {{ Js::from(($settings ?? []) + ['reason' => '']) }},
            branchId: @js(auth()->user()->hasGlobalAccessScope() ? '' : (string) auth()->user()->branch_id),
            canPeriods: @js($canPeriods),
            periods: null,
            canEdit: false,
            init() { if (this.canPeriods && this.branchId) { this.loadPeriods(); } },
            saveSettings() {
                return this.run(() => TeachersApi.put('/settings', this.form));
            },
            async fetchPeriods() {
                const data = await TeachersApi.get('/periods', { branch_id: this.branchId });
                this.periods = data.items;
                this.canEdit = data.can_manage;
            },
            loadPeriods() {
                this.periods = null;
                if (! this.branchId) { return; }
                return this.run(() => this.fetchPeriods(), false);
            },
            nextNumber() {
                return Math.max(0, ...(this.periods || []).map((p) => p.period_no)) + 1;
            },
            addPeriod() {
                this.periods.push({ period_no: this.nextNumber(), start_time: '', end_time: '', is_active: true, added: true });
            },
            savePeriods() {
                return this.run(async () => {
                    const items = this.periods.map((p) => ({ period_no: p.period_no, start_time: p.start_time, end_time: p.end_time, is_active: p.is_active }));
                    await TeachersApi.put('/periods', { branch_id: Number(this.branchId), items });
                    await this.fetchPeriods();
                }, 'حُفظت أوقات الحصص.');
            },
        };
    };
</script>
@endpush
