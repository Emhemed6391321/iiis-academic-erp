<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>أرقام الجلوس</title>
    <style>
        [x-cloak] { display: none !important; }
        * { box-sizing: border-box; }
        body { font-family: var(--app-font-family); background: #f1f5f9; color: #0f172a; margin: 0; line-height: 1.6; }
        .page { max-width: 1100px; margin: 0 auto; padding: 16px; }
        .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; margin-bottom: 12px; }
        h1 { font-size: 20px; margin: 0; color: var(--primary-dark); }
        h2 { font-size: 16px; margin: 0 0 8px; color: var(--primary-dark); }
        .card { background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
        .filters { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; }
        .filters label { display: flex; flex-direction: column; font-size: 13px; color: #475569; gap: 2px; }
        select, input[type=text] { padding: 6px; border: 1px solid #94a3b8; border-radius: 6px; font-size: 14px; background: #fff; font-family: inherit; }
        input.pattern { direction: ltr; text-align: left; min-width: 260px; }
        .msg { padding: 8px 12px; border-radius: 8px; margin-bottom: 10px; font-size: 14px; }
        .msg.err { background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; }
        .msg.info { background: rgb(var(--shade-50, 239 246 255)); border: 1px solid rgb(var(--shade-300, 147 197 253)); color: rgb(var(--shade-900, 30 58 138)); }
        .msg.okm { background: #f0fdf4; border: 1px solid #86efac; color: #166534; }
        .wrap { overflow-x: auto; }
        table { border-collapse: collapse; width: 100%; background: #fff; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: right; font-size: 14px; }
        th { background: #e2e8f0; }
        td.num { text-align: center; white-space: nowrap; }
        button.btn { padding: 6px 14px; border-radius: 8px; border: 1px solid var(--primary-dark); background: var(--primary-dark); color: #fff; font-size: 14px; cursor: pointer; font-family: inherit; }
        button.btn.sec { background: #fff; color: var(--primary-dark); }
        button.btn:disabled { opacity: .5; cursor: not-allowed; }
        a.link { color: var(--primary-dark); font-size: 13px; }
        .small { font-size: 12px; color: #64748b; }
    </style>
    @include('partials.service-page')
</head>
<body>
<div class="page" x-data="seatsPage()" x-init="restoreState(); load()">
    <div class="bar">
        <h1>أرقام الجلوس</h1>
        <div><a href="/" class="link">العودة إلى لوحة التحكم</a></div>
    </div>
    @include('partials.page-guide', ['key' => 'marks.seats', 'steps' => [
        'اختر العام الدراسي، وللإدارة العامة اختر الفرع أيضاً؛ تبقى الاختيارات محفوظة.',
        'راجع جدول المراحل: عدد الطلبة، والحاصلون على رقم، ومن بلا رقم.',
        'اضغط «توليد الأرقام» بجانب المرحلة لترقيم من بلا رقم.',
        'من «طباعة القوائم» اختر المرحلة ثم اضغط «قائمة المرشحين».',
    ], 'tips' => [
        'التوليد لا يغيّر رقماً صدر من قبل.',
        'يُقفل نمط الترقيم عند صدور أول رقم.',
    ]])

    <noscript><div class="msg err">يلزم تفعيل جافاسكربت لاستخدام هذه الشاشة.</div></noscript>

    <div class="msg info" x-show="loading">جارٍ التحميل...</div>
    <div class="msg err" x-show="errorMessage" x-text="errorMessage"></div>
    <div class="msg okm" x-show="notice" x-text="notice"></div>

    <div class="card" id="seats-filters">
        <div class="filters">
            <label>العام الدراسي
                <select id="filter-year" x-model="year" @change="saveState(); load()">
                    @foreach ($years as $y)
                        <option value="{{ $y->id }}">{{ $y->name }}</option>
                    @endforeach
                </select>
            </label>
            @if ($isHq)
                <label>الفرع
                    <select id="filter-branch" x-model="branchId" @change="saveState(); load()">
                        <option value="">اختر الفرع</option>
                        @foreach ($branches as $branch)
                            <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                        @endforeach
                    </select>
                </label>
            @else
                <div class="small">الفرع: <b>{{ $ownBranch?->name }}</b></div>
            @endif
            <label>المرحلة
                <select id="filter-level" x-model="levelFilter" @change="saveState()">
                    <option value="">كل المراحل</option>
                    @foreach ($levels as $lv)
                        <option value="{{ $lv->id }}">{{ $lv->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>الحالة
                <select id="filter-seat-status" x-model="statusFilter" @change="saveState()">
                    <option value="">الكل</option>
                    <option value="missing">فيها طلبة بلا رقم</option>
                    <option value="done">مرقّمة بالكامل</option>
                </select>
            </label>
            <button type="button" class="btn sec" @click="load()" :disabled="loading">تحديث</button>
        </div>
    </div>

    <div class="card" id="seats-branch">
        <h2>أرقام جلوس الفرع</h2>
        <div class="small" style="margin-bottom:6px">
            نمط الرقم: <b dir="ltr" x-text="branchPattern.pattern || '-'"></b>
            <span x-show="branchPattern.is_default">(النمط الافتراضي، لم يُعدَّل لهذا العام)</span>
            <span x-show="branchPattern.locked">- مقفل لأن أرقاماً صدرت</span>
        </div>
        <div class="wrap">
            <table id="seats-levels">
                <thead>
                    <tr><th>المرحلة</th><th>عدد الطلبة</th><th>الحاصلون على رقم</th><th>بلا رقم</th><th>الإجراء</th></tr>
                </thead>
                <tbody>
                    <template x-for="row in visibleLevels" :key="row.level_id">
                        <tr>
                            <td x-text="row.level_name"></td>
                            <td class="num" x-text="row.total"></td>
                            <td class="num" x-text="row.numbered"></td>
                            <td class="num" x-text="row.total - row.numbered"></td>
                            <td class="num"><button type="button" class="btn" @click="generate(row)" :disabled="busy || row.total - row.numbered === 0">توليد الأرقام</button></td>
                        </tr>
                    </template>
                    <tr x-show="!loading && levels.length === 0"><td colspan="5" class="small">لا يوجد طلبة مسجلون لهذا العام في الفرع.</td></tr>
                </tbody>
            </table>
        </div>
        <div class="small" style="margin-top:6px">التوليد يرقّم الطلبة الذين بلا رقم فقط بترتيب الاسم، ولا يغيّر رقماً صدر من قبل.</div>
    </div>

    <div class="card" id="seats-prints">
        <h2>طباعة القوائم</h2>
        <div class="filters">
            <label>المرحلة
                <select id="print-level" x-model="printLevel" @change="saveState()">
                    <option value="">اختر المرحلة</option>
                    @foreach ($levels as $lv)
                        <option value="{{ $lv->id }}">{{ $lv->name }}</option>
                    @endforeach
                </select>
            </label>
            <button type="button" class="btn sec" id="print-candidates" @click="printList('candidates')" :disabled="busy || !printLevel">قائمة المرشحين</button>
            @if ($canSecret)
                <button type="button" class="btn sec" id="print-secret" @click="printList('secret')" :disabled="busy">قائمة الأرقام السرية</button>
            @endif
        </div>
        <div class="small" style="margin-top:6px">قائمة المرشحين للفرع المحدد حسب المرحلة.</div>
    </div>

    @if ($canCentral)
    <div class="card" id="seats-central">
        <h2>الترقيم المركزي للدبلوم</h2>
        <div class="small" style="margin-bottom:6px">
            نمط الرقم: <b dir="ltr" x-text="centralPattern.pattern || '-'"></b>
            <span x-show="centralPattern.is_default">(النمط الافتراضي)</span>
            <span x-show="centralPattern.locked">- مقفل لأن أرقاماً صدرت</span>
        </div>
        <div class="small" style="margin-bottom:8px" x-text="centralText"></div>
        <div class="filters">
            <button type="button" class="btn" @click="generateCentral()" :disabled="busy">توليد الأرقام المركزية</button>
            <button type="button" class="btn sec" @click="sendCentral()" :disabled="busy">إرسال الأرقام إلى الفروع</button>
        </div>
    </div>

    <div class="card" id="seats-patterns">
        <h2>أنماط الترقيم للعام</h2>
        <div class="small" style="margin-bottom:6px">الرموز: {branch_code} رمز مركز الامتحان، {level} رقم المرحلة، {year} آخر رقمين من العام، {seq:N} التسلسل بعدد خانات N، {section} رمز الشعبة. يُقفل النمط عند صدور أول رقم.</div>
        <div class="filters">
            <label>نمط الفروع
                <input type="text" id="pattern-branch" class="pattern" x-model="editBranch" :disabled="branchPattern.locked">
            </label>
            <button type="button" class="btn sec" @click="savePattern('BRANCH', editBranch)" :disabled="busy || branchPattern.locked">حفظ نمط الفروع</button>
        </div>
        <div class="filters" style="margin-top:8px">
            <label>نمط الدبلوم المركزي
                <input type="text" id="pattern-central" class="pattern" x-model="editCentral" :disabled="centralPattern.locked">
            </label>
            <button type="button" class="btn sec" @click="savePattern('CENTRAL', editCentral)" :disabled="busy || centralPattern.locked">حفظ نمط الدبلوم</button>
        </div>
    </div>
    @endif
</div>

<script>
function seatsPage() {
    const HEADERS = { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
    const IS_HQ = @json($isHq);
    const CAN_CENTRAL = @json($canCentral);

    return {
        year: @json($currentYearId ? (string) $currentYearId : ''),
        branchId: '',
        printLevel: '',
        levelFilter: '',
        statusFilter: '',
        levels: [],
        branchPattern: {},
        centralPattern: {},
        centralText: '',
        editBranch: '',
        editCentral: '',
        loading: false,
        busy: false,
        errorMessage: '',
        notice: '',

        get visibleLevels() {
            return this.levels.filter(r => (!this.levelFilter || String(r.level_id) === this.levelFilter)
                && (!this.statusFilter || (this.statusFilter === 'missing' ? r.total - r.numbered > 0 : r.total > 0 && r.total - r.numbered === 0)));
        },

        restoreState() {
            const f = PageState.restore('marks.seats', { year: this.year, branch: '', level: '', status: '', print: '' });
            this.year = f.year; this.branchId = f.branch; this.levelFilter = f.level; this.statusFilter = f.status; this.printLevel = f.print;
        },
        saveState() {
            PageState.save('marks.seats', { year: this.year, branch: this.branchId, level: this.levelFilter, status: this.statusFilter, print: this.printLevel });
        },

        explain(status, body) {
            if (status === 403) { return 'ليست لديك صلاحية على هذه العملية.'; }
            if (status === 423) { return 'وحدة رصد الدرجات مغلقة حالياً.'; }
            const first = body.errors ? Object.values(body.errors)[0] : null;
            return (first && first[0]) || body.message || 'تعذّر تنفيذ العملية.';
        },

        async call(method, path, payload) {
            const opts = { method, headers: HEADERS, credentials: 'same-origin' };
            if (payload) { opts.body = JSON.stringify(payload); }
            const res = await fetch('/api/v1/marks/seats/' + path, opts);
            const body = await res.json().catch(() => ({}));
            return { ok: res.ok, status: res.status, body };
        },

        async load() {
            this.errorMessage = '';
            if (IS_HQ && !this.branchId) { this.levels = []; }
            this.loading = true;
            try {
                if (!IS_HQ || this.branchId) {
                    const q = new URLSearchParams({ year: this.year, scope: 'BRANCH' });
                    if (this.branchId) { q.set('branch_id', this.branchId); }
                    const r = await this.call('GET', 'summary?' + q.toString());
                    if (r.ok) {
                        this.levels = r.body.data.levels;
                        this.branchPattern = r.body.data.pattern;
                        this.editBranch = this.branchPattern.pattern;
                    } else { this.errorMessage = this.explain(r.status, r.body); }
                }
                if (CAN_CENTRAL) {
                    const c = await this.call('GET', 'summary?year=' + this.year + '&scope=CENTRAL');
                    if (c.ok) {
                        this.centralPattern = c.body.data.pattern;
                        this.editCentral = this.centralPattern.pattern;
                        const total = c.body.data.levels.reduce((a, l) => a + l.total, 0);
                        const numbered = c.body.data.levels.reduce((a, l) => a + l.numbered, 0);
                        this.centralText = 'طلبة الدبلوم: ' + total + ' - الحاصلون على رقم: ' + numbered + ' - المرسل منها إلى الفروع: ' + (c.body.data.sent_to_branches || 0);
                    }
                }
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. أعد المحاولة.';
            } finally {
                this.loading = false;
            }
        },

        async act(path, payload, method = 'POST') {
            this.busy = true;
            this.errorMessage = '';
            this.notice = '';
            try {
                const r = await this.call(method, path, payload);
                if (r.ok) { this.notice = r.body.message || 'تمت العملية.'; await this.load(); } else { this.errorMessage = this.explain(r.status, r.body); }
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. لم تُنفَّذ العملية.';
            } finally {
                this.busy = false;
            }
        },

        async printList(kind) {
            this.errorMessage = '';
            const q = new URLSearchParams({ year: this.year });
            if (this.branchId) { q.set('branch_id', this.branchId); }
            let path = '/api/v1/marks/confidential/sheet?';
            if (kind === 'candidates') {
                if (IS_HQ && !this.branchId) { this.errorMessage = 'حدّد الفرع.'; return; }
                q.set('level', this.printLevel);
                path = '/api/v1/marks/seats/candidates-sheet?';
            }
            const w = window.open('', '_blank');
            this.busy = true;
            try {
                const res = await fetch(path + q.toString(), { headers: { 'Accept': 'text/html,application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
                if (!res.ok) {
                    const body = await res.json().catch(() => ({}));
                    if (w) { w.close(); }
                    this.errorMessage = this.explain(res.status, body);
                    return;
                }
                const blob = new Blob([await res.text()], { type: 'text/html;charset=UTF-8' });
                const url = URL.createObjectURL(blob);
                if (w) { w.location = url; } else { window.open(url, '_blank'); }
            } catch (e) {
                if (w) { w.close(); }
                this.errorMessage = 'تعذّر الاتصال بالخادم. أعد المحاولة.';
            } finally {
                this.busy = false;
            }
        },

        generate(row) {
            const p = { year: Number(this.year), level: row.level_id };
            if (this.branchId) { p.branch_id = Number(this.branchId); }
            return this.act('generate', p);
        },
        generateCentral() { return this.act('generate-central', { year: Number(this.year) }); },
        sendCentral() { return this.act('send-central', { year: Number(this.year) }); },
        savePattern(scope, pattern) { return this.act('pattern', { year: Number(this.year), scope, pattern }, 'PUT'); }
    };
}
</script>
<script defer src="{{ asset('js/alpine.min.js') }}" onerror="this.onerror=null;this.src='https://cdn.jsdelivr.net/npm/alpinejs@3.14.1/dist/cdn.min.js'"></script>
</body>
</html>
