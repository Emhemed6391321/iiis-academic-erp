@extends('teachers._layout', ['active' => 'timetable'])

@section('title', 'جداول الحصص')

@section('content')
<div x-data="pageFn()">
    @include('teachers._messages')
    @include('partials.page-guide', ['key' => 'teachers.timetable', 'steps' => [
        'اختر الفرع ثم الفصل.',
        'اضغط «إضافة» في الخانة الفارغة واختر المقرر والمعلم.',
        'لتغيير حصة أنهِها ثم أضف غيرها.',
        'اطبع جدول الفصل أو المعلم أو كل فصول المعهد.',
    ]])

    <div class="subtabs" role="tablist">
        <button type="button" role="tab" :aria-selected="view === 'class'" @click="setView('class')">جدول فصل</button>
        <button type="button" role="tab" :aria-selected="view === 'teacher'" @click="setView('teacher')">جدول معلم</button>
    </div>

    <div class="card filters">
        <label x-show="boot.branches.length > 1">الفرع
            <select x-model.number="branchId" @change="targetId = null; load()" :disabled="busy">
                <template x-for="b in boot.branches" :key="b.id"><option :value="b.id" :selected="b.id === branchId" x-text="b.name"></option></template>
            </select>
        </label>
        <label>العام الدراسي
            <select x-model.number="yearId" @change="targetId = null; load()" :disabled="busy">
                <template x-for="y in boot.years" :key="y.id"><option :value="y.id" :selected="y.id === yearId" x-text="y.name"></option></template>
            </select>
        </label>
        <label><span x-text="view === 'class' ? 'الفصل' : 'المعلم'"></span>
            <select x-model.number="targetId" @change="show()" :disabled="busy">
                <option value="">اختر</option>
                <template x-for="o in targets" :key="o.id"><option :value="o.id" :selected="o.id === targetId" x-text="o.label"></option></template>
            </select>
        </label>
        <label>الجدول كما كان بتاريخ <input type="date" x-model="date" @change.debounce.600ms="show()"></label>
    </div>

    <div class="msg warn" x-show="loaded && !hasPeriods" x-cloak>
        لم تُضبط أوقات الحصص لهذا الفرع، ولا يمكن بناء الجدول قبل ضبطها.
        <a x-show="boot.canManage" href="/teachers/settings">اضبط أوقات الحصص</a>
    </div>
    <div class="msg info" x-show="date" x-cloak>هذا جدول تاريخ سابق للعرض والطباعة. امسح التاريخ للعودة إلى الجدول الحالي وتعديله.</div>

    <div class="empty" x-show="(busy || loading) && !grid">جار التحميل...</div>
    <div class="empty" x-show="loaded && targets.length === 0" x-cloak x-text="view === 'class' ? 'لا توجد فصول. أضفها من صفحة الفصول والإسناد.' : 'لا يوجد معلمون في هذا الفرع.'"></div>
    <div class="empty" x-show="loaded && targets.length && !targetId" x-cloak>اختر لعرض الجدول.</div>

    <div class="row-actions card" x-show="loaded" x-cloak>
        <a class="btn sec" target="_blank" x-show="targetId" :href="printUrl(view)">طباعة هذا الجدول</a>
        <a class="btn sec" target="_blank" :href="printUrl('branch')">طباعة جداول كل الفصول</a>
    </div>

    <div x-show="grid" x-cloak style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-start;">
        <div class="card wrap" style="flex: 3 1 560px; min-width: 0;">
            <div class="empty" x-show="grid && grid.periods.length === 0">لا توجد حصص لعرضها.</div>
            <table class="week" x-show="grid && grid.periods.length">
                <thead>
                    <tr>
                        <th>اليوم</th>
                        <template x-for="p in (grid ? grid.periods : [])" :key="p.id">
                            <th>
                                <span x-text="'الحصة ' + p.period_no"></span>
                                <div class="small ltr" x-text="p.start_time + ' - ' + p.end_time"></div>
                                <div class="small" x-show="p.branch_id !== branchId" x-text="p.branch_name"></div>
                            </th>
                        </template>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="day in (grid ? grid.weekdays : [])" :key="day.n">
                        <tr>
                            <td x-text="day.label"></td>
                            <template x-for="p in (grid ? grid.periods : [])" :key="p.id">
                                <td>
                                    <template x-for="e in cell(day.n, p.id)" :key="e.id">
                                        <div class="lesson">
                                            <b x-text="view === 'class' ? e.course : e.class"></b>
                                            <span x-text="view === 'class' ? e.teacher : e.course"></span>
                                            <span x-show="e.branch_id !== branchId" x-text="e.branch_name"></span>
                                            <button type="button" class="btn bad sm" x-show="editable() && e.branch_id === branchId" @click="openEnd(e, day, p)">إنهاء</button>
                                        </div>
                                    </template>
                                    <button type="button" class="slot-add" x-show="canAdd(day.n, p)" @click="openSlot(day, p)"
                                        :aria-label="'إضافة حصة يوم ' + day.label + ' الحصة ' + p.period_no">إضافة</button>
                                </td>
                            </template>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <div class="card" style="flex: 1 1 220px;">
            <h3 x-text="view === 'class' ? 'مقررات الفصل' : 'إسناد المعلم'"></h3>
            <div class="small">الموزع في الجدول من المطلوب في الأسبوع.</div>
            <div class="empty" x-show="grid && grid.assignments.length === 0">
                لا يوجد إسناد. <a :href="'/teachers/classes?branch_id=' + branchId + '&year_id=' + yearId">أسند المقررات</a>
            </div>
            <template x-for="a in (grid ? grid.assignments : [])" :key="a.id">
                <div class="lesson" style="padding: 6px 0; border-top: 1px solid #e3e8ef;">
                    <b x-text="a.course"></b>
                    <span x-text="view === 'class' ? a.teacher : a.class"></span>
                    <span class="tag" :class="a.remaining === 0 ? 'ok' : 'warn'" x-text="a.scheduled + ' من ' + a.weekly_periods"></span>
                </div>
            </template>
        </div>
    </div>

    <dialog x-ref="slotDialog">
        <h2 x-text="slot ? 'إضافة حصة: ' + slot.day.label + '، الحصة ' + slot.period.period_no : 'إضافة حصة'"></h2>
        <div class="msg err" role="alert" x-show="error" x-text="error"></div>
        <div class="empty" x-show="slot && slot.items === null && !error">جار التحميل...</div>
        <div class="empty" x-show="slot && slot.items && slot.items.length === 0">لم يُسند إلى هذا الفصل أي مقرر.</div>
        <div class="wrap" x-show="slot && slot.items && slot.items.length">
            <table>
                <thead><tr><th>المقرر</th><th>المعلم</th><th class="num">المتبقي</th><th></th></tr></thead>
                <tbody>
                    <template x-for="o in (slot && slot.items ? slot.items : [])" :key="o.assignment_id">
                        <tr>
                            <td x-text="o.course"></td>
                            <td x-text="o.teacher"></td>
                            <td class="num" x-text="o.remaining"></td>
                            <td>
                                <button type="button" class="btn sm" x-show="o.free" :disabled="busy" @click="add(o)">إضافة</button>
                                <span class="small" x-show="!o.free" x-text="o.why"></span>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
        <div class="foot"><button type="button" class="btn sec" @click="$refs.slotDialog.close()">إغلاق</button></div>
    </dialog>

    <dialog x-ref="endDialog">
        <h2>إنهاء الحصة</h2>
        <div class="msg err" role="alert" x-show="error" x-text="error"></div>
        <p x-text="ending ? ending.text : ''"></p>
        <div class="msg warn">تتوقف هذه الحصة من الجدول، وتبقى الأسابيع السابقة كما هي.</div>
        <div class="foot">
            <button type="button" class="btn bad" :disabled="busy" @click="end()">تأكيد الإنهاء</button>
            <button type="button" class="btn sec" @click="$refs.endDialog.close()">إغلاق</button>
        </div>
    </dialog>
</div>
@endsection

@push('scripts')
<script>
    window.pageFn = function () {
        const boot = @js($boot);

        return {
            ...teachersPage(),
            boot: boot,
            view: boot.view,
            branchId: boot.branchId,
            yearId: boot.yearId,
            targetId: boot.targetId,
            date: '',
            loaded: false, hasPeriods: true, targets: [], grid: null, slot: null, ending: null, seq: 0, loading: false,

            init() { this.load(); },
            setView(view) {
                if (view === this.view || this.busy) { return; }
                this.view = view; this.targetId = null;
                this.load();
            },
            load() {
                this.loaded = false; this.grid = null; this.targets = []; this.seq++; this.loading = false;
                return this.run(async () => {
                    const periods = await TeachersApi.get('/periods', { branch_id: this.branchId });
                    this.hasPeriods = periods.items.some((p) => p.is_active);
                    if (this.view === 'class') {
                        const data = await TeachersApi.get('/classes', { branch_id: this.branchId, year_id: this.yearId });
                        this.targets = data.items.map((c) => ({ id: c.id, label: c.name + ' - ' + c.study_year }));
                    } else {
                        const data = await TeachersApi.get('', { mode: 'pick', branch_id: this.branchId });
                        this.targets = data.items.map((t) => ({ id: t.id, label: t.full_name + ' (' + t.file_number + ')' }));
                    }
                    this.loaded = true;
                    await this.fetchGrid();
                }, false);
            },
            async fetchGrid() {
                const seq = ++this.seq;
                const grid = this.targetId
                    ? await TeachersApi.get('/timetable', { view: this.view, id: this.targetId, branch_id: this.branchId, year_id: this.yearId, date: this.date })
                    : null;
                if (seq === this.seq) { this.grid = grid; this.loading = false; }
            },
            /* not through run(): it drops a call made while busy, and the last value chosen must win */
            async show() {
                this.grid = null; this.error = ''; this.notice = ''; this.loading = true;
                const seq = this.seq + 1;
                try { await this.fetchGrid(); } catch (e) { if (seq === this.seq) { this.error = e.message; this.loading = false; } }
            },
            cell(weekday, periodId) {
                return this.grid ? this.grid.entries.filter((e) => e.weekday === weekday && e.period_id === periodId) : [];
            },
            editable() { return !!this.grid && this.grid.can_manage && !this.date; },
            canAdd(weekday, period) {
                return this.editable() && this.view === 'class' && period.is_active && period.branch_id === this.branchId && this.cell(weekday, period.id).length === 0;
            },
            printUrl(view) {
                return '/teachers/timetable/print' + TeachersApi.query({ view: view, id: view === 'branch' ? '' : this.targetId, branch_id: this.branchId, year_id: this.yearId, date: this.date });
            },
            openSlot(day, period) {
                this.slot = { day: day, period: period, items: null };
                this.error = '';
                this.$refs.slotDialog.showModal();
                return this.run(async () => {
                    const data = await TeachersApi.get('/timetable/slot-options', { class_id: this.targetId, weekday: day.n, period_id: period.id });
                    this.slot.items = data.items;
                }, false);
            },
            add(option) {
                return this.run(async () => {
                    await TeachersApi.post('/timetable', { assignment_id: option.assignment_id, weekday: this.slot.day.n, period_id: this.slot.period.id });
                    this.$refs.slotDialog.close();
                    await this.fetchGrid();
                }, 'أُضيفت الحصة.');
            },
            openEnd(entry, day, period) {
                this.error = '';
                this.ending = { id: entry.id, text: entry.course + '، ' + entry.teacher + '، ' + entry.class + '، يوم ' + day.label + ' الحصة ' + period.period_no };
                this.$refs.endDialog.showModal();
            },
            end() {
                return this.run(async () => {
                    await TeachersApi.post('/timetable/' + this.ending.id + '/end');
                    this.$refs.endDialog.close();
                    await this.fetchGrid();
                }, 'أُنهيت الحصة.');
            },
        };
    };
</script>
@endpush
