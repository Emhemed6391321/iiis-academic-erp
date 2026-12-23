<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>الاعتماد المركزي للدرجات</title>
    <style>
        [x-cloak] { display: none !important; }
        * { box-sizing: border-box; }
        body { font-family: var(--app-font-family); background: #f1f5f9; color: #0f172a; margin: 0; line-height: 1.6; }
        .page { max-width: 1200px; margin: 0 auto; padding: 16px; }
        .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; margin-bottom: 12px; }
        h1 { font-size: 20px; margin: 0; color: var(--primary-dark); }
        .card { background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
        .filters { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; }
        .filters label { display: flex; flex-direction: column; font-size: 13px; color: #475569; gap: 2px; }
        select, textarea { padding: 6px; border: 1px solid #94a3b8; border-radius: 6px; font-size: 14px; background: #fff; font-family: inherit; }
        .msg { padding: 8px 12px; border-radius: 8px; margin-bottom: 10px; font-size: 14px; }
        .msg.err { background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; }
        .msg.info { background: rgb(var(--shade-50, 239 246 255)); border: 1px solid rgb(var(--shade-300, 147 197 253)); color: rgb(var(--shade-900, 30 58 138)); }
        .msg.okm { background: #f0fdf4; border: 1px solid #86efac; color: #166534; }
        .wrap { overflow-x: auto; }
        table { border-collapse: collapse; width: 100%; background: #fff; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: right; font-size: 14px; vertical-align: middle; }
        th { background: #e2e8f0; }
        td.num { text-align: center; white-space: nowrap; }
        .badge { display: inline-block; padding: 1px 10px; border-radius: 999px; font-size: 12px; border: 1px solid #d97706; background: #fffbeb; color: #92400e; }
        button.btn { padding: 6px 14px; border-radius: 8px; border: 1px solid var(--primary-dark); background: var(--primary-dark); color: #fff; font-size: 14px; cursor: pointer; font-family: inherit; }
        button.btn.sec { background: #fff; color: var(--primary-dark); }
        button.btn.approve { background: #166534; border-color: #166534; }
        button.btn.back { background: #fff; color: #991b1b; border-color: #991b1b; }
        button.btn:disabled { opacity: .5; cursor: not-allowed; }
        a.link { color: var(--primary-dark); font-size: 13px; }
        .small { font-size: 12px; color: #64748b; }
        .overlay { position: fixed; inset: 0; background: rgba(15, 23, 42, .55); display: flex; align-items: center; justify-content: center; z-index: 50; padding: 12px; }
        .dialog { background: #fff; border-radius: 12px; max-width: 520px; width: 100%; padding: 16px 18px; }
        .dialog h2 { margin: 0 0 8px; font-size: 18px; color: var(--primary-dark); }
        .dialog textarea { width: 100%; min-height: 90px; }
        .dialog .actions { display: flex; gap: 8px; justify-content: flex-end; margin-top: 12px; }
    </style>
    @include('partials.service-page')
</head>
<body>
<div class="page" x-data="centralQueuePage()" x-init="restoreState(); load()">
    <div class="bar">
        <h1>الاعتماد المركزي للدرجات</h1>
        <div><a href="/" class="link">العودة إلى لوحة التحكم</a></div>
    </div>
    @include('partials.page-guide', ['key' => 'marks.central-queue', 'steps' => [
        'اختر الفرع والمرحلة وفترة الرصد، أو اكتب اسم المقرر في خانة البحث؛ تبقى الاختيارات محفوظة.',
        'افتح الكشف بالرابط «عرض الكشف» وراجع درجاته.',
        'اضغط «اعتماد مركزي» لاعتماده، أو «إعادة إلى الفرع» مع كتابة السبب.',
        'لاعتماد عدة كشوف معاً: حدّدها ثم اضغط «اعتماد المحدد».',
    ], 'tips' => [
        'سبب الإعادة إلزامي ولا يقل عن خمسة أحرف.',
        'علامة «تحديد الكل» تحدّد الكشوف الظاهرة فقط.',
    ]])

    <noscript><div class="msg err">يلزم تفعيل جافاسكربت لاستخدام شاشة الاعتماد المركزي.</div></noscript>

    <div class="msg info" x-show="loading">جارٍ تحميل الكشوف...</div>
    <div class="msg err" x-show="errorMessage" x-text="errorMessage"></div>
    <div class="msg okm" x-show="notice" x-text="notice"></div>

    <div class="card" id="central-filters">
        <div class="filters">
            <label>الفرع
                <select id="filter-branch" x-model="filters.branch_id" @change="saveState(); load()">
                    <option value="">كل الفروع</option>
                    @foreach ($branches as $branch)
                        <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>المرحلة
                <select id="filter-level" x-model="filters.level" @change="saveState(); load()">
                    <option value="">كل المراحل</option>
                    @foreach ($levels as $level)
                        <option value="{{ $level->id }}">{{ $level->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>فترة الرصد
                <select id="filter-period" x-model="filters.period" @change="saveState(); load()">
                    <option value="">كل الفترات</option>
                    @foreach ($periods as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>بحث بالمقرر
                <input type="text" id="filter-search" x-model="search" @input="saveState()" placeholder="اسم المقرر">
            </label>
            <button type="button" class="btn sec" @click="load()" :disabled="loading">تحديث</button>
        </div>
    </div>

    <div class="card">
        <div class="small" style="margin-bottom:6px" x-text="'عدد الكشوف المنتظرة: ' + visibleRows.length"></div>
        <div style="margin-bottom:8px" x-show="rows.length > 0">
            <button type="button" class="btn approve" id="bulk-approve" @click="askBulk()" :disabled="busy || selected.length === 0">اعتماد المحدد</button>
            <span class="small" x-show="selected.length > 0" x-text="'المحدد: ' + selected.length"></span>
        </div>
        <div class="msg okm" x-show="bulkResult" x-text="bulkResult"></div>
        <div class="msg err" x-show="bulkRefused.length > 0">
            <div>تعذّر اعتماد هذه الكشوف:</div>
            <ul style="margin:4px 0 0; padding-inline-start:20px">
                <template x-for="r in bulkRefused" :key="r.id">
                    <li x-text="r.label + ': ' + r.message"></li>
                </template>
            </ul>
        </div>
        <div class="wrap">
            <table id="central-queue">
                <thead>
                    <tr>
                        <th><label><input type="checkbox" id="select-all" :checked="allSelected" @change="toggleAll($event.target.checked)"> تحديد الكل</label></th>
                        <th>الفرع</th>
                        <th>المرحلة</th>
                        <th>المقرر</th>
                        <th>فترة الرصد</th>
                        <th>الدور</th>
                        <th>عدد الطلبة</th>
                        <th>تاريخ اعتماد الفرع</th>
                        <th>اعتمده</th>
                        <th>الإجراء</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="(row, idx) in visibleRows" :key="row.id">
                        <tr>
                            <td class="num"><input type="checkbox" :checked="selected.includes(row.id)" @change="toggleOne(row.id, $event.target.checked)"> <span x-text="idx + 1"></span></td>
                            <td x-text="row.branch_name || '-'"></td>
                            <td x-text="row.level_name || '-'"></td>
                            <td x-text="row.subject_name || '-'"></td>
                            <td><span x-text="periodLabel(row.period_key)"></span> <span class="badge" x-show="row.reapproval">إعادة اعتماد</span></td>
                            <td x-text="roundLabel(row.round)"></td>
                            <td class="num" x-text="row.students_count"></td>
                            <td class="num" x-text="row.branch_approved_at || '-'"></td>
                            <td x-text="row.branch_approved_by_name || '-'"></td>
                            <td class="num">
                                <a class="link" :href="'/marks/sheets/' + row.id + '/review-print'" target="_blank" rel="noopener">عرض الكشف</a>
                                <button type="button" class="btn approve" @click="askApprove(row)" :disabled="busy">اعتماد مركزي</button>
                                <button type="button" class="btn back" @click="askReturn(row)" :disabled="busy">إعادة إلى الفرع</button>
                            </td>
                        </tr>
                    </template>
                    <tr x-show="!loading && visibleRows.length === 0">
                        <td colspan="10" class="small">لا توجد كشوف بانتظار الاعتماد المركزي.</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <div class="overlay" x-show="dialog !== ''" x-cloak>
        <div class="dialog" x-show="dialog === 'approve'" x-cloak>
            <h2>اعتماد مركزي</h2>
            <p>سيُعتمد كشف <b x-text="current.subject_name"></b> للفرع <b x-text="current.branch_name"></b> اعتماداً مركزياً نهائياً. هل تريد المتابعة؟</p>
            <div class="msg err" x-show="dialogError" x-text="dialogError"></div>
            <div class="actions">
                <button type="button" class="btn sec" @click="closeDialog()" :disabled="busy">إلغاء</button>
                <button type="button" class="btn approve" @click="approve()" :disabled="busy" x-text="busy ? 'جارٍ الاعتماد...' : 'تأكيد الاعتماد'"></button>
            </div>
        </div>
        <div class="dialog" x-show="dialog === 'bulk'" x-cloak>
            <h2>اعتماد المحدد</h2>
            <p x-text="'كشوف ستُعتمد مركزياً: ' + selected.length + '.'"></p>
            <div class="actions">
                <button type="button" class="btn sec" @click="closeDialog()" :disabled="busy">إلغاء</button>
                <button type="button" class="btn approve" @click="approveBulk()" :disabled="busy" x-text="busy ? 'جارٍ الاعتماد...' : 'تأكيد الاعتماد'"></button>
            </div>
        </div>
        <div class="dialog" x-show="dialog === 'return'" x-cloak>
            <h2>إعادة إلى الفرع</h2>
            <p>سيُعاد كشف <b x-text="current.subject_name"></b> إلى الفرع <b x-text="current.branch_name"></b> لتعديله. اكتب سبب الإعادة (إلزامي):</p>
            <label for="return-reason" class="small">سبب الإعادة</label>
            <textarea id="return-reason" x-model="reason" maxlength="500" placeholder="مثال: درجات المقرر تحتاج مراجعة"></textarea>
            <div class="msg err" x-show="dialogError" x-text="dialogError"></div>
            <div class="actions">
                <button type="button" class="btn sec" @click="closeDialog()" :disabled="busy">إلغاء</button>
                <button type="button" class="btn back" @click="sendBack()" :disabled="busy || reason.trim().length < 5" x-text="busy ? 'جارٍ الإعادة...' : 'تأكيد الإعادة'"></button>
            </div>
        </div>
    </div>
</div>

<script>
function centralQueuePage() {
    const PERIODS = @json(\App\Services\Marks\SheetReviewPrintBuilder::PERIODS);
    const ROUNDS = @json(\App\Services\Marks\SheetReviewPrintBuilder::ROUNDS);
    const HEADERS = { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };

    return {
        rows: [],
        filters: { branch_id: '', level: '', period: '' },
        loading: false,
        busy: false,
        errorMessage: '',
        notice: '',
        dialog: '',
        dialogError: '',
        current: {},
        reason: '',
        selected: [],
        bulkResult: '',
        bulkRefused: [],

        search: '',
        get visibleRows() {
            const q = this.search.trim().toLowerCase();
            return q ? this.rows.filter(r => (r.subject_name || '').toLowerCase().includes(q)) : this.rows;
        },
        restoreState() {
            const f = PageState.restore('marks.central-queue', { branch_id: '', level: '', period: '', q: '' });
            this.filters = { branch_id: f.branch_id, level: f.level, period: f.period };
            this.search = f.q;
        },
        saveState() { PageState.save('marks.central-queue', { ...this.filters, q: this.search }); },
        get allSelected() { return this.visibleRows.length > 0 && this.visibleRows.every(r => this.selected.includes(r.id)); },
        toggleAll(on) { this.selected = on ? this.visibleRows.map(r => r.id) : []; },
        toggleOne(id, on) { this.selected = on ? [...this.selected, id] : this.selected.filter(x => x !== id); },
        askBulk() { if (this.selected.length) { this.dialogError = ''; this.dialog = 'bulk'; } },

        async approveBulk() {
            this.busy = true;
            const sent = this.rows.filter(r => this.selected.includes(r.id));
            try {
                const res = await fetch('/api/v1/marks/central/sheets/approve-bulk', {
                    method: 'POST', headers: HEADERS, credentials: 'same-origin',
                    body: JSON.stringify({ sheets: sent.map(r => ({ id: r.id, version: r.version })) })
                });
                const body = await res.json().catch(() => ({}));
                this.dialog = '';
                if (res.ok) {
                    const d = body.data || { approved: [], refused: [] };
                    const label = id => { const r = sent.find(x => x.id === id); return r ? (r.branch_name || '') + ' - ' + (r.subject_name || '') : '#' + id; };
                    this.bulkResult = 'كشوف اعتُمدت: ' + d.approved.length + '.';
                    this.bulkRefused = d.refused.map(r => ({ id: r.id, label: label(r.id), message: r.message }));
                } else {
                    this.bulkResult = '';
                    this.errorMessage = this.explain(res.status, body);
                }
                this.selected = [];
                await this.load();
            } catch (e) {
                this.dialog = '';
                this.errorMessage = 'تعذّر الاتصال بالخادم. لم تُنفَّذ العملية، أعد المحاولة.';
            } finally {
                this.busy = false;
            }
        },

        periodLabel(key) { return PERIODS[key] || '-'; },
        roundLabel(key) { return ROUNDS[key] || '-'; },

        async load() {
            this.loading = true;
            this.errorMessage = '';
            const q = new URLSearchParams();
            Object.entries(this.filters).forEach(([k, v]) => { if (v) { q.set(k, v); } });
            try {
                const res = await fetch('/api/v1/marks/central/queue' + (q.toString() ? '?' + q.toString() : ''), { headers: HEADERS, credentials: 'same-origin' });
                const body = await res.json().catch(() => ({}));
                if (res.ok) {
                    this.rows = body.data || [];
                    this.selected = this.selected.filter(id => this.rows.some(r => r.id === id));
                } else {
                    this.errorMessage = this.explain(res.status, body);
                }
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. أعد المحاولة.';
            } finally {
                this.loading = false;
            }
        },

        explain(status, body) {
            if (status === 403) { return 'ليست لديك صلاحية الاعتماد المركزي.'; }
            if (status === 423) { return 'وحدة رصد الدرجات مغلقة حالياً.'; }
            return body.message || 'تعذّر تنفيذ العملية.';
        },

        askApprove(row) { this.current = row; this.dialogError = ''; this.dialog = 'approve'; },
        askReturn(row) { this.current = row; this.reason = ''; this.dialogError = ''; this.dialog = 'return'; },
        closeDialog() { if (!this.busy) { this.dialog = ''; } },

        async act(path, payload, doneMessage) {
            this.busy = true;
            this.dialogError = '';
            try {
                const res = await fetch(`/api/v1/marks/central/sheets/${this.current.id}/${path}`, {
                    method: 'POST', headers: HEADERS, credentials: 'same-origin', body: JSON.stringify(payload)
                });
                const body = await res.json().catch(() => ({}));
                if (res.ok) {
                    this.dialog = '';
                    this.notice = doneMessage;
                    await this.load();
                } else if (res.status === 409) {
                    this.dialogError = body.message || 'تغيّر الكشف بعد تحميلك له. حدّث القائمة ثم أعد المحاولة.';
                    await this.load();
                } else {
                    this.dialogError = this.explain(res.status, body);
                }
            } catch (e) {
                this.dialogError = 'تعذّر الاتصال بالخادم. لم تُنفَّذ العملية، أعد المحاولة.';
            } finally {
                this.busy = false;
            }
        },

        approve() { return this.act('approve', { version: this.current.version }, 'تم الاعتماد المركزي للكشف.'); },
        sendBack() { return this.act('return', { version: this.current.version, reason: this.reason.trim() }, 'أُعيد الكشف إلى الفرع.'); }
    };
}
</script>
<script defer src="{{ asset('js/alpine.min.js') }}" onerror="this.onerror=null;this.src='https://cdn.jsdelivr.net/npm/alpinejs@3.14.1/dist/cdn.min.js'"></script>
</body>
</html>
