<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>طلبات فك الاعتماد</title>
    <style>
        [x-cloak] { display: none !important; }
        * { box-sizing: border-box; }
        body { font-family: Cairo, Tahoma, Arial, sans-serif; background: #f1f5f9; color: #0f172a; margin: 0; line-height: 1.6; }
        .page { max-width: 1250px; margin: 0 auto; padding: 16px; }
        .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; margin-bottom: 12px; }
        h1 { font-size: 20px; margin: 0; color: #14268d; }
        .card { background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
        .filters { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; }
        .filters label { display: flex; flex-direction: column; font-size: 13px; color: #475569; gap: 2px; }
        select, textarea, input.q { padding: 6px; border: 1px solid #94a3b8; border-radius: 6px; font-size: 14px; background: #fff; font-family: inherit; }
        .msg { padding: 8px 12px; border-radius: 8px; margin-bottom: 10px; font-size: 14px; }
        .msg.err { background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; }
        .msg.info { background: #eff6ff; border: 1px solid #93c5fd; color: #1e3a8a; }
        .msg.okm { background: #f0fdf4; border: 1px solid #86efac; color: #166534; }
        .wrap { overflow-x: auto; }
        table { border-collapse: collapse; width: 100%; background: #fff; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: right; font-size: 14px; vertical-align: middle; }
        th { background: #e2e8f0; }
        td.num { text-align: center; white-space: nowrap; }
        .badge { display: inline-block; padding: 1px 10px; border-radius: 999px; font-size: 12px; border: 1px solid #94a3b8; background: #f8fafc; }
        .badge.warn { border-color: #d97706; background: #fffbeb; color: #92400e; }
        .badge.ok { border-color: #16a34a; background: #f0fdf4; color: #166534; }
        .badge.bad { border-color: #dc2626; background: #fef2f2; color: #991b1b; }
        button.btn { padding: 6px 14px; border-radius: 8px; border: 1px solid #14268d; background: #14268d; color: #fff; font-size: 14px; cursor: pointer; font-family: inherit; }
        button.btn.sec { background: #fff; color: #14268d; }
        button.btn.approve { background: #166534; border-color: #166534; }
        button.btn.back { background: #fff; color: #991b1b; border-color: #991b1b; }
        button.btn:disabled { opacity: .5; cursor: not-allowed; }
        a.link { color: #14268d; font-size: 13px; }
        .small { font-size: 12px; color: #64748b; }
        .overlay { position: fixed; inset: 0; background: rgba(15, 23, 42, .55); display: flex; align-items: center; justify-content: center; z-index: 50; padding: 12px; }
        .dialog { background: #fff; border-radius: 12px; max-width: 520px; width: 100%; padding: 16px 18px; }
        .dialog h2 { margin: 0 0 8px; font-size: 18px; color: #14268d; }
        .dialog textarea { width: 100%; min-height: 90px; }
        .dialog .actions { display: flex; gap: 8px; justify-content: flex-end; margin-top: 12px; }
        .reason { max-width: 260px; white-space: pre-wrap; }
    </style>
    @include('partials.service-page')
</head>
<body>
<div class="page" x-data="unlockInboxPage()" x-init="restoreState(); load()">
    <div class="bar">
        <h1>طلبات فك الاعتماد</h1>
        <div><a href="/" class="link">العودة إلى لوحة التحكم</a></div>
    </div>
    @include('partials.page-guide', ['key' => 'marks.unlock-requests', 'steps' => [
        'اختر الحالة (الافتراضي «قيد الانتظار») والفرع؛ تبقى الاختيارات محفوظة.',
        'ابحث برقم الطلب، أو باسم الطالب أو المقرر.',
        'اضغط «فتح الكشف» لمراجعة الدرجة وقراءة السبب.',
        'اضغط «موافقة» أو «رفض» (سبب الرفض إلزامي)، أو «سحب الطلب» لطلبك أنت.',
    ], 'tips' => [
        'الموافقة تفتح الخانة المطلوبة وحدها، ويصدر بها قرار مرقّم.',
    ]])

    <noscript><div class="msg err">يلزم تفعيل جافاسكربت لاستخدام شاشة طلبات فك الاعتماد.</div></noscript>

    <div class="msg info" x-show="loading">جارٍ تحميل الطلبات...</div>
    <div class="msg err" x-show="errorMessage" x-text="errorMessage"></div>
    <div class="msg okm" x-show="notice" x-text="notice"></div>

    <div class="card" id="unlock-filters">
        <div class="filters">
            <label>الحالة
                <select id="filter-status" x-model="filters.status" @change="saveState(); load()">
                    <option value="">كل الحالات</option>
                    <option value="PENDING">قيد الانتظار</option>
                    <option value="APPROVED">موافق عليه</option>
                    <option value="REJECTED">مرفوض</option>
                    <option value="CONSUMED">منتهٍ</option>
                    <option value="CANCELLED">مسحوب</option>
                </select>
            </label>
            @if ($branches->isNotEmpty())
                <label>الفرع
                    <select id="filter-branch" x-model="filters.branch_id" @change="saveState(); load()">
                        <option value="">كل الفروع</option>
                        @foreach ($branches as $branch)
                            <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <label>رقم الطلب
                <input class="q" id="filter-q" type="text" x-model="filters.q" @change="saveState()" @keydown.enter.prevent="saveState(); load()" placeholder="UR-" dir="ltr">
            </label>
            <label>الطالب أو المقرر
                <input type="text" id="filter-search" x-model="search" @input="saveState()" placeholder="الاسم أو الرقم الأكاديمي">
            </label>
            <button type="button" class="btn sec" @click="load()" :disabled="loading">تحديث</button>
        </div>
    </div>

    <div class="card">
        <div class="small" style="margin-bottom:6px" x-text="'عدد الطلبات: ' + visibleRows.length"></div>
        <div class="wrap">
            <table id="unlock-requests">
                <thead>
                    <tr>
                        <th>رقم الطلب</th>
                        <th>الفرع</th>
                        <th>الطالب</th>
                        <th>المقرر</th>
                        <th>الدرجة الحالية</th>
                        <th>الدرجة المطلوبة</th>
                        <th>السبب</th>
                        <th>مقدّم الطلب</th>
                        <th>الحالة</th>
                        <th>الإجراء</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="row in visibleRows" :key="row.id">
                        <tr>
                            <td class="num"><span dir="ltr" x-text="row.request_number"></span><div class="small" x-show="row.origin_type === 'APPEAL'">من تظلم</div></td>
                            <td x-text="row.branch_name || '-'"></td>
                            <td><span x-text="row.student_name || '-'"></span><div class="small" x-text="row.academic_number || ''"></div></td>
                            <td><span x-text="row.subject_name || '-'"></span><div class="small" x-text="periodLabel(row.period_key)"></div></td>
                            <td class="num" x-text="shown(row.current_value, row.current_status)"></td>
                            <td class="num" x-text="shown(row.requested_value, row.requested_status)"></td>
                            <td class="reason" x-text="row.reason"></td>
                            <td><span x-text="row.requested_by_name || '-'"></span><div class="small" x-text="row.requested_at || ''"></div></td>
                            <td>
                                <span class="badge" :class="statusClass(row.status)" x-text="statusLabel(row.status)"></span>
                                <div class="small" x-show="row.decision_number">القرار <span dir="ltr" x-text="row.decision_number"></span></div>
                                <div class="small" x-show="row.decision_notes" x-text="row.decision_notes"></div>
                            </td>
                            <td class="num">
                                <a class="link" :href="'/marks/sheets/' + row.sheet_id" target="_blank" rel="noopener">فتح الكشف</a>
                                @if ($canDecide)
                                    <button type="button" class="btn approve" x-show="row.can_decide" @click="askApprove(row)" :disabled="busy">موافقة</button>
                                    <button type="button" class="btn back" x-show="row.can_decide" @click="askReject(row)" :disabled="busy">رفض</button>
                                @endif
                                <button type="button" class="btn sec" x-show="row.can_cancel" @click="cancel(row)" :disabled="busy">سحب الطلب</button>
                            </td>
                        </tr>
                    </template>
                    <tr x-show="!loading && visibleRows.length === 0">
                        <td colspan="10" class="small">لا توجد طلبات فك اعتماد مطابقة.</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div class="small" style="margin-top:8px">يفتح قبول الطلب الخانة المطلوبة وحدها؛ يعدّلها الفرع ثم يعيد الاعتماد فتُقفل من جديد. لا يبتّ في الطلبات إلا مدير مكتب الدراسة والامتحانات.</div>
    </div>

    <div class="overlay" x-show="dialog !== ''" x-cloak>
        <div class="dialog" x-show="dialog === 'approve'" x-cloak>
            <h2>الموافقة على فك الاعتماد</h2>
            <p>ستُفتح درجة <b x-text="current.student_name"></b> في مقرر <b x-text="current.subject_name"></b> وحدها للتعديل، ويصدر بذلك قرار مرقّم. هل تريد المتابعة؟</p>
            <label for="approve-notes" class="small">ملاحظات (اختيارية)</label>
            <textarea id="approve-notes" x-model="notes" maxlength="1000"></textarea>
            <div class="msg err" x-show="dialogError" x-text="dialogError"></div>
            <div class="actions">
                <button type="button" class="btn sec" @click="closeDialog()" :disabled="busy">إلغاء</button>
                <button type="button" class="btn approve" @click="decide('APPROVED')" :disabled="busy" x-text="busy ? 'جارٍ التنفيذ...' : 'تأكيد الموافقة'"></button>
            </div>
        </div>
        <div class="dialog" x-show="dialog === 'reject'" x-cloak>
            <h2>رفض طلب فك الاعتماد</h2>
            <p>سيُرفض طلب <b x-text="current.student_name"></b> في مقرر <b x-text="current.subject_name"></b> وتبقى الدرجة مقفلة. اكتب سبب الرفض (إلزامي):</p>
            <label for="reject-notes" class="small">سبب الرفض</label>
            <textarea id="reject-notes" x-model="notes" maxlength="1000" placeholder="مثال: الدرجة مطابقة لورقة الإجابة"></textarea>
            <div class="msg err" x-show="dialogError" x-text="dialogError"></div>
            <div class="actions">
                <button type="button" class="btn sec" @click="closeDialog()" :disabled="busy">إلغاء</button>
                <button type="button" class="btn back" @click="decide('REJECTED')" :disabled="busy || notes.trim().length < 5" x-text="busy ? 'جارٍ التنفيذ...' : 'تأكيد الرفض'"></button>
            </div>
        </div>
    </div>
</div>

<script>
function unlockInboxPage() {
    const PERIODS = @json($periods);
    const STATUSES = { PENDING: 'قيد الانتظار', APPROVED: 'موافق عليه', REJECTED: 'مرفوض', CONSUMED: 'منتهٍ', CANCELLED: 'مسحوب' };
    const CLASSES = { PENDING: 'warn', APPROVED: 'ok', REJECTED: 'bad', CONSUMED: '', CANCELLED: '' };
    const ENTRY = { VALUE: 'درجة', EMPTY: 'فارغة', ABSENT_EXCUSED: 'غائب بعذر', ABSENT_UNEXCUSED: 'غائب بدون عذر', CHEATING: 'غش' };
    const HEADERS = { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };

    return {
        rows: [],
        search: '',
        get visibleRows() {
            const q = this.search.trim().toLowerCase();
            return q ? this.rows.filter(r => [r.student_name, r.academic_number, r.subject_name].some(v => String(v || '').toLowerCase().includes(q))) : this.rows;
        },
        restoreState() {
            const f = PageState.restore('marks.unlock-requests', { status: this.filters.status, branch_id: '', q: '', s: '' });
            this.filters = { status: f.status, branch_id: f.branch_id, q: f.q };
            this.search = f.s;
        },
        saveState() { PageState.save('marks.unlock-requests', { ...this.filters, s: this.search }); },
        filters: { status: 'PENDING', branch_id: '', q: '' },
        loading: false,
        busy: false,
        errorMessage: '',
        notice: '',
        dialog: '',
        dialogError: '',
        current: {},
        notes: '',

        periodLabel(key) { return PERIODS[key] || ''; },
        statusLabel(s) { return STATUSES[s] || '-'; },
        statusClass(s) { return CLASSES[s] || ''; },
        shown(value, status) {
            if (status && status !== 'VALUE') { return ENTRY[status] || '-'; }
            return value === null || value === undefined ? '-' : value;
        },

        async load() {
            this.loading = true;
            this.errorMessage = '';
            const q = new URLSearchParams();
            Object.entries(this.filters).forEach(([k, v]) => { if (v) { q.set(k, v); } });
            try {
                const res = await fetch('/api/v1/marks/unlock-requests' + (q.toString() ? '?' + q.toString() : ''), { headers: HEADERS, credentials: 'same-origin' });
                const body = await res.json().catch(() => ({}));
                if (res.ok) { this.rows = body.data || []; } else { this.errorMessage = this.explain(res.status, body); }
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. أعد المحاولة.';
            } finally {
                this.loading = false;
            }
        },

        explain(status, body) {
            if (status === 403) { return 'ليست لديك صلاحية لهذا الإجراء.'; }
            if (status === 423) { return 'وحدة رصد الدرجات مغلقة حالياً.'; }
            return body.message || 'تعذّر تنفيذ العملية.';
        },

        askApprove(row) { this.current = row; this.notes = ''; this.dialogError = ''; this.dialog = 'approve'; },
        askReject(row) { this.current = row; this.notes = ''; this.dialogError = ''; this.dialog = 'reject'; },
        closeDialog() { if (!this.busy) { this.dialog = ''; } },

        async post(path, payload, doneMessage) {
            this.busy = true;
            this.dialogError = '';
            try {
                const res = await fetch(`/api/v1/marks/unlock-requests/${this.current.id}/${path}`, {
                    method: 'POST', headers: HEADERS, credentials: 'same-origin', body: JSON.stringify(payload)
                });
                const body = await res.json().catch(() => ({}));
                if (res.ok) {
                    this.dialog = '';
                    this.notice = body.message || doneMessage;
                    await this.load();
                } else {
                    const text = this.explain(res.status, body);
                    if (this.dialog) { this.dialogError = text; } else { this.errorMessage = text; }
                    if (res.status === 422 || res.status === 409) { await this.load(); }
                }
            } catch (e) {
                const text = 'تعذّر الاتصال بالخادم. لم تُنفَّذ العملية، أعد المحاولة.';
                if (this.dialog) { this.dialogError = text; } else { this.errorMessage = text; }
            } finally {
                this.busy = false;
            }
        },

        decide(outcome) { return this.post('decide', { outcome: outcome, notes: this.notes.trim() }, 'تم تسجيل القرار.'); },
        cancel(row) {
            if (!window.confirm('هل تريد سحب طلب فك الاعتماد ' + row.request_number + '؟')) { return; }
            this.current = row;
            return this.post('cancel', {}, 'سُحب الطلب.');
        }
    };
}
</script>
<script defer src="{{ asset('js/alpine.min.js') }}" onerror="this.onerror=null;this.src='https://cdn.jsdelivr.net/npm/alpinejs@3.14.1/dist/cdn.min.js'"></script>
</body>
</html>
