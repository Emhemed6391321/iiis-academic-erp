<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>الأرقام السرية</title>
    <style>
        [x-cloak] { display: none !important; }
        * { box-sizing: border-box; }
        body { font-family: var(--app-font-family); background: #f1f5f9; color: #0f172a; margin: 0; line-height: 1.6; }
        .page { max-width: 1100px; margin: 0 auto; padding: 16px; }
        .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; margin-bottom: 12px; }
        h1 { font-size: 20px; margin: 0; color: var(--primary-dark); }
        .card { background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
        .filters { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; }
        .filters label { display: flex; flex-direction: column; font-size: 13px; color: #475569; gap: 2px; }
        select, input[type=text] { padding: 6px; border: 1px solid #94a3b8; border-radius: 6px; font-size: 14px; background: #fff; font-family: inherit; }
        input.code { direction: ltr; text-align: left; width: 140px; }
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
        .rowerr { color: #991b1b; font-size: 12px; }
    </style>
    @include('partials.service-page')
</head>
<body>
<div class="page" x-data="confidentialPage()" x-init="restoreState(); load()">
    <div class="bar">
        <h1>الأرقام السرية للدبلوم</h1>
        <div><a href="/" class="link">العودة إلى لوحة التحكم</a></div>
    </div>
    @include('partials.page-guide', ['key' => 'marks.confidential', 'steps' => [
        'اختر العام والفرع والمرحلة من الفلاتر؛ تبقى محفوظة حين تعود للصفحة.',
        'ابحث باسم الطالب أو رقمه الأكاديمي، أو اختر «بلا رقم سري» لتظهر الحالات الناقصة.',
        'اكتب الرقم السري في خانة الطالب.',
        'اضغط «حفظ» في نفس السطر.',
    ], 'tips' => [
        'الرقم السري لا يتكرر في العام نفسه.',
        'إن ظهر أول جزء من الطلبة فقط، اختر فرعاً لرؤية الباقي.',
    ]])

    <noscript><div class="msg err">يلزم تفعيل جافاسكربت لاستخدام هذه الشاشة.</div></noscript>

    <div class="msg info" x-show="loading">جارٍ التحميل...</div>
    <div class="msg err" x-show="errorMessage" x-text="errorMessage"></div>
    <div class="msg okm" x-show="notice" x-text="notice"></div>

    <div class="card" id="conf-filters">
        <div class="filters">
            <label>العام الدراسي
                <select id="filter-year" x-model="filters.year" @change="saveState(); load()">
                    @foreach ($years as $y)
                        <option value="{{ $y->id }}">{{ $y->name }}</option>
                    @endforeach
                </select>
            </label>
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
            <label>بحث
                <input type="text" id="filter-search" x-model="search" @input="saveState()" placeholder="الاسم أو الرقم الأكاديمي">
            </label>
            <label>الحالة
                <select id="filter-code-status" x-model="codeStatus" @change="saveState()">
                    <option value="">الكل</option>
                    <option value="missing">بلا رقم سري</option>
                    <option value="done">له رقم سري</option>
                </select>
            </label>
            <button type="button" class="btn sec" @click="load()" :disabled="loading">تحديث</button>
        </div>
        <div class="small" style="margin-top:6px">الرقم السري يُدخَل يدوياً من اللجنة المركزية ولا يظهر لأي مستخدم فرع. يجب ألا يتكرر في العام نفسه.</div>
    </div>

    <div class="card">
        <div class="small" style="margin-bottom:6px" x-show="total > rows.length" x-text="'يظهر أول ' + rows.length + ' طالب من ' + total + '. اختر فرعاً لرؤية الباقي.'"></div>
        <div class="wrap">
            <table id="conf-table">
                <thead>
                    <tr><th>#</th><th>الطالب</th><th>الرقم الأكاديمي</th><th>الفرع</th><th>المرحلة</th><th>الرقم السري</th><th>الإجراء</th></tr>
                </thead>
                <tbody>
                    <template x-for="(row, idx) in visibleRows" :key="row.enrollment_id">
                        <tr>
                            <td class="num" x-text="idx + 1"></td>
                            <td x-text="row.student_name"></td>
                            <td class="num" x-text="row.academic_number || '-'"></td>
                            <td x-text="row.branch_name"></td>
                            <td x-text="row.level_name"></td>
                            <td><input type="text" class="code" maxlength="20" x-model="row.draft" :aria-label="'الرقم السري للطالب ' + row.student_name"></td>
                            <td class="num">
                                <button type="button" class="btn" @click="save(row)" :disabled="busy || !row.draft || row.draft === row.code">حفظ</button>
                                <div class="rowerr" x-show="row.error" x-text="row.error"></div>
                            </td>
                        </tr>
                    </template>
                    <tr x-show="!loading && visibleRows.length === 0"><td colspan="7" class="small">لا يوجد طلبة مطابقون.</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
function confidentialPage() {
    const HEADERS = { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };

    return {
        rows: [],
        search: '',
        codeStatus: '',
        get visibleRows() {
            const q = this.search.trim().toLowerCase();
            return this.rows.filter(r => (!q || (r.student_name || '').toLowerCase().includes(q) || String(r.academic_number || '').toLowerCase().includes(q))
                && (!this.codeStatus || (this.codeStatus === 'missing' ? !r.code : !!r.code)));
        },
        restoreState() {
            const f = PageState.restore('marks.confidential', { year: this.filters.year, branch_id: '', level: '', q: '', status: '' });
            this.filters = { year: f.year, branch_id: f.branch_id, level: f.level };
            this.search = f.q; this.codeStatus = f.status;
        },
        saveState() {
            PageState.save('marks.confidential', { ...this.filters, q: this.search, status: this.codeStatus });
        },
        total: 0,
        filters: { year: @json($currentYearId ? (string) $currentYearId : ''), branch_id: '', level: '' },
        loading: false,
        busy: false,
        errorMessage: '',
        notice: '',

        async load() {
            this.loading = true;
            this.errorMessage = '';
            const q = new URLSearchParams();
            Object.entries(this.filters).forEach(([k, v]) => { if (v) { q.set(k, v); } });
            try {
                const res = await fetch('/api/v1/marks/confidential?' + q.toString(), { headers: HEADERS, credentials: 'same-origin' });
                const body = await res.json().catch(() => ({}));
                if (res.ok) {
                    this.rows = (body.data || []).map(r => ({ ...r, draft: r.code || '', error: '' }));
                    this.total = body.total || this.rows.length;
                } else if (res.status === 403) {
                    this.errorMessage = 'الأرقام السرية للجنة المركزية فقط.';
                } else if (res.status === 423) {
                    this.errorMessage = 'وحدة رصد الدرجات مغلقة حالياً.';
                } else {
                    this.errorMessage = body.message || 'تعذّر التحميل.';
                }
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. أعد المحاولة.';
            } finally {
                this.loading = false;
            }
        },

        async save(row) {
            this.busy = true;
            row.error = '';
            this.notice = '';
            try {
                const res = await fetch('/api/v1/marks/confidential/' + row.enrollment_id, {
                    method: 'PUT', headers: HEADERS, credentials: 'same-origin', body: JSON.stringify({ code: row.draft.trim() })
                });
                const body = await res.json().catch(() => ({}));
                if (res.ok) {
                    row.code = body.data.code;
                    row.draft = body.data.code;
                    this.notice = 'حُفظ الرقم السري.';
                } else {
                    const first = body.errors ? Object.values(body.errors)[0] : null;
                    row.error = (first && first[0]) || body.message || 'تعذّر الحفظ.';
                }
            } catch (e) {
                row.error = 'تعذّر الاتصال بالخادم. لم يُحفظ الرقم.';
            } finally {
                this.busy = false;
            }
        }
    };
}
</script>
<script defer src="{{ asset('js/alpine.min.js') }}" onerror="this.onerror=null;this.src='https://cdn.jsdelivr.net/npm/alpinejs@3.14.1/dist/cdn.min.js'"></script>
</body>
</html>
