@extends('teachers._layout', ['active' => 'attendance'])
@section('title', 'حضور المعلمين')

@push('head')
<style>
    .statuses { border: 0; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 4px 12px; min-width: 240px; }
    .vh { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
</style>
@endpush

@section('content')
<div x-data="pageFn()" @beforeunload.window="if (dirty) { $event.preventDefault(); $event.returnValue = ''; }">
    @include('teachers._messages')
    @include('partials.page-guide', ['key' => 'teachers.attendance', 'steps' => [
        'اختر اليوم.',
        'حدد حالة كل معلم، أو اضغط «الباقون حاضرون» بعد تسجيل الغائبين.',
        'احفظ الحضور.',
        'إذا كان للغائبين حصص فانتقل إلى تكليف البدلاء.',
    ]])

    <div class="subtabs" role="tablist">
        <button type="button" role="tab" :aria-selected="tab === 'day'" @click="tab = 'day'">حضور اليوم</button>
        <button type="button" role="tab" :aria-selected="tab === 'month'" :disabled="busy" @click="showMonth()">كشف الشهر</button>
    </div>

    <div class="card filters">
        @if ($branches->count() > 1)
            <label>الفرع
                <select :value="branchId" :disabled="busy" @change="changeBranch($event.target)">
                    <option value="">اختر الفرع</option>
                    @foreach ($branches as $branch)
                        <option value="{{ $branch->id }}" @selected($branch->id === $branchId)>{{ $branch->name }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <label x-show="tab === 'day'">اليوم
            <input type="date" :value="date" max="{{ now()->toDateString() }}" :disabled="busy" @change.debounce.600ms="changeDay($event.target)">
        </label>
        <label x-show="tab === 'month'" x-cloak>الشهر
            <input type="month" :value="month" :disabled="busy" @change.debounce.600ms="changeMonth($event.target)">
        </label>
        <a class="btn sec" target="_blank" x-show="tab === 'month' && branchId" x-cloak :href="'/teachers/attendance/print' + TeachersApi.query({ branch_id: branchId, month: month })">طباعة كشف الشهر</a>
    </div>

    <p class="empty" x-show="!branchId" x-cloak>اختر الفرع لعرض الحضور.</p>
    <p class="empty" x-show="busy" x-cloak>جارٍ التحميل...</p>

    <div x-show="tab === 'day'">
        <div class="msg warn" role="status" x-show="loaded && !recordable" x-cloak x-text="why"></div>
        <div class="msg info" x-show="loaded && !dirty && awayLessons > 0" x-cloak>
            <span x-text="'حصص المعلمين الغائبين في هذا اليوم: ' + awayLessons + '.'"></span>
            <a :href="'/teachers/substitutions' + TeachersApi.query({ branch_id: branchId, date: date })">تكليف البدلاء</a>
        </div>
        <p class="empty" x-show="loaded && rows.length === 0" x-cloak>لا يوجد معلمون في الفرع في هذا التاريخ.</p>

        <div x-show="loaded && rows.length > 0" x-cloak>
            <div class="bar card">
                <span class="small" x-text="'المعلمون: ' + rows.length + '، دون حالة: ' + rows.filter(r => !r.status).length"></span>
                <span class="actions">
                    <button type="button" class="btn sec" :disabled="busy || !recordable" @click="restPresent()">الباقون حاضرون</button>
                    <button type="button" class="btn" :disabled="busy || !recordable || !dirty" @click="save()">حفظ الحضور</button>
                </span>
            </div>
            <div class="wrap">
                <table>
                    <thead><tr><th>المعلم</th><th class="num">حصص اليوم</th><th>الحالة</th><th>دقائق التأخير</th><th>ملاحظات</th></tr></thead>
                    <tbody>
                        <template x-for="row in rows" :key="row.teacher.id">
                            <tr>
                                <td><span x-text="row.teacher.full_name"></span><div class="small ltr" x-text="row.teacher.file_number"></div></td>
                                <td class="num" x-text="row.lessons"></td>
                                <td>
                                    <fieldset class="statuses" :disabled="!recordable">
                                        <legend class="vh" x-text="'حالة ' + row.teacher.full_name"></legend>
                                        <template x-for="(label, code) in statuses" :key="code">
                                            <label class="check">
                                                <input type="radio" :name="'status-' + row.teacher.id" :value="code" x-model="row.status">
                                                <span x-text="label"></span>
                                            </label>
                                        </template>
                                    </fieldset>
                                </td>
                                <td><input type="number" min="0" max="600" style="width: 90px" x-show="row.status === 'LATE'" x-model="row.late_minutes" :disabled="!recordable" :aria-label="'دقائق تأخير ' + row.teacher.full_name"></td>
                                <td><input type="text" maxlength="500" x-model="row.notes" :disabled="!recordable" :aria-label="'ملاحظات ' + row.teacher.full_name"></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div x-show="tab === 'month'" x-cloak>
        <p class="empty" x-show="sheet && sheet.rows.length === 0">لا يوجد معلمون في الفرع في هذا الشهر.</p>
        <p class="small" x-show="sheet && sheet.rows.length > 0">
            <template x-for="(label, code) in statuses" :key="code"><span x-text="marks[code] + ' = ' + label + '  '" style="margin-inline-end: 12px"></span></template>
        </p>
        <div class="wrap" x-show="sheet && sheet.rows.length > 0">
            <table>
                <thead>
                    <tr>
                        <th>المعلم</th>
                        <template x-for="day in (sheet ? sheet.days : [])" :key="day.date"><th class="num" :title="TeachersApi.isolate(day.label + ' ' + day.date)" x-text="Number(day.date.slice(8))"></th></template>
                        <template x-for="(label, code) in statuses" :key="code"><th class="num" x-text="label"></th></template>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="row in (sheet ? sheet.rows : [])" :key="row.teacher.id">
                        <tr>
                            <td x-text="row.teacher.full_name"></td>
                            <template x-for="day in (sheet ? sheet.days : [])" :key="day.date"><td class="num" x-text="marks[row.marks[day.date]] || ''"></td></template>
                            <template x-for="(label, code) in statuses" :key="code"><td class="num" x-text="row.totals[code]"></td></template>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </div>

    <dialog x-ref="discard" aria-labelledby="discard-title">
        <h2 id="discard-title">تغييرات غير محفوظة</h2>
        <p>ستضيع الحالات التي لم تحفظ. هل تتابع؟</p>
        <div class="foot">
            <button type="button" class="btn bad" @click="discard()">متابعة دون حفظ</button>
            <button type="button" class="btn sec" @click="$refs.discard.close()">البقاء في اليوم</button>
        </div>
    </dialog>
</div>
@endsection

@push('scripts')
<script>
window.pageFn = function () {
    return {
        ...teachersPage(),
        tab: 'day',
        branchId: @js($branchId),
        date: @js($date),
        month: @js(substr($date, 0, 7)),
        statuses: @js(config('teachers.attendance_statuses')),
        away: @js(config('teachers.away_statuses')),
        marks: @js($marks),
        rows: [], saved: '[]', awayLessons: 0, recordable: false, why: '', loaded: false, sheet: null, pending: null,

        init() { this.load(); },

        get dirty() { return this.snapshot() !== this.saved; },

        /* every row, so a note typed before a status is chosen still counts as unsaved */
        snapshot() { return JSON.stringify(this.rows.map(r => [r.status, r.status === 'LATE' ? Number(r.late_minutes || 0) : 0, (r.notes || '').trim()])); },

        values() {
            return this.rows.filter(r => r.status).map(r => ({
                teacher_id: r.teacher.id, status: r.status,
                late_minutes: r.status === 'LATE' ? Number(r.late_minutes || 0) : 0,
                notes: (r.notes || '').trim() || null,
            }));
        },

        async fetchDay() {
            const data = await TeachersApi.get('/attendance', { branch_id: this.branchId, date: this.date });
            this.rows = data.items.map(r => ({ ...r, status: r.status || '', notes: r.notes || '' }));
            this.saved = this.snapshot();
            this.awayLessons = data.items.reduce((sum, r) => sum + (this.away.includes(r.status) ? r.lessons : 0), 0);
            this.recordable = data.recordable;
            this.why = data.why || '';
            this.loaded = true;
        },

        load() {
            this.loaded = false; this.rows = []; this.saved = '[]'; this.sheet = null;
            if (!this.branchId) { return; }
            this.run(async () => {
                if (this.tab === 'month') { await this.fetchMonth(); }
                await this.fetchDay();
            }, false);
        },

        async fetchMonth() { this.sheet = await TeachersApi.get('/attendance/month', { branch_id: this.branchId, month: this.month }); },

        showMonth() {
            this.tab = 'month';
            if (this.branchId) { this.run(() => this.fetchMonth(), false); }
        },

        changeMonth(input) {
            if (!input.value || this.busy) { input.value = this.month; return; }
            this.month = input.value; this.sheet = null;
            this.showMonth();
        },

        /* a change that would drop unsaved marks asks first; the control shows the old value until then */
        guard(change) {
            if (!this.dirty) { change(); return false; }
            this.pending = change;
            this.$refs.discard.showModal();
            return true;
        },

        discard() {
            this.$refs.discard.close();
            if (this.pending) { this.pending(); this.pending = null; }
        },

        changeDay(input) {
            const value = input.value;
            if (!value || this.busy) { input.value = this.date; return; }
            if (this.guard(() => { this.date = value; this.load(); })) { input.value = this.date; }
        },

        changeBranch(input) {
            const value = input.value ? Number(input.value) : null;
            if (this.guard(() => { this.branchId = value; this.load(); })) { input.value = this.branchId || ''; }
        },

        restPresent() { this.rows.forEach(r => { if (!r.status) { r.status = 'PRESENT'; } }); },

        save() {
            // only rows with a status are sent; a note on another row would vanish on reload
            if (this.rows.some(r => !r.status && (r.notes || '').trim())) {
                this.notice = ''; this.error = 'اختر حالة لكل معلم كتبت له ملاحظة.'; window.scrollTo(0, 0);
                return;
            }
            this.run(async () => {
                await TeachersApi.post('/attendance', { branch_id: this.branchId, date: this.date, items: this.values() });
                this.sheet = null;
                await this.fetchDay();
            }, 'حُفظ الحضور.');
        },
    };
};
</script>
@endpush
