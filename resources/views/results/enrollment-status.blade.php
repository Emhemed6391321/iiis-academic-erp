<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>الحالة السنوية</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: var(--app-font-family); background: #f1f5f9; color: #0f172a; margin: 0; line-height: 1.6; }
        .page { max-width: 1000px; margin: 0 auto; padding: 16px; }
        .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; margin-bottom: 12px; }
        h1 { font-size: 20px; margin: 0; color: var(--primary-dark); }
        h2 { font-size: 16px; margin: 0 0 8px; color: var(--primary-dark); }
        .card { background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
        .form { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; }
        label { font-size: 13px; color: #475569; display: flex; flex-direction: column; gap: 3px; }
        select, input[type=text], textarea { padding: 6px; border: 1px solid #94a3b8; border-radius: 6px; font-size: 14px; background: #fff; min-width: 140px; font-family: inherit; }
        textarea { width: 100%; min-height: 56px; }
        button.btn { padding: 7px 16px; border-radius: 8px; border: 1px solid var(--primary-dark); background: var(--primary-dark); color: #fff; font-size: 14px; cursor: pointer; font-family: inherit; }
        button.btn[disabled] { opacity: .5; cursor: wait; }
        table { border-collapse: collapse; width: 100%; background: #fff; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: right; font-size: 14px; vertical-align: top; }
        th { background: #e2e8f0; color: #334155; white-space: nowrap; }
        .wrap { overflow-x: auto; }
        .badge { display: inline-block; padding: 1px 10px; border-radius: 999px; font-size: 12px; border: 1px solid #94a3b8; background: #f8fafc; }
        .small { font-size: 12px; color: #64748b; }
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
        <h1>الحالة السنوية</h1>
        <a href="/" class="small">العودة إلى لوحة التحكم</a>
    </div>
    @include('partials.page-guide', ['key' => 'results.enrollment-status', 'steps' => [
        'اختر العام الدراسي.',
        'اكتب اسم الطالب أو رقمه الأكاديمي واخترهم من القائمة.',
        'يظهر جدول حالة القيد في كل عام؛ اضغط «تغيير» أمام العام المطلوب.',
        'اختر الحالة الجديدة، واكتب السبب (5 أحرف على الأقل)، ثم «حفظ».',
    ], 'tips' => [
        'إن لم يظهر زر «تغيير» فسبب المنع مكتوب في نفس السطر.',
    ]])
    <div id="msg" role="status"></div>

    <div class="card">
        <h2>اختيار الطالب</h2>
        <div class="form">
            <label>العام
                <select id="s-year">
                    @foreach($years as $y)
                        <option value="{{ $y->id }}" @selected((int) $yearId === (int) $y->id)>{{ $y->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>الطالب
                <div class="student-lookup" id="s-lookup" data-year="{{ $yearId }}" style="min-width:300px">
                    <input type="text" class="sl-input" placeholder="الاسم أو الرقم الأكاديمي" autocomplete="off">
                    <input type="hidden" class="sl-value" id="s-enrollment">
                    <div class="sl-list"></div>
                    <div class="small sl-note"></div>
                </div>
            </label>
        </div>
    </div>

    <div class="card" id="s-card" style="display:none">
        <h2>حالة القيد في كل عام</h2>
        <div class="wrap">
            <table>
                <thead><tr><th>العام</th><th>المستوى</th><th>الحالة الحالية</th><th></th></tr></thead>
                <tbody id="s-rows"></tbody>
            </table>
        </div>
    </div>

    <div class="card" id="s-form" style="display:none">
        <h2>تغيير الحالة</h2>
        <div class="small" id="s-target-note" style="margin-bottom:8px"></div>
        <div class="form">
            <label>الحالة الجديدة
                <select id="s-status">
                    @foreach($targets as $code => $label)
                        <option value="{{ $code }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
        </div>
        <label style="margin-top:8px">السبب
            <textarea id="s-reason" placeholder="اكتب سبب التغيير (5 أحرف على الأقل)"></textarea>
        </label>
        <button class="btn" type="button" id="s-save" style="margin-top:8px">حفظ</button>
    </div>
</div>

<script>
(function () {
    const msg = document.getElementById('msg');
    const API = '/api/v1/enrollment-status/';
    let chosen = null; // the enrollment id the change is sent for
    function show(ok, text) { msg.className = ok ? 'ok' : 'err'; msg.textContent = text; window.scrollTo(0, 0); }
    function problems(json) {
        let out = json.message || 'تعذر تنفيذ العملية.';
        if (json.errors) { Object.values(json.errors).forEach(function (v) { if (Array.isArray(v) && out.indexOf(v.join(' ')) === -1) { out += ' ' + v.join(' '); } }); }
        return out;
    }
    function cell(tr, text) { const td = document.createElement('td'); td.textContent = text || '-'; tr.appendChild(td); return td; }

    async function load(enrollmentId) {
        const card = document.getElementById('s-card');
        const form = document.getElementById('s-form');
        chosen = null;
        form.style.display = 'none';
        if (!enrollmentId) { card.style.display = 'none'; return; }
        try {
            const res = await fetch(API + enrollmentId, { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            const json = await res.json().catch(function () { return {}; });
            if (!res.ok) { show(false, problems(json)); card.style.display = 'none'; return; }
            const body = document.getElementById('s-rows');
            body.innerHTML = '';
            (json.data.rows || []).forEach(function (r) {
                const tr = document.createElement('tr');
                cell(tr, r.year_name);
                cell(tr, r.level_name);
                const st = cell(tr, '');
                const badge = document.createElement('span');
                badge.className = 'badge';
                badge.textContent = r.status_label;
                st.textContent = '';
                st.appendChild(badge);
                const act = document.createElement('td');
                if (r.can_change) {
                    const b = document.createElement('button');
                    b.type = 'button';
                    b.className = 'btn';
                    b.textContent = 'تغيير';
                    b.addEventListener('click', function () {
                        chosen = r.enrollment_id;
                        document.getElementById('s-target-note').textContent = 'عام ' + (r.year_name || '') + ' - الحالة الحالية: ' + r.status_label;
                        form.style.display = 'block';
                        document.getElementById('s-reason').focus();
                    });
                    act.appendChild(b);
                } else {
                    const note = document.createElement('span');
                    note.className = 'small';
                    note.textContent = r.block_reason || '';
                    act.appendChild(note);
                }
                tr.appendChild(act);
                body.appendChild(tr);
            });
            card.style.display = 'block';
        } catch (e) { show(false, 'تعذر الاتصال بالخادم.'); }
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
        const sel = document.getElementById('s-year');
        if (restoreOnce('results.enrollment-status', '/enrollment-status', { elements: { year: sel } }, ['year'])) return;
        PageState.save('results.enrollment-status', { year: sel.value }, { url: false });
    })();
    document.getElementById('s-year').addEventListener('change', function () { location.href = '/enrollment-status?year=' + encodeURIComponent(this.value); });
    document.getElementById('s-lookup').onLookupChange = function (id) { load(id); };

    document.getElementById('s-save').addEventListener('click', async function () {
        const button = this;
        const reason = document.getElementById('s-reason').value.trim();
        if (!chosen) { show(false, 'اختر القيد أولاً.'); return; }
        if (reason.length < 5) { show(false, 'سبب التغيير مطلوب (5 أحرف على الأقل).'); return; }
        button.disabled = true;
        try {
            const res = await fetch(API + chosen, { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, body: JSON.stringify({ status: document.getElementById('s-status').value, reason: reason }) });
            const json = await res.json().catch(function () { return {}; });
            if (res.ok) {
                show(true, json.message || 'تم تغيير الحالة.');
                document.getElementById('s-reason').value = '';
                await load(document.getElementById('s-enrollment').value);
            } else { show(false, problems(json)); }
        } catch (e) { show(false, 'تعذر الاتصال بالخادم.'); }
        button.disabled = false;
    });
})();
</script>
<script src="/js/student-lookup.js?v={{ @filemtime(public_path('js/student-lookup.js')) ?: '1' }}"></script>
</body>
</html>
