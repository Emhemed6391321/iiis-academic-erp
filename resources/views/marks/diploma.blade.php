<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>درجات الدبلوم</title>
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
<div class="page" x-data="diplomaPage()" x-init="restoreState(); load()">
    <div class="bar">
        <h1>درجات الدبلوم</h1>
        <div><a href="/" class="link">العودة إلى لوحة التحكم</a></div>
    </div>
    @include('partials.page-guide', ['key' => 'marks.diploma', 'steps' => [
        'اختر العام والفرع؛ ويمكنك تضييق القائمة بالمقرر والدور والحالة. تبقى الاختيارات محفوظة.',
        'لفتح كشف جديد: في بطاقة «فتح كشف دبلوم جديد» اختر الفرع والمقرر والدور ثم اضغط «فتح الكشف».',
        'اضغط «فتح للرصد» بجانب الكشف لإدخال الدرجات.',
        'اضغط «عرض الكشف» لمراجعته قبل الاعتماد المركزي.',
    ], 'tips' => [
        'رصد الدبلوم من اختصاص الإدارة العامة، ثم يمر الكشف بالاعتماد المركزي.',
    ]])

    <noscript><div class="msg err">يلزم تفعيل جافاسكربت لاستخدام هذه الشاشة.</div></noscript>

    <div class="msg info" x-show="loading">جارٍ تحميل الكشوف...</div>
    <div class="msg err" x-show="errorMessage" x-text="errorMessage"></div>
    <div class="msg okm" x-show="notice" x-text="notice"></div>

    <div class="card" id="diploma-filters">
        <div class="filters">
            <label>العام الدراسي
                <select id="filter-year" x-model="filters.year" @change="saveState(); load()">
                    @foreach ($years as $year)
                        <option value="{{ $year->id }}">{{ $year->name }}</option>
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
            <label>المقرر
                <select id="filter-subject" x-model="subjectFilter" @change="saveState()">
                    <option value="">كل المقررات</option>
                    @foreach ($subjects as $subject)
                        <option value="{{ $subject->id }}">{{ $subject->default_name }}</option>
                    @endforeach
                </select>
            </label>
            <label>الدور
                <select id="filter-round" x-model="roundFilter" @change="saveState()">
                    <option value="">الكل</option>
                    <option value="FIRST">الدور الأول</option>
                    <option value="SECOND">الدور الثاني</option>
                </select>
            </label>
            <label>الحالة
                <select id="filter-sheet-status" x-model="statusFilter" @change="saveState()">
                    <option value="">كل الحالات</option>
                    <option value="draft">مسودة</option>
                    <option value="returned">أُعيد للتعديل</option>
                    <option value="branch_approved">بانتظار الاعتماد المركزي</option>
                    <option value="central_approved">معتمد مركزياً</option>
                </select>
            </label>
            <button type="button" class="btn sec" @click="load()" :disabled="loading">تحديث</button>
        </div>
    </div>

    <div class="card" id="diploma-open">
        <b>فتح كشف دبلوم جديد</b>
        <div class="filters" style="margin-top:8px">
            <label>الفرع
                <select id="open-branch" x-model="open.branch_id">
                    <option value="">اختر الفرع</option>
                    @foreach ($branches as $branch)
                        <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>المقرر
                <select id="open-subject" x-model="open.subject_id">
                    <option value="">اختر المقرر</option>
                    @foreach ($subjects as $subject)
                        <option value="{{ $subject->id }}">{{ $subject->default_name }}</option>
                    @endforeach
                </select>
            </label>
            <label>الدور
                <select id="open-round" x-model="open.round">
                    <option value="FIRST">الدور الأول</option>
                    <option value="SECOND">الدور الثاني</option>
                </select>
            </label>
            <button type="button" class="btn" @click="openSheet()" :disabled="busy || !open.branch_id || !open.subject_id">فتح الكشف</button>
        </div>
        <div class="small" style="margin-top:6px">رصد الدبلوم من اختصاص الإدارة العامة، ثم يمر الكشف بالاعتماد المركزي.</div>
    </div>

    <div class="card">
        <div class="small" style="margin-bottom:6px" x-text="'عدد الكشوف: ' + visibleRows.length"></div>
        <div class="wrap">
            <table id="diploma-sheets">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>الفرع</th>
                        <th>المقرر</th>
                        <th>الدور</th>
                        <th>الحالة</th>
                        <th>الإجراء</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="(row, idx) in visibleRows" :key="row.id">
                        <tr>
                            <td class="num" x-text="idx + 1"></td>
                            <td x-text="branchName(row.branch_id)"></td>
                            <td x-text="subjectName(row.subject_id)"></td>
                            <td x-text="row.round === 'SECOND' ? 'الدور الثاني' : 'الدور الأول'"></td>
                            <td x-text="statusLabel(row.status)"></td>
                            <td class="num">
                                <a class="link" :href="'/marks/sheets/' + row.id">فتح للرصد</a>
                                <a class="link" :href="'/marks/sheets/' + row.id + '/review-print'" target="_blank" rel="noopener">عرض الكشف</a>
                            </td>
                        </tr>
                    </template>
                    <tr x-show="!loading && visibleRows.length === 0">
                        <td colspan="6" class="small">لا توجد كشوف دبلوم لهذا العام.</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
function diplomaPage() {
    const HEADERS = { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
    const BRANCHES = @json($branches->pluck('name', 'id'));
    const SUBJECTS = @json($subjects->pluck('default_name', 'id'));
    const STATUSES = { draft: 'مسودة', returned: 'أُعيد للتعديل', branch_approved: 'بانتظار الاعتماد المركزي', central_approved: 'معتمد مركزياً' };
    const YEAR = @json($currentYearId);
    const LEVEL = @json($diplomaLevel?->id);

    return {
        rows: [],
        subjectFilter: '',
        roundFilter: '',
        statusFilter: '',
        get visibleRows() {
            return this.rows.filter(r => (!this.subjectFilter || String(r.subject_id) === this.subjectFilter)
                && (!this.roundFilter || r.round === this.roundFilter)
                && (!this.statusFilter || r.status === this.statusFilter));
        },
        restoreState() {
            const f = PageState.restore('marks.diploma', { year: this.filters.year, branch_id: '', subject: '', round: '', status: '' });
            this.filters = { year: f.year, branch_id: f.branch_id };
            this.subjectFilter = f.subject; this.roundFilter = f.round; this.statusFilter = f.status;
        },
        saveState() { PageState.save('marks.diploma', { ...this.filters, subject: this.subjectFilter, round: this.roundFilter, status: this.statusFilter }); },
        filters: { year: YEAR ? String(YEAR) : '', branch_id: '' },
        open: { branch_id: '', subject_id: '', round: 'FIRST' },
        loading: false,
        busy: false,
        errorMessage: '',
        notice: '',

        branchName(id) { return BRANCHES[id] || '-'; },
        subjectName(id) { return SUBJECTS[id] || '-'; },
        statusLabel(s) { return STATUSES[s] || '-'; },

        explain(status, body) {
            if (status === 403) { return 'ليست لديك صلاحية رصد الدبلوم.'; }
            if (status === 423) { return 'وحدة رصد الدرجات مغلقة حالياً.'; }
            const first = body.errors ? Object.values(body.errors)[0] : null;
            return (first && first[0]) || body.message || 'تعذّر تنفيذ العملية.';
        },

        async load() {
            this.loading = true;
            this.errorMessage = '';
            const q = new URLSearchParams({ component: 'DIPLOMA_EXAM' });
            if (this.filters.year) { q.set('year', this.filters.year); }
            if (this.filters.branch_id) { q.set('branch_id', this.filters.branch_id); }
            try {
                const res = await fetch('/api/v1/marks/sheets?' + q.toString(), { headers: HEADERS, credentials: 'same-origin' });
                const body = await res.json().catch(() => ({}));
                if (res.ok) { this.rows = body.data || []; } else { this.errorMessage = this.explain(res.status, body); }
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. أعد المحاولة.';
            } finally {
                this.loading = false;
            }
        },

        async openSheet() {
            this.busy = true;
            this.errorMessage = '';
            try {
                const res = await fetch('/api/v1/marks/sheets', {
                    method: 'POST', headers: HEADERS, credentials: 'same-origin',
                    body: JSON.stringify({
                        academic_year_id: Number(this.filters.year), study_level_id: LEVEL, subject_id: Number(this.open.subject_id),
                        period_key: 'DIPLOMA_FINAL', round: this.open.round, branch_id: Number(this.open.branch_id)
                    })
                });
                const body = await res.json().catch(() => ({}));
                if (res.ok) { this.notice = body.message || 'فُتح الكشف.'; await this.load(); } else { this.errorMessage = this.explain(res.status, body); }
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. لم يُفتح الكشف.';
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
