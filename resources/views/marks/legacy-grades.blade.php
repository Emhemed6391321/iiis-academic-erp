<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>الدرجات القديمة (للقراءة)</title>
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
        select { padding: 6px; border: 1px solid #94a3b8; border-radius: 6px; font-size: 14px; background: #fff; font-family: inherit; }
        .msg { padding: 8px 12px; border-radius: 8px; margin-bottom: 10px; font-size: 14px; }
        .msg.err { background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; }
        .msg.info { background: rgb(var(--shade-50, 239 246 255)); border: 1px solid rgb(var(--shade-300, 147 197 253)); color: rgb(var(--shade-900, 30 58 138)); }
        .msg.warn { background: #fffbeb; border: 1px solid #fcd34d; color: #92400e; font-weight: 700; }
        .wrap { overflow-x: auto; }
        table { border-collapse: collapse; width: 100%; background: #fff; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: right; font-size: 14px; vertical-align: top; }
        th { background: #e2e8f0; }
        td.num { text-align: center; white-space: nowrap; }
        button.btn { padding: 6px 14px; border-radius: 8px; border: 1px solid var(--primary-dark); background: var(--primary-dark); color: #fff; font-size: 14px; cursor: pointer; font-family: inherit; }
        button.btn.sec { background: #fff; color: var(--primary-dark); }
        button.btn:disabled { opacity: .5; cursor: not-allowed; }
        a.link { color: var(--primary-dark); font-size: 13px; }
        .small { font-size: 12px; color: #64748b; }
        .badge { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 12px; background: #e2e8f0; color: #334155; }
        .badge.ro { background: #fef3c7; color: #92400e; }
        .pager { display: flex; gap: 8px; align-items: center; margin-top: 8px; }
    </style>
    @include('partials.service-page')
</head>
<body>
<div class="page" x-data="legacyGradesPage()" x-init="init()">
    <div class="bar">
        <h1>الدرجات القديمة (للقراءة)</h1>
        <div><a href="/" class="link">العودة إلى لوحة التحكم</a></div>
    </div>
    @include('partials.page-guide', ['key' => 'marks.legacy-grades', 'steps' => [
        'اختر العام الدراسي، وللإدارة العامة اختر الفرع أيضاً؛ تبقى الاختيارات محفوظة.',
        'اقرأ الجدول: لكل سطر الطالب والمقرر والفصل والدور والدرجات.',
        'ابحث باسم الطالب أو رقمه أو اسم المقرر، أو ضيّق العرض بالمرحلة أو الدور.',
        'إن زادت السجلات عن صفحة، استعمل «السابق» و«التالي».',
    ], 'tips' => [
        'الشاشة للقراءة فقط ولا تعدّل أي درجة.',
        'البحث يشمل كل سجلات العام؛ المرحلة والدور يعملان على الصفحة المعروضة.',
    ]])

    <noscript><div class="msg err">يلزم تفعيل جافاسكربت لاستخدام هذه الشاشة.</div></noscript>

    <div class="msg warn" id="legacy-readonly-notice">للقراءة فقط: هذه الشاشة تعرض درجات النظام القديم كما هي ولا تتيح أي تعديل أو إدخال أو اعتماد.</div>

    <div class="msg info" x-show="loading">جارٍ التحميل...</div>
    <div class="msg err" x-show="errorMessage" x-text="errorMessage"></div>

    <div class="card" id="legacy-filters">
        <div class="filters">
            <label>العام الدراسي
                <select id="filter-year" x-model="year" @change="page = 1; saveState(); loadGrades()">
                    <option value="">اختر العام</option>
                    <template x-for="y in years" :key="y.academic_year_id">
                        <option :value="y.academic_year_id" x-text="y.name + ' - ' + (y.read_only ? 'قديم' : 'جديد')"></option>
                    </template>
                </select>
            </label>
            @if ($isHq)
                <label>الفرع
                    <select id="filter-branch" x-model="branchId" @change="page = 1; saveState(); loadGrades()">
                        <option value="">كل الفروع</option>
                        @foreach ($branches as $branch)
                            <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                        @endforeach
                    </select>
                </label>
            @else
                <div class="small">الفرع: <b>{{ $ownBranch?->name }}</b></div>
            @endif
            <label>بحث
                <input type="text" id="filter-search" x-model="search" @input.debounce.500ms="page = 1; saveState(); loadGrades()" maxlength="100" placeholder="الطالب أو رقمه أو المقرر">
            </label>
            <label>المرحلة
                <select id="filter-level" x-model="levelFilter" @change="saveState()">
                    <option value="">كل المراحل</option>
                    <template x-for="(name, id) in LEVELS" :key="id"><option :value="id" x-text="name"></option></template>
                </select>
            </label>
            <label>الدور
                <select id="filter-round" x-model="roundFilter" @change="saveState()">
                    <option value="">الكل</option>
                    <option value="FIRST">الدور الأول</option>
                    <option value="SECOND">الدور الثاني</option>
                </select>
            </label>
            <button type="button" class="btn sec" @click="loadGrades()" :disabled="loading || !year">تحديث</button>
        </div>
        <div class="small" style="margin-top:6px" x-show="systemLabel">
            النظام المعتمد لهذا العام:
            <span class="badge" :class="readOnly ? 'ro' : ''" x-text="systemLabel"></span>
        </div>
    </div>

    <div class="card">
        <div class="small" style="margin-bottom:6px" x-text="year ? ('عدد السجلات: ' + total) : 'اختر عاماً دراسياً لعرض الدرجات.'"></div>
        <div class="wrap">
            <table id="legacy-grades">
                <thead>
                    <tr>
                        <th>الطالب</th>
                        <th>الفرع</th>
                        <th>المرحلة</th>
                        <th>المقرر</th>
                        <th>الفصل</th>
                        <th>الجولة</th>
                        <th>حالة الدفعة</th>
                        <th>الدرجات</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="row in visibleRows" :key="row.grade_id">
                        <tr>
                            <td x-text="row.student_name || '-'"></td>
                            <td x-text="BRANCHES[row.branch_id] || '-'"></td>
                            <td x-text="LEVELS[row.study_year_id] || '-'"></td>
                            <td x-text="row.course_name || '-'"></td>
                            <td class="num" x-text="termLabel(row.term)"></td>
                            <td class="num" x-text="row.round === 'SECOND' ? 'الدور الثاني' : 'الدور الأول'"></td>
                            <td x-text="statusLabel(row.batch_status)"></td>
                            <td>
                                <template x-for="(m, i) in row.marks" :key="i">
                                    <div><span x-text="componentLabel(m.component) + (m.period && m.period !== 'غير محدد' ? ' (' + periodLabel(m.period) + ')' : '')"></span>: <b x-text="m.value"></b></div>
                                </template>
                                <span class="small" x-show="!row.marks.length">لا توجد درجات مدخلة.</span>
                            </td>
                        </tr>
                    </template>
                    <tr x-show="year && !loading && !visibleRows.length"><td colspan="8" class="small">لا توجد درجات قديمة لهذا الاختيار.</td></tr>
                </tbody>
            </table>
        </div>
        <div class="pager" x-show="total > perPage">
            <button type="button" class="btn sec" @click="go(page - 1)" :disabled="loading || page <= 1">السابق</button>
            <span class="small" x-text="'الصفحة ' + page + ' من ' + pages"></span>
            <button type="button" class="btn sec" @click="go(page + 1)" :disabled="loading || page >= pages">التالي</button>
        </div>
    </div>
</div>

<script>
function legacyGradesPage() {
    const HEADERS = { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
    const COMPONENTS = { COURSEWORK: 'أعمال الفصل', EXAM: 'الامتحان', PERIOD: 'الفترة', DIPLOMA_EXAM: 'امتحان الدبلوم' };
    const TERMS = { S1: 'الفصل الأول', S2: 'الفصل الثاني', SECOND_ROUND: 'الدور الثاني', P1: 'الفترة الأولى', P2: 'الفترة الثانية' };
    const BRANCHES = @json($branchNames);
    const LEVELS = @json($levelNames);
    const STATUSES = { draft: 'مسودة', branch_approved: 'معتمد من الفرع', returned: 'معاد للتصحيح', central_approved: 'معتمد مركزياً' };

    return {
        LEVELS,
        search: '',
        levelFilter: '',
        roundFilter: '',
        years: [],
        rows: [],
        year: '',
        branchId: '',
        page: 1,
        perPage: 100,
        total: 0,
        systemLabel: '',
        readOnly: true,
        loading: false,
        errorMessage: '',

        get visibleRows() {
            // the search runs on the server over the whole year; level and round narrow the page on screen
            return this.rows.filter(r => (!this.levelFilter || String(r.study_year_id) === this.levelFilter)
                && (!this.roundFilter || (r.round === 'SECOND' ? 'SECOND' : 'FIRST') === this.roundFilter));
        },
        saveState() { PageState.save('marks.legacy-grades', { year: this.year, branch: this.branchId, q: this.search, level: this.levelFilter, round: this.roundFilter }); },

        get pages() { return Math.max(1, Math.ceil(this.total / this.perPage)); },

        termLabel(t) { return ({ S1: 'الأول', S2: 'الثاني' })[t] || t || '-'; },
        componentLabel(c) { return COMPONENTS[c] || c; },
        periodLabel(p) { return TERMS[p] || p; },
        statusLabel(s) { return STATUSES[s] || 'غير معروفة'; },

        async init() {
            const f = PageState.restore('marks.legacy-grades', { year: '', branch: '', q: '', level: '', round: '' });
            this.year = f.year; this.branchId = f.branch; this.search = f.q; this.levelFilter = f.level; this.roundFilter = f.round;
            this.loading = true;
            try {
                const res = await fetch('/api/v1/marks/legacy/years', { headers: HEADERS, credentials: 'same-origin' });
                const json = await res.json().catch(() => ({}));
                if (res.ok && json.success) {
                    this.years = json.data || [];
                    if (this.year && !this.years.some(y => String(y.academic_year_id) === this.year)) { this.year = ''; }
                } else {
                    this.errorMessage = json.message || 'تعذر تحميل الأعوام الدراسية.';
                }
            } catch (e) {
                this.errorMessage = 'تعذر الاتصال بالخادم.';
            } finally {
                this.loading = false;
            }
            if (this.year) { await this.loadGrades(); }
        },

        go(p) { this.page = Math.min(Math.max(1, p), this.pages); this.loadGrades(); },

        async loadGrades() {
            this.errorMessage = '';
            if (!this.year) { this.rows = []; this.total = 0; this.systemLabel = ''; return; }
            this.loading = true;
            try {
                const q = new URLSearchParams({ year: this.year, page: this.page, per_page: this.perPage });
                if (this.branchId) q.set('branch', this.branchId);
                if (this.search.trim()) q.set('q', this.search.trim());
                const res = await fetch('/api/v1/marks/legacy/grades?' + q.toString(), { headers: HEADERS, credentials: 'same-origin' });
                const json = await res.json().catch(() => ({}));
                if (res.ok && json.success) {
                    this.rows = json.data || [];
                    this.total = (json.meta && json.meta.total) || 0;
                    this.systemLabel = json.system_label || '';
                    this.readOnly = !!json.read_only;
                } else {
                    this.rows = []; this.total = 0;
                    this.errorMessage = res.status === 404 ? 'العام أو الفرع المطلوب غير موجود.' : (json.message || 'تعذر تحميل الدرجات.');
                }
            } catch (e) {
                this.errorMessage = 'تعذر الاتصال بالخادم.';
            } finally {
                this.loading = false;
            }
        },
    };
}
</script>
<script defer src="{{ asset('js/alpine.min.js') }}" onerror="this.onerror=null;this.src='https://cdn.jsdelivr.net/npm/alpinejs@3.14.1/dist/cdn.min.js'"></script>
</body>
</html>
