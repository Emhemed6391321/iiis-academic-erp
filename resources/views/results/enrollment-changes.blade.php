<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تغيير القيد</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: var(--app-font-family); background: #f1f5f9; color: #0f172a; margin: 0; line-height: 1.6; }
        .page { max-width: 1200px; margin: 0 auto; padding: 16px; }
        .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; margin-bottom: 12px; }
        h1 { font-size: 20px; margin: 0; color: var(--primary-dark); }
        h2 { font-size: 16px; margin: 0 0 8px; color: var(--primary-dark); }
        .card { background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
        .filters, .form { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; }
        label { font-size: 13px; color: #475569; display: flex; flex-direction: column; gap: 3px; }
        select, input[type=text], input[type=number], textarea { padding: 6px; border: 1px solid #94a3b8; border-radius: 6px; font-size: 14px; background: #fff; min-width: 140px; font-family: inherit; }
        textarea { width: 100%; min-height: 56px; }
        button.btn { padding: 7px 16px; border-radius: 8px; border: 1px solid var(--primary-dark); background: var(--primary-dark); color: #fff; font-size: 14px; cursor: pointer; font-family: inherit; }
        button.btn.alt { background: #fff; color: var(--primary-dark); }
        button.btn[disabled] { opacity: .5; cursor: wait; }
        table { border-collapse: collapse; width: 100%; background: #fff; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: right; font-size: 14px; vertical-align: top; }
        th { background: #e2e8f0; color: #334155; white-space: nowrap; }
        .wrap { overflow-x: auto; }
        .badge { display: inline-block; padding: 1px 10px; border-radius: 999px; font-size: 12px; border: 1px solid #94a3b8; background: #f8fafc; }
        .badge.warn { border-color: #d97706; background: #fffbeb; color: #92400e; }
        .badge.ok { border-color: #16a34a; background: #f0fdf4; color: #166534; }
        .badge.bad { border-color: #dc2626; background: #fef2f2; color: #991b1b; }
        .small { font-size: 12px; color: #64748b; }
        .actions { display: flex; flex-wrap: wrap; gap: 6px; align-items: end; }
        #msg { display: none; padding: 8px 12px; border-radius: 8px; margin-bottom: 10px; font-size: 14px; }
        #msg.ok { display: block; background: #f0fdf4; border: 1px solid #16a34a; color: #166534; }
        #msg.err { display: block; background: #fef2f2; border: 1px solid #dc2626; color: #991b1b; }
        a { color: var(--primary-dark); }
        .sl-list { display: flex; flex-direction: column; gap: 2px; }
        .sl-item { text-align: right; padding: 5px 8px; border: 1px solid #cbd5e1; border-radius: 6px; background: #f8fafc; font-family: inherit; font-size: 13px; cursor: pointer; }
        .sl-item:hover { background: #e2e8f0; }
    </style>
    @include('partials.service-page')
</head>
<body>
<div class="page">
    <div class="bar">
        <h1>تغيير القيد</h1>
        <a href="/" class="small">العودة إلى لوحة التحكم</a>
    </div>
    @include('partials.page-guide', ['key' => 'results.enrollment-changes', 'steps' => [
        'اختر نوع الطلب والحالة والفرع واضغط «عرض»، أو ابحث باسم الطالب أو رقم الطلب.',
        'لطلب جديد: اختر النوع والطالب، واكتب السبب، ثم «تقديم الطلب إلى الإدارة العامة».',
        'الاقتراحات تظهر بحالة اقتراح؛ اكتب السبب واضغط «رفع الاقتراح للإدارة العامة».',
        'الإدارة العامة تضغط «اعتماد» أو «رفض»، والملاحظات مطلوبة عند الرفض.',
        'بعد الاعتماد يُنفَّذ الطلب بزر «تنفيذ الطلب المعتمد».',
    ], 'tips' => [
        'زر «إلغاء» يطلب سبباً من 5 أحرف على الأقل.',
        'الأزرار الظاهرة تتبع صلاحيتك وحالة الطلب.',
    ]])
    <div id="msg" role="status"></div>

    <form method="get" action="/enrollment-changes" class="card" id="change-filters">
        <div class="filters">
            <label>نوع الطلب
                <select name="type">
                    <option value="">كل الأنواع</option>
                    @foreach($types as $code => $label)
                        <option value="{{ $code }}" @selected($typeFilter === $code)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>الحالة
                <select name="status">
                    <option value="">كل الحالات</option>
                    @foreach($statuses as $code => $label)
                        <option value="{{ $code }}" @selected($statusFilter === $code)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            @if($branches->isNotEmpty())
                <label>الفرع
                    <select name="branch">
                        <option value="">كل الفروع</option>
                        @foreach($branches as $b)
                            <option value="{{ $b->id }}" @selected((int) $branchId === (int) $b->id)>{{ $b->name }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <label>بحث
                <input type="search" id="change-search" placeholder="اسم الطالب أو رقم الطلب" style="padding:6px; border:1px solid #94a3b8; border-radius:6px; min-width:180px;">
            </label>
            <button class="btn" type="submit">عرض</button>
        </div>
    </form>

    @if($canRequest)
        <div class="card" id="request-card">
            <h2>تقديم طلب جديد</h2>
            <div class="form">
                <label>نوع الطلب
                    <select id="n-type">
                        @foreach($types as $code => $label)
                            <option value="{{ $code }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>الطالب
                    <div class="student-lookup" data-year="{{ $years->firstWhere('is_current', true)?->id }}" style="min-width:280px">
                        <input type="text" class="sl-input" placeholder="الاسم أو الرقم الأكاديمي" autocomplete="off">
                        <input type="hidden" class="sl-value" id="n-enrollment">
                        <div class="sl-list"></div>
                        <div class="small sl-note"></div>
                    </div>
                </label>
                <label>العام المستهدف (اختياري)
                    <select id="n-year">
                        <option value="">أول عام لاحق</option>
                        @foreach($years as $y)
                            <option value="{{ $y->id }}">{{ $y->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label>الصفة المطلوبة (لتغيير الصفة)
                    <select id="n-target">
                        <option value="">-</option>
                        @foreach($enrollmentTypes as $code => $label)
                            <option value="{{ $code }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
            <label style="margin-top:8px">السبب أو العذر
                <textarea id="n-reason" placeholder="اكتب السبب كما قدمه الطالب"></textarea>
            </label>
            <label style="margin-top:8px">مبرر الاستثناء من شرط سن الانتساب (عند الحاجة)
                <textarea id="n-age" placeholder="يُملأ فقط إذا كان عمر الطالب دون الحد الأدنى للعام المستهدف"></textarea>
            </label>
            <button class="btn" type="button" id="n-submit" style="margin-top:8px">تقديم الطلب إلى الإدارة العامة</button>
        </div>
    @endif

    <div class="card wrap">
        <table>
            <thead><tr><th>رقم الطلب</th><th>النوع</th><th>الطالب</th><th>الفرع</th><th>الحالة</th><th>التفاصيل</th><th>الإجراءات</th></tr></thead>
            <tbody>
            @forelse($rows as $r)
                <tr data-change="{{ $r['id'] }}">
                    <td>{{ $r['request_number'] }}</td>
                    <td>{{ $r['type_label'] }}<br><span class="small">{{ $r['origin_label'] }}</span></td>
                    <td>{{ $r['student_name'] ?? '-' }}<br><span class="small">قيد رقم {{ $r['enrollment_id'] }}</span></td>
                    <td>{{ $r['branch_name'] ?? '-' }}</td>
                    <td>
                        <span class="badge {{ $r['status'] === 'APPLIED' ? 'ok' : ($r['status'] === 'REJECTED' || $r['status'] === 'CANCELLED' ? 'bad' : 'warn') }}">{{ $r['status_label'] }}</span>
                        @if($r['decision_number'])<br><span class="small">القرار {{ $r['decision_number'] }}</span>@endif
                    </td>
                    <td>
                        @if($r['suggestion_label'])<div>سبب الاقتراح: {{ $r['suggestion_label'] }}</div>@endif
                        @if($r['reason'])<div>{{ $r['reason'] }}</div>@endif
                        @if($r['target_type_label'])<div class="small">الصفة المطلوبة: {{ $r['target_type_label'] }}</div>@endif
                        @if($r['target_year_name'])<div class="small">العام المستهدف: {{ $r['target_year_name'] }}</div>@endif
                        @if($r['age_exception_note'])<div class="small">استثناء السن: {{ $r['age_exception_note'] }}</div>@endif
                    </td>
                    <td>
                        <div class="actions">
                            @if($r['status'] === 'SUGGESTED' && $canRequest)
                                <label style="flex:1">سبب التقديم <input type="text" class="s-reason" placeholder="سبب رفع الاقتراح للإدارة العامة"></label>
                                <button class="btn submit-suggestion" type="button" data-id="{{ $r['id'] }}" data-enrollment="{{ $r['enrollment_id'] }}">رفع الاقتراح للإدارة العامة</button>
                            @endif
                            @if($r['can_decide'])
                                <label>ملاحظات القرار <input type="text" class="d-notes" placeholder="مطلوبة عند الرفض"></label>
                                <button class="btn decide" type="button" data-id="{{ $r['id'] }}" data-outcome="APPROVED">اعتماد</button>
                                <button class="btn alt decide" type="button" data-id="{{ $r['id'] }}" data-outcome="REJECTED">رفض</button>
                            @endif
                            @if($r['can_apply'])
                                <button class="btn apply" type="button" data-id="{{ $r['id'] }}">{{ $r['type'] === 'SUSPENSION' ? 'اعتماد الإيقاف نهائياً' : 'تنفيذ الطلب المعتمد' }}</button>
                            @endif
                            @if($r['can_cancel'])
                                <button class="btn alt cancel" type="button" data-id="{{ $r['id'] }}">إلغاء</button>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="small">لا توجد طلبات مطابقة.</td></tr>
            @endforelse
            </tbody>
        </table>
        @if(count($rows) >= 500)<p class="small">المعروض أحدث 500 طلب فقط. ضيّق البحث بالنوع أو الحالة أو الفرع.</p>@endif
    </div>
</div>

<script src="/js/student-lookup.js?v={{ @filemtime(public_path('js/student-lookup.js')) ?: '1' }}"></script>
<script>
(function () {
    const msg = document.getElementById('msg');
    function show(ok, text) { msg.className = ok ? 'ok' : 'err'; msg.textContent = text; window.scrollTo(0, 0); }
    function problems(json) {
        let out = json.message || 'تعذر تنفيذ العملية.';
        if (json.errors) { Object.values(json.errors).forEach(function (v) { if (Array.isArray(v)) { out += ' ' + v.join(' '); } }); }
        return out;
    }
    async function send(url, body, button) {
        if (button) button.disabled = true;
        try {
            const res = await fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, body: JSON.stringify(body || {}) });
            const json = await res.json().catch(function () { return {}; });
            if (res.ok) { show(true, json.message || 'تمت العملية.'); setTimeout(function () { location.reload(); }, 900); return; }
            show(false, problems(json));
        } catch (e) { show(false, 'تعذر الاتصال بالخادم.'); }
        if (button) button.disabled = false;
    }
    (function () {
        function restoreOnce(key, path, form, names) {
        const q = new URLSearchParams(location.search);
        if (names.some(n => q.has(n))) { sessionStorage.removeItem('pagestate.redirected.' + key); return false; }
        const flag = 'pagestate.redirected.' + key;
        if (sessionStorage.getItem(flag)) return false;
        const blank = {}; names.forEach(n => { blank[n] = ''; });
        const saved = PageState.restore(key, blank);
        const differs = names.some(n => saved[n] && form.elements[n] && saved[n] !== form.elements[n].value);
        if (!differs) return false;
        sessionStorage.setItem(flag, '1');
        const next = new URLSearchParams();
        names.forEach(n => { if (saved[n]) next.set(n, saved[n]); });
        location.replace(path + '?' + next.toString());
        return true;
    }
        const form = document.getElementById('change-filters'), key = 'results.enrollment-changes';
        if (restoreOnce(key, '/enrollment-changes', form, ['type', 'status', 'branch'])) return;
        const sb = document.getElementById('change-search');
        sb.value = PageState.restore(key, { q: '' }).q;
        const keep = () => PageState.save(key, { type: form.elements.type.value, status: form.elements.status.value, branch: form.elements.branch ? form.elements.branch.value : '', q: sb.value }, { url: false });
        const apply = () => {
            const t = sb.value.trim().toLowerCase();
            document.querySelectorAll('tr[data-change]').forEach(r => {
                r.style.display = !t || (r.children[0].textContent + ' ' + r.children[2].textContent).toLowerCase().includes(t) ? '' : 'none';
            });
            keep();
        };
        sb.addEventListener('input', apply);
        sb.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); });
        form.addEventListener('submit', keep); apply();
    })();
    function val(id) { const el = document.getElementById(id); return el ? el.value.trim() : ''; }

    const submit = document.getElementById('n-submit');
    if (submit) {
        submit.addEventListener('click', function () {
            if (!val('n-enrollment')) { show(false, 'اختر الطالب أولاً.'); return; }
            const body = { type: val('n-type'), enrollment_id: parseInt(val('n-enrollment'), 10), reason: val('n-reason') };
            if (val('n-year')) body.target_year_id = parseInt(val('n-year'), 10);
            if (val('n-target')) body.target_type = val('n-target');
            if (val('n-age')) body.age_exception_note = val('n-age');
            send('/api/v1/enrollment-changes', body, submit);
        });
    }
    document.querySelectorAll('.submit-suggestion').forEach(function (b) {
        b.addEventListener('click', function () {
            const row = b.closest('tr');
            send('/api/v1/enrollment-changes', { type: 'TYPE_CHANGE', enrollment_id: parseInt(b.dataset.enrollment, 10), reason: row.querySelector('.s-reason').value.trim() }, b);
        });
    });
    document.querySelectorAll('.decide').forEach(function (b) {
        b.addEventListener('click', function () {
            send('/api/v1/enrollment-changes/' + b.dataset.id + '/decide', { outcome: b.dataset.outcome, notes: b.closest('tr').querySelector('.d-notes').value.trim() }, b);
        });
    });
    document.querySelectorAll('.apply').forEach(function (b) {
        b.addEventListener('click', function () { send('/api/v1/enrollment-changes/' + b.dataset.id + '/apply', {}, b); });
    });
    document.querySelectorAll('.cancel').forEach(function (b) {
        b.addEventListener('click', function () {
            const reason = window.prompt('سبب الإلغاء (5 أحرف على الأقل):');
            if (reason) { send('/api/v1/enrollment-changes/' + b.dataset.id + '/cancel', { reason: reason }, b); }
        });
    });
})();
</script>
</body>
</html>
