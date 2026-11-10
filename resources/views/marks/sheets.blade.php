<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>كشوف الرصد</title>
    <style>
        [x-cloak] { display: none !important; }
        * { box-sizing: border-box; }
        body { font-family: Cairo, Tahoma, Arial, sans-serif; background: #f1f5f9; color: #0f172a; margin: 0; line-height: 1.6; }
        .page { max-width: 1200px; margin: 0 auto; padding: 16px; }
        .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; margin-bottom: 12px; }
        h1 { font-size: 20px; margin: 0; color: #14268d; }
        h2 { font-size: 16px; margin: 0 0 8px; color: #14268d; }
        .card { background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
        .filters { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; }
        .filters label { display: flex; flex-direction: column; font-size: 13px; color: #475569; gap: 2px; }
        select, input[type=text] { padding: 6px; border: 1px solid #94a3b8; border-radius: 6px; font-size: 14px; background: #fff; font-family: inherit; }
        .msg { padding: 8px 12px; border-radius: 8px; margin-bottom: 10px; font-size: 14px; }
        .msg.err { background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; }
        .msg.info { background: #eff6ff; border: 1px solid #93c5fd; color: #1e3a8a; }
        .msg.okm { background: #f0fdf4; border: 1px solid #86efac; color: #166534; }
        .wrap { overflow-x: auto; }
        table { border-collapse: collapse; width: 100%; background: #fff; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: right; font-size: 14px; vertical-align: middle; }
        th { background: #e2e8f0; }
        td.num { text-align: center; white-space: nowrap; }
        button.btn { padding: 6px 14px; border-radius: 8px; border: 1px solid #14268d; background: #14268d; color: #fff; font-size: 14px; cursor: pointer; font-family: inherit; }
        button.btn.sec { background: #fff; color: #14268d; }
        button.btn:disabled { opacity: .5; cursor: not-allowed; }
        a.link { color: #14268d; font-size: 13px; }
        .small { font-size: 12px; color: #64748b; }
    </style>
    @include('partials.service-page')
</head>
<body>
<div class="page" x-data="sheetsListPage()" x-init="load()">
    <div class="bar">
        <h1>كشوف الرصد</h1>
        <div><a href="/" class="link">العودة إلى لوحة التحكم</a></div>
    </div>

    <noscript><div class="msg err">يلزم تفعيل جافاسكربت لاستخدام شاشة كشوف الرصد.</div></noscript>

    <div class="msg err" x-show="errorMessage" x-text="errorMessage"></div>
    <div class="msg okm" x-show="notice" x-text="notice"></div>

    @if ($canCreate)
    <div class="card" id="sheet-create">
        <h2>فتح كشف رصد</h2>
        <div class="filters">
            @if ($isGlobal)
            <label>الفرع
                <select id="new-branch" x-model="form.branch_id">
                    <option value="">اختر الفرع</option>
                    @foreach ($branches as $branch)
                        <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                    @endforeach
                </select>
            </label>
            @endif
            <label>العام الدراسي
                <select id="new-year" x-model="form.academic_year_id">
                    <option value="">اختر العام</option>
                    @foreach ($years as $year)
                        <option value="{{ $year->id }}">{{ $year->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>المرحلة
                <select id="new-level" x-model="form.study_level_id" @change="form.subject_id = ''">
                    <option value="">اختر المرحلة</option>
                    @foreach ($levels as $level)
                        <option value="{{ $level->id }}">{{ $level->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>المقرر
                <select id="new-subject" x-model="form.subject_id">
                    <option value="">اختر المقرر</option>
                    @foreach ($subjects as $subject)
                        <option value="{{ $subject->id }}" x-show="!form.study_level_id || form.study_level_id == '{{ $subject->study_year_id }}'">{{ $subject->default_name }}</option>
                    @endforeach
                </select>
            </label>
            <label>فترة الرصد
                <select id="new-period" x-model="form.period_key">
                    <option value="">اختر الفترة</option>
                    @foreach ($periods as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>الدور
                <select id="new-round" x-model="form.round">
                    @foreach ($rounds as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>اسم المدرس (اختياري)
                <input type="text" id="new-teacher" x-model="form.teacher_name" maxlength="120">
            </label>
            <button type="button" class="btn" @click="create()" :disabled="busy">فتح الكشف</button>
        </div>
    </div>
    @endif

    <div class="card">
        <div class="filters" id="sheets-filters">
            @if ($isGlobal)
            <label>الفرع
                <select id="filter-branch" x-model="filters.branch_id" @change="load()">
                    <option value="">كل الفروع</option>
                    @foreach ($branches as $branch)
                        <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                    @endforeach
                </select>
            </label>
            @endif
            <label>العام الدراسي
                <select id="filter-year" x-model="filters.year" @change="load()">
                    <option value="">كل الأعوام</option>
                    @foreach ($years as $year)
                        <option value="{{ $year->id }}">{{ $year->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>المرحلة
                <select id="filter-level" x-model="filters.level" @change="load()">
                    <option value="">كل المراحل</option>
                    @foreach ($levels as $level)
                        <option value="{{ $level->id }}">{{ $level->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>فترة الرصد
                <select id="filter-period" x-model="filters.period" @change="load()">
                    <option value="">كل الفترات</option>
                    @foreach ($periods as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>الحالة
                <select id="filter-status" x-model="filters.status" @change="load()">
                    <option value="">كل الحالات</option>
                    <template x-for="(label, key) in STATUSES" :key="key"><option :value="key" x-text="label"></option></template>
                </select>
            </label>
            <button type="button" class="btn sec" @click="load()" :disabled="loading">تحديث</button>
        </div>
    </div>

    <div class="card">
        <div class="msg info" x-show="loading">جارٍ تحميل الكشوف...</div>
        <div class="small" style="margin-bottom:6px" x-text="total > rows.length ? ('يظهر أول ' + rows.length + ' كشف من ' + total + '. ضيّق الفلاتر لرؤية الباقي.') : ('عدد الكشوف: ' + rows.length)"></div>
        <div class="wrap">
            <table id="sheets-table">
                <thead>
                    <tr>
                        <th>#</th>
                        @if ($isGlobal)<th>الفرع</th>@endif
                        <th>العام الدراسي</th>
                        <th>المرحلة</th>
                        <th>المقرر</th>
                        <th>فترة الرصد</th>
                        <th>الدور</th>
                        <th>الحالة</th>
                        <th>الإجراء</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="(row, idx) in rows" :key="row.id">
                        <tr>
                            <td class="num" x-text="idx + 1"></td>
                            @if ($isGlobal)<td x-text="branches[row.branch_id] || '-'"></td>@endif
                            <td x-text="years[row.academic_year_id] || '-'"></td>
                            <td x-text="levels[row.study_level_id] || '-'"></td>
                            <td x-text="subjects[row.subject_id] || '-'"></td>
                            <td x-text="PERIODS[row.period_key] || '-'"></td>
                            <td x-text="ROUNDS[row.round] || '-'"></td>
                            <td x-text="STATUSES[row.status] || '-'"></td>
                            <td class="num"><a class="link" :href="'/marks/sheets/' + row.id">فتح الكشف</a></td>
                        </tr>
                    </template>
                    <tr x-show="!loading && rows.length === 0">
                        <td colspan="{{ $isGlobal ? 9 : 8 }}" class="small">لا توجد كشوف مطابقة.</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
function sheetsListPage() {
    const HEADERS = { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content };

    return {
        PERIODS: @json($periods),
        ROUNDS: @json($rounds),
        STATUSES: @json(\App\Services\Marks\SheetReviewPrintBuilder::STATUSES),
        levels: @json($levels->pluck('name', 'id')),
        years: @json($years->pluck('name', 'id')),
        branches: @json($branchNames),
        total: 0,
        subjects: @json($subjects->pluck('default_name', 'id')),
        rows: [],
        filters: { branch_id: '', year: '{{ $currentYearId ?? '' }}', level: '', period: '', status: '' },
        form: { branch_id: '', academic_year_id: '', study_level_id: '', subject_id: '', period_key: '', round: 'FIRST', teacher_name: '' },
        loading: false,
        busy: false,
        errorMessage: '',
        notice: '',

        explain(status, body) {
            if (status === 403) { return 'ليست لديك صلاحية تنفيذ هذه العملية.'; }
            if (status === 423) { return 'وحدة رصد الدرجات مغلقة حالياً.'; }
            return body.message || 'تعذّر تنفيذ العملية.';
        },

        async load() {
            this.loading = true;
            this.errorMessage = '';
            const q = new URLSearchParams();
            Object.entries(this.filters).forEach(([k, v]) => { if (v) { q.set(k, v); } });
            try {
                const res = await fetch('/api/v1/marks/sheets' + (q.toString() ? '?' + q.toString() : ''), { headers: HEADERS, credentials: 'same-origin' });
                const body = await res.json().catch(() => ({}));
                if (res.ok) { this.rows = body.data || []; this.total = body.total || this.rows.length; } else { this.errorMessage = this.explain(res.status, body); }
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. أعد المحاولة.';
            } finally {
                this.loading = false;
            }
        },

        async create() {
            this.errorMessage = '';
            this.notice = '';
            const f = this.form;
            if (!f.academic_year_id || !f.study_level_id || !f.subject_id || !f.period_key) {
                this.errorMessage = 'اختر العام والمرحلة والمقرر وفترة الرصد.';
                return;
            }
            const payload = { academic_year_id: +f.academic_year_id, study_level_id: +f.study_level_id, subject_id: +f.subject_id, period_key: f.period_key, round: f.round };
            if (f.branch_id) { payload.branch_id = +f.branch_id; }
            if (f.teacher_name.trim()) { payload.teacher_name = f.teacher_name.trim(); }
            this.busy = true;
            try {
                const res = await fetch('/api/v1/marks/sheets', { method: 'POST', headers: HEADERS, credentials: 'same-origin', body: JSON.stringify(payload) });
                const body = await res.json().catch(() => ({}));
                if (res.ok && body.data && body.data.id) {
                    window.location.href = '/marks/sheets/' + body.data.id;
                    return;
                }
                this.errorMessage = this.explain(res.status, body);
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. أعد المحاولة.';
            } finally {
                this.busy = false;
            }
        },
    };
}
</script>
<script defer src="{{ asset('js/alpine.min.js') }}" onerror="this.onerror=null;this.src='https://cdn.jsdelivr.net/npm/alpinejs@3.14.1/dist/cdn.min.js'"></script>
</body>
</html>
