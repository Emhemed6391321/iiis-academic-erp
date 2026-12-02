<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>الرصد بالطالب</title>
    <style>
        [x-cloak] { display: none !important; }
        * { box-sizing: border-box; }
        body { font-family: Cairo, Tahoma, Arial, sans-serif; background: #f1f5f9; color: #0f172a; margin: 0; line-height: 1.6; }
        .page { max-width: 1100px; margin: 0 auto; padding: 16px; }
        .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; margin-bottom: 12px; }
        h1 { font-size: 20px; margin: 0; color: #14268d; }
        .card { background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
        .meta { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 6px 16px; font-size: 14px; }
        .meta b { color: #475569; font-weight: 600; }
        .badge { display: inline-block; padding: 1px 10px; border-radius: 999px; font-size: 12px; border: 1px solid #94a3b8; background: #f8fafc; }
        .badge.ok { border-color: #16a34a; background: #f0fdf4; color: #166534; }
        .badge.warn { border-color: #d97706; background: #fffbeb; color: #92400e; }
        .badge.bad { border-color: #dc2626; background: #fef2f2; color: #991b1b; }
        .msg { padding: 8px 12px; border-radius: 8px; margin-bottom: 10px; font-size: 14px; }
        .msg.err { background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; }
        .msg.info { background: #eff6ff; border: 1px solid #93c5fd; color: #1e3a8a; }
        .msg.okm { background: #f0fdf4; border: 1px solid #86efac; color: #166534; }
        .wrap { overflow-x: auto; }
        table { border-collapse: collapse; width: 100%; background: #fff; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: right; font-size: 14px; vertical-align: middle; }
        th { background: #e2e8f0; color: #334155; white-space: nowrap; }
        td.num { text-align: center; }
        input.val { width: 90px; padding: 5px 6px; font-size: 15px; border: 1px solid #94a3b8; border-radius: 6px; text-align: center; direction: ltr; }
        input.val:disabled, select:disabled { background: #f1f5f9; color: #64748b; }
        select { padding: 5px; border: 1px solid #94a3b8; border-radius: 6px; font-size: 14px; background: #fff; }
        tr.dirty td { background: #fffbeb; }
        tr.conflict td { background: #fee2e2; }
        tr.excluded td { color: #94a3b8; }
        .cellmsg { font-size: 12px; color: #b91c1c; display: block; }
        button.btn { padding: 7px 16px; border-radius: 8px; border: 1px solid #14268d; background: #14268d; color: #fff; font-size: 14px; cursor: pointer; }
        button.btn.sec { background: #fff; color: #14268d; }
        button.btn:disabled { opacity: .5; cursor: not-allowed; }
        .small { font-size: 12px; color: #64748b; }
    </style>
    @include('partials.service-page')
</head>
<body>
<div class="page" x-data="marksByStudentPage({{ (int) $enrollmentId }})" x-init="restoreState(); load()">
    <div class="bar">
        <h1>الرصد بالطالب</h1>
        <div>
            @include('partials.back-link', ['href' => '/marks/sheets', 'label' => 'العودة إلى كشوف الرصد'])
        </div>
    </div>
    @include('partials.page-guide', ['key' => 'marks.by-student', 'steps' => [
        'تأكد من اسم الطالب ورقمه الأكاديمي وعدّاد الغياب في أعلى الصفحة.',
        'اختر فترة الرصد أو اكتب اسم المقرر لتضييق الجدول.',
        'اختر الحالة واكتب الدرجة في خانة كل مقرر.',
        'تُحفظ الدرجة بعد توقفك عن الكتابة لحظة، أو اضغط Enter، أو «حفظ الآن».',
    ], 'tips' => [
        'الخانة المعلَّمة بالأحمر مرفوضة: صحّح قيمتها ثم احفظ.',
        'المقرر الذي عليه «الفترة مغلقة» لا تُعدَّل درجته.',
    ]])

    <noscript><div class="msg err">يلزم تفعيل جافاسكربت لاستخدام شاشة الرصد.</div></noscript>

    <div class="msg info" x-show="loading">جارٍ تحميل درجات الطالب...</div>
    <div class="msg err" x-show="errorMessage" x-text="errorMessage"></div>
    <div class="msg okm" x-show="notice" x-text="notice"></div>

    <div class="card" id="student-header">
        <div class="meta">
            <div><b>الطالب:</b> <span x-text="student.student_name || '...'"></span></div>
            <div><b>الرقم الأكاديمي:</b> <span x-text="student.academic_number || '-'"></span></div>
            <div><b>المرحلة:</b> <span x-text="student.level_name || '-'"></span></div>
            <div><b>القسم:</b> <span x-text="student.department_name || '-'"></span></div>
            <div><b>أيام الغياب بدون عذر:</b> <span class="badge" :class="blockingReached() ? 'bad' : 'ok'" x-text="absence.unexcused"></span>
                <span class="small" x-show="absence.limit !== null && absence.limit !== undefined" x-text="'من حد ' + absence.limit + ' أيام'"></span></div>
            <div><b>أيام الغياب بعذر:</b> <span class="badge" x-text="absence.excused"></span></div>
            <div><b>غياب الامتحانات بدون عذر:</b> <span class="badge" x-text="examAbsences.unexcused"></span></div>
            <div><b>غياب الامتحانات بعذر:</b> <span class="badge" x-text="examAbsences.excused"></span></div>
        </div>
        <div class="small" style="margin-top:6px">عدّاد الغياب المانع يُحتسب بأيام الغياب بدون عذر من سجل الحضور خلال العام الدراسي؛ أما «غياب الامتحانات» فهو عدد خانات المقررات المرصودة غياباً وهو للاطلاع فقط. ويحدد النظام الأثر من القواعد المعتمدة.</div>
    </div>

    <div class="card">
        <div class="bar">
            <div class="small">
                <label>فترة الرصد:
                    <select x-model="periodFilter" @change="saveState(); load()">
                        <option value="">كل الفترات</option>
                        <template x-for="p in periods" :key="p">
                            <option :value="p" x-text="periodLabel(p)"></option>
                        </template>
                    </select>
                </label>
                <label>المقرر:
                    <input type="text" x-model="search" @input="saveState()" placeholder="اسم المقرر">
                </label>
                <span x-show="dirtyCount() > 0" x-text="'تعديلات لم تُحفظ: ' + dirtyCount()"></span>
                <span x-show="dirtyCount() === 0 && savedAt" x-text="'آخر حفظ: ' + savedAt"></span>
            </div>
            <div>
                <button type="button" class="btn sec" @click="load()" :disabled="saving">تحديث</button>
                <button type="button" class="btn" @click="save()" :disabled="saving || pendingCount() === 0" x-text="saving ? 'جارٍ الحفظ...' : 'حفظ الآن'"></button>
            </div>
        </div>

        <div class="wrap">
            <table id="student-grid">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>المقرر</th>
                        <th>فترة الرصد</th>
                        <th>الدور</th>
                        <th>الحالة</th>
                        <th>الدرجة</th>
                        <th>الحد الأعلى</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="(cell, idx) in visibleCells" :key="cell.mark_id">
                        <tr :class="{ dirty: cell.dirty && !cell.bad, conflict: cell.conflict || cell.bad, excluded: cell.roster_state !== 'ACTIVE' }">
                            <td class="num" x-text="idx + 1"></td>
                            <td>
                                <span x-text="cell.subject_name || '-'"></span>
                                <span class="badge" x-show="!cell.is_required">غير مطلوب</span>
                                <span class="badge warn" x-show="cell.roster_state !== 'ACTIVE'">خارج الكشف</span>
                                <span class="badge bad" x-show="!cell.period_open">الفترة مغلقة</span>
                                <span class="cellmsg" x-show="cell.message" x-text="cell.message"></span>
                            </td>
                            <td x-text="periodLabel(cell.period_key)"></td>
                            <td x-text="roundLabel(cell.round)"></td>
                            <td>
                                <select x-model="cell.status" :disabled="!cell.editable" @change="onStatus(cell)">
                                    <option value="VALUE">درجة</option>
                                    <option value="EMPTY">فارغة</option>
                                    <option value="ABSENT_EXCUSED">غائب بعذر</option>
                                    <option value="ABSENT_UNEXCUSED">غائب بدون عذر</option>
                                    <option value="CHEATING">غش</option>
                                </select>
                            </td>
                            <td class="num">
                                <input class="val" type="text" inputmode="decimal" autocomplete="off"
                                       x-model="cell.input" :disabled="!cell.editable || (cell.status !== 'VALUE' && cell.status !== 'EMPTY')"
                                       @input="onInput(cell)" @change="onCommit(cell)" @keydown.enter.prevent="onCommit(cell); save()">
                            </td>
                            <td class="num" x-text="cell.max_value === null ? '-' : cell.max_value"></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
        <div class="small" style="margin-top:6px" x-show="!loading && cells.length === 0 && subjects.length === 0">لا توجد مقررات لهذا الطالب في قواعد العام الدراسي.</div>
        <div id="subjects-without-sheet" x-show="!loading && (withoutCells().length > 0 || refused.length > 0)" style="margin-top:12px">
            <div class="msg info" style="margin-bottom:6px">مقررات الطالب التي لا توجد لها خانة رصد الآن. تُضاف تلقائياً عند فتح فترة الرصد.</div>
            <table>
                <thead><tr><th>المقرر</th><th>السبب</th></tr></thead>
                <tbody>
                    <template x-for="r in refused" :key="'r' + r.subject_name + r.period_key">
                        <tr><td x-text="(r.subject_name || '-') + ' - ' + periodLabel(r.period_key)"></td><td x-text="r.message"></td></tr>
                    </template>
                    <template x-for="s in withoutCells()" :key="'s' + s.subject_id">
                        <tr x-show="!refused.some(r => r.subject_name === s.subject_name)"><td x-text="s.subject_name"></td><td>لم يُفتح كشف لهذا المقرر بعد.</td></tr>
                    </template>
                </tbody>
            </table>
        </div>
        <div class="small" style="margin-top:8px">تُحفظ الخانات الصحيحة وتبقى المرفوضة معلَّمة بسببها لتصحّحها. يُحفظ التعديل تلقائياً بعد توقفك عن الكتابة لحظة.</div>
        <div class="small" style="margin-top:4px">اختصارات: غ غائب بدون عذر، ع غائب بعذر، غش غش.</div>
    </div>
</div>

<script>
function marksByStudentPage(enrollmentId) {
    const PERIODS = {
        S1_COURSEWORK: 'أعمال الفصل الأول', S1_EXAM: 'امتحان الفصل الأول', S2_COURSEWORK: 'أعمال الفصل الثاني', S2_EXAM: 'امتحان الفصل الثاني',
        P1_COURSEWORK: 'الفترة الأولى', P2_COURSEWORK: 'الفترة الثانية', DIPLOMA_FINAL: 'امتحان الدبلوم', SECOND_ROUND: 'الدور الثاني',
        SECOND_ROUND_DIPLOMA: 'الدور الثاني للدبلوم'
    };
    const ROUNDS = { FIRST: 'الدور الأول', SECOND: 'الدور الثاني', SPECIAL: 'امتحان خاص', SUPPLEMENTARY: 'امتحان تكميلي' };
    const HEADERS = { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };

    return {
        id: enrollmentId,
        loading: false,
        saving: false,
        errorMessage: '',
        notice: '',
        savedAt: '',
        student: {},
        absence: { unexcused: 0, excused: 0, blocking: 0, limit: null },
        examAbsences: { unexcused: 0, excused: 0 },
        blockingReached() {
            const l = this.absence.limit;
            return (l === null || l === undefined) ? this.absence.unexcused > 0 : this.absence.unexcused >= l;
        },
        periods: [],
        periodFilter: '',
        search: '',
        get visibleCells() {
            const q = this.search.trim().toLowerCase();
            return q ? this.cells.filter(c => String(c.subject_name || '').toLowerCase().includes(q)) : this.cells;
        },
        restoreState() {
            const f = PageState.restore('marks.by-student', { period: '', q: '' });
            this.periodFilter = f.period; this.search = f.q;
        },
        saveState() { PageState.save('marks.by-student', { period: this.periodFilter, q: this.search }); },
        cells: [],
        subjects: [],
        refused: [],
        prepared: false,
        timer: null,

        periodLabel(key) { return PERIODS[key] || '...'; },
        roundLabel(key) { return ROUNDS[key] || '...'; },
        // refused cells stay dirty (they are not saved) but are not sent again until the clerk edits them
        dirtyCount() { return this.cells.filter(c => c.dirty).length; },
        pendingCount() { return this.cells.filter(c => c.dirty && !c.bad).length; },

        decorate(c) {
            return Object.assign({}, c, {
                input: c.value === null || c.value === undefined ? '' : String(c.value),
                dirty: false, conflict: false, bad: false, message: ''
            });
        },

        async load() {
            if (this.pendingCount() > 0 && !this.saving) { await this.save(); }
            if (this.cells.some(c => c.bad) && !confirm('توجد خانات مرفوضة لم تُحفظ وستضيع قيمها عند التحديث. متابعة؟')) { return; }
            this.loading = true;
            this.errorMessage = '';
            let missing = 0;
            try {
                const q = this.periodFilter ? '?period=' + encodeURIComponent(this.periodFilter) : '';
                const res = await fetch(`/api/v1/marks/by-student/${this.id}${q}`, { headers: HEADERS, credentials: 'same-origin' });
                const body = await res.json().catch(() => ({}));
                if (!res.ok) { this.errorMessage = this.explain(res.status, body); return; }
                this.student = body.data.enrollment;
                this.absence = body.data.absence; this.examAbsences = body.data.exam_absences;
                if (!this.periodFilter) { this.periods = body.data.periods; }
                this.cells = body.data.cells.map(c => this.decorate(c));
                this.subjects = body.data.subjects || [];
                missing = body.data.missing || 0;
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. تحقق من الشبكة ثم أعد المحاولة.';
            } finally {
                this.loading = false;
            }
            // once per page: open the student's missing sheets of open periods, then show them
            if (missing > 0 && !this.prepared) {
                this.prepared = true;
                await this.prepare();
            }
        },
        async prepare() {
            this.loading = true;
            let added = 0;
            try {
                const res = await fetch(`/api/v1/marks/by-student/${this.id}/prepare`, { method: 'POST', headers: HEADERS, credentials: 'same-origin' });
                const body = await res.json().catch(() => ({}));
                if (!res.ok) { this.errorMessage = this.explain(res.status, body); return; }
                added = body.data.added;
                this.refused = body.data.refused || [];
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. تحقق من الشبكة ثم أعد المحاولة.';
            } finally {
                this.loading = false;
            }
            if (added > 0) { await this.load(); }
        },
        // courses of the student with no cell on the screen yet
        withoutCells() { return this.subjects.filter(s => !s.has_cells); },

        onInput(cell) {
            cell.dirty = true; cell.conflict = false; cell.bad = false; cell.message = '';
            // typing in an empty cell makes it a mark, as on the sheet page
            if (cell.status === 'EMPTY' && String(cell.input === null || cell.input === undefined ? '' : cell.input).trim() !== '') { cell.status = 'VALUE'; }
            if (cell.status === 'VALUE' && ['غ', 'ع', 'غش'].includes(String(cell.input).trim())) { return; }
            this.schedule();
        },
        // typed codes set the status; applied on commit (blur, Tab, Enter) so that the ghain of the cheating code is not taken for the lone absence code
        onCommit(cell) {
            if (cell.status !== 'VALUE') { return; }
            const code = ({ 'غ': 'ABSENT_UNEXCUSED', 'ع': 'ABSENT_EXCUSED', 'غش': 'CHEATING' })[String(cell.input === null || cell.input === undefined ? '' : cell.input).trim()];
            if (!code) { return; }
            cell.status = code;
            this.onStatus(cell);
        },
        onStatus(cell) {
            if (cell.status !== 'VALUE') { cell.input = ''; }
            this.onInput(cell);
        },
        schedule() {
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.save(), 1500);
        },

        payloadFor(cell) {
            const out = { mark_id: cell.mark_id, status: cell.status, expected_version: cell.version };
            if (cell.status === 'VALUE') {
                const v = String(cell.input === null || cell.input === undefined ? '' : cell.input).trim().replace(',', '.');
                // a cleared mark goes back to an empty cell
                if (v === '') { out.status = 'EMPTY'; } else { out.value = v; }
            }
            return out;
        },

        async save() {
            clearTimeout(this.timer);
            const dirty = this.cells.filter(c => c.dirty && !c.bad && c.editable);
            if (this.saving || dirty.length === 0) { return; }
            this.saving = true;
            this.errorMessage = '';
            this.notice = '';
            const sent = dirty.map(c => ({ c: c, input: c.input, status: c.status }));
            try {
                const res = await fetch('/api/v1/marks/by-student', {
                    method: 'POST', headers: HEADERS, credentials: 'same-origin',
                    body: JSON.stringify({ enrollment_id: this.id, batch_uuid: this.uuid(), cells: dirty.map(c => this.payloadFor(c)) })
                });
                const body = await res.json().catch(() => ({}));
                if (res.ok) {
                    const versions = {};
                    body.data.cells.forEach(c => { versions[c.mark_id] = c.version; });
                    const refused = {};
                    (body.data.refused || []).forEach(r => { refused[r.mark_id] = r; });
                    // a cell edited while the request was in flight stays dirty and is saved again
                    let again = false;
                    sent.forEach(x => {
                        const r = refused[x.c.mark_id];
                        if (r) {
                            // refused: the typed value stays in the input, marked with the server's reason
                            x.c.bad = true; x.c.message = r.message || 'رُفضت هذه الخانة.';
                            if (r.code === 'version_conflict') {
                                x.c.version = r.server_version; x.c.conflict = true;
                            }
                            return;
                        }
                        x.c.version = versions[x.c.mark_id] || x.c.version;
                        if (x.c.input === x.input && x.c.status === x.status) { x.c.dirty = false; x.c.message = ''; x.c.bad = false; } else { again = true; }
                    });
                    if (again) { this.schedule(); }
                    const nRefused = Object.keys(refused).length;
                    if (nRefused === 0) {
                        this.savedAt = new Date().toLocaleTimeString('ar-LY');
                        this.notice = 'تم حفظ الدرجات.';
                    } else {
                        this.notice = 'حُفظت ' + body.data.saved + ' خانة، ورُفضت ' + nRefused + '.';
                    }
                    await this.refreshAbsence();
                } else if (res.status === 409) {
                    this.applyConflicts(body);
                } else if (res.status === 422 && body.errors && body.errors.cells) {
                    body.errors.cells.forEach(e => {
                        const cell = this.cells.find(c => c.mark_id === e.mark_id);
                        if (cell) { cell.message = e.message; }
                    });
                    this.errorMessage = body.message || 'تعذّر الحفظ، راجع الخانات المعلَّمة.';
                } else if (res.status === 503) {
                    this.errorMessage = body.message || 'النظام مشغول حالياً. ستُعاد محاولة الحفظ بعد لحظات.';
                    this.timer = setTimeout(() => this.save(), 3000);
                } else {
                    this.errorMessage = this.explain(res.status, body);
                }
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. تعديلاتك ما زالت على الشاشة وسيُعاد الحفظ عند عودة الاتصال.';
                this.timer = setTimeout(() => this.save(), 5000);
            } finally {
                this.saving = false;
            }
        },

        applyConflicts(body) {
            const list = (body.errors && body.errors.conflicts) || [];
            list.forEach(s => {
                const cell = this.cells.find(c => c.mark_id === s.mark_id);
                if (!cell) { return; }
                cell.version = s.server_version;
                cell.status = s.server_status;
                cell.value = s.server_value;
                cell.input = s.server_value === null || s.server_value === undefined ? '' : String(s.server_value);
                cell.dirty = false;
                cell.conflict = true;
                const who = s.updated_by && s.updated_by.name ? ' (بواسطة ' + s.updated_by.name + ')' : '';
                cell.message = 'عدّلها مستخدم آخر' + who + '. القيمة الحالية ظاهرة الآن، أعد إدخال تعديلك إن لزم.';
            });
            this.errorMessage = 'لم يُحفظ شيء: عُدّلت بعض الخانات من مستخدم آخر. الخانات المعلَّمة بالأحمر حُدّثت بقيمها الحالية.';
        },

        async refreshAbsence() {
            try {
                const res = await fetch(`/api/v1/marks/by-student/${this.id}`, { headers: HEADERS, credentials: 'same-origin' });
                if (!res.ok) { return; }
                const body = await res.json();
                this.absence = body.data.absence; this.examAbsences = body.data.exam_absences;
            } catch (e) { /* the counter is a convenience; the save already succeeded */ }
        },

        explain(status, body) {
            if (status === 423) { return body.message || 'هذه الوحدة أو هذا الكشف مغلق حالياً.'; }
            if (status === 403) { return 'ليست لديك صلاحية لهذا الإجراء.'; }
            if (status === 404) { return 'الطالب غير موجود أو لا يتبع فرعك.'; }
            if (status === 401) { return 'انتهت الجلسة، سجّل الدخول من جديد.'; }
            return body.message || 'حدث خطأ غير متوقع، أعد المحاولة.';
        },

        uuid() {
            if (window.crypto && crypto.randomUUID) { return crypto.randomUUID(); }
            return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, ch => {
                const r = Math.random() * 16 | 0;
                return (ch === 'x' ? r : (r & 0x3 | 0x8)).toString(16);
            });
        }
    };
}
window.addEventListener('beforeunload', function (e) {
    const root = document.querySelector('[x-data^="marksByStudentPage"]');
    if (root && root._x_dataStack && root._x_dataStack[0].dirtyCount && root._x_dataStack[0].dirtyCount() > 0) {
        e.preventDefault(); e.returnValue = '';
    }
});
</script>
<script defer src="{{ asset('js/alpine.min.js') }}" onerror="this.onerror=null;this.src='https://cdn.jsdelivr.net/npm/alpinejs@3.14.1/dist/cdn.min.js'"></script>
</body>
</html>
