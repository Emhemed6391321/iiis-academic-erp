<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إعادة الاحتساب</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: var(--app-font-family); background: #f1f5f9; color: #0f172a; margin: 0; line-height: 1.6; }
        .page { max-width: 1200px; margin: 0 auto; padding: 16px; }
        .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; margin-bottom: 12px; }
        h1 { font-size: 20px; margin: 0; color: var(--primary-dark); }
        h2 { font-size: 16px; margin: 0 0 8px; color: var(--primary-dark); }
        .card { background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
        .filters { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; }
        .filters label { font-size: 13px; color: #475569; display: flex; flex-direction: column; gap: 3px; }
        select, input[type=text] { padding: 6px; border: 1px solid #94a3b8; border-radius: 6px; font-size: 14px; background: #fff; min-width: 150px; font-family: inherit; }
        button.btn { padding: 7px 16px; border-radius: 8px; border: 1px solid var(--primary-dark); background: var(--primary-dark); color: #fff; font-size: 14px; cursor: pointer; font-family: inherit; }
        button.btn[disabled] { opacity: .5; cursor: wait; }
        .wrap { overflow-x: auto; }
        table { border-collapse: collapse; width: 100%; background: #fff; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: right; font-size: 14px; }
        th { background: #e2e8f0; color: #334155; white-space: nowrap; }
        td.num { text-align: center; }
        .badge { display: inline-block; padding: 1px 10px; border-radius: 999px; font-size: 12px; border: 1px solid #94a3b8; background: #f8fafc; }
        .badge.warn { border-color: #d97706; background: #fffbeb; color: #92400e; }
        .badge.ok { border-color: #16a34a; background: #f0fdf4; color: #166534; }
        .facts { display: flex; flex-wrap: wrap; gap: 18px; font-size: 14px; }
        .small { font-size: 12px; color: #64748b; }
        #msg { display: none; padding: 8px 12px; border-radius: 8px; margin-bottom: 10px; font-size: 14px; }
        #msg.ok { display: block; background: #f0fdf4; border: 1px solid #16a34a; color: #166534; }
        #msg.err { display: block; background: #fef2f2; border: 1px solid #dc2626; color: #991b1b; }
        a { color: var(--primary-dark); }
    </style>
    @include('partials.service-page')
</head>
<body>
<div class="page">
    <div class="bar">
        <h1>إعادة الاحتساب</h1>
        @include('partials.back-link', ['href' => '/results?year=' . $yearId, 'label' => 'العودة إلى النتائج'])
    </div>
    @include('partials.page-guide', ['key' => 'results.recompute', 'steps' => [
        'اختر العام الدراسي، وإن أردت فرعاً واحداً اختره من «الفرع».',
        'اضغط «طلب معاينة»؛ المعاينة لا تغيّر أي نتيجة.',
        'راجع الأعداد قبل وبعد، وجدول القيود التي يتغير حكمها.',
        'اكتب ملاحظات الاعتماد (5 أحرف على الأقل) واضغط «اعتماد».',
        'بعد الاعتماد اضغط «تطبيق» لتتغير النتائج المخزنة.',
    ], 'tips' => [
        'الاعتماد والتطبيق يظهران فقط لمن يملك صلاحية الاعتماد.',
    ]])
    <div id="msg" role="status"></div>

    <div class="card">
        <p class="small">النتائج المخزنة لا تتغير عند تعديل القواعد. اطلب معاينة، راجع الفرق، ثم اعتمد وطبّق. المعاينة لا تغيّر أي نتيجة.</p>
        @if($canRequest)
            <form id="preview-form" class="filters" method="get" action="/results/recompute">
                <label>العام الدراسي
                    <select name="year" id="f-year">
                        @foreach($years as $y)
                            <option value="{{ $y->id }}" @selected((int) $yearId === (int) $y->id)>{{ $y->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label>الفرع
                    <select id="f-branch">
                        <option value="">كل الفروع</option>
                        @foreach($branches as $b)
                            <option value="{{ $b->id }}">{{ $b->name }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="btn" type="submit" id="btn-preview">طلب معاينة</button>
            </form>
        @endif
    </div>

@if($run === null)
    <div class="card small">لا توجد معاينة معروضة. اطلب معاينة جديدة للعام المختار.</div>
@else
    <div class="card" data-run="{{ $run['id'] }}">
        <h2>المعاينة <span class="badge {{ $run['status'] === 'APPLIED' ? 'ok' : 'warn' }}">{{ $statusLabels[$run['status']] ?? '-' }}</span></h2>
        <div class="facts">
            <span><b>القيود المفحوصة:</b> {{ $run['summary']['examined'] }}</span>
            <span><b>القيود التي يتغير حكمها:</b> {{ $run['summary']['changed'] }}</span>
            <span><b>قيود غير مكتملة الدرجات:</b> {{ count($run['incomplete']) }}</span>
        </div>
        <div class="wrap" style="margin-top:10px">
            <table>
                <thead><tr><th>القرار</th><th>قبل</th><th>بعد</th></tr></thead>
                <tbody>
                @foreach(\App\Services\Results\ResultLabels::outcomes() as $code => $label)
                    @if(($run['summary']['before'][$code] ?? 0) > 0 || ($run['summary']['after'][$code] ?? 0) > 0)
                        <tr><td>{{ $label }}</td><td class="num">{{ $run['summary']['before'][$code] ?? 0 }}</td><td class="num">{{ $run['summary']['after'][$code] ?? 0 }}</td></tr>
                    @endif
                @endforeach
                </tbody>
            </table>
        </div>
        @php($branchNames = $branches->pluck('name', 'id'))
        @if(count($run['summary']['by_branch']) > 0)
            <div class="wrap" style="margin-top:10px">
                <table>
                    <thead><tr><th>الفرع</th><th>المفحوصة</th><th>المتغيرة</th></tr></thead>
                    <tbody>
                    @foreach($run['summary']['by_branch'] as $bid => $row)
                        <tr><td>{{ $branchNames[$bid] ?? '-' }}</td><td class="num">{{ $row['examined'] }}</td><td class="num">{{ $row['changed'] }}</td></tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div style="margin-top:10px; display:flex; gap:8px; flex-wrap:wrap; align-items:center">
            @if($canApprove && $run['status'] === 'PREVIEWED')
                <input type="text" id="approve-notes" placeholder="ملاحظات الاعتماد (إلزامية)" aria-label="ملاحظات الاعتماد">
                <button class="btn" type="button" id="btn-approve" data-id="{{ $run['id'] }}">اعتماد</button>
            @endif
            @if($canApprove && $run['status'] === 'APPROVED')
                <button class="btn" type="button" id="btn-apply" data-id="{{ $run['id'] }}">تطبيق</button>
            @endif
        </div>
    </div>

    <div class="card">
        <h2>القيود التي يتغير حكمها</h2>
        @if(count($changes) === 0)
            <p class="small">لا يتغير حكم أي قيد.</p>
        @else
            <input type="search" id="change-search" placeholder="بحث باسم الطالب أو رقمه" style="padding:6px; border:1px solid #94a3b8; border-radius:6px; margin-bottom:8px; min-width:220px;">
            <div class="wrap">
                <table id="changes-table">
                    <thead><tr><th>الطالب</th><th>الرقم الأكاديمي</th><th>الدور</th><th>الحكم الحالي</th><th>الحكم بعد الاحتساب</th><th>مقررات متغيرة</th></tr></thead>
                    <tbody>
                    @foreach($changes as $c)
                        <tr>
                            <td><a href="/results/enrollments/{{ $c['enrollment_id'] }}">{{ $c['student_name'] ?? '-' }}</a></td>
                            <td class="num">{{ $c['academic_number'] ?? '-' }}</td>
                            <td>{{ \App\Services\Results\ResultLabels::round($c['round']) }}</td>
                            <td>{{ \App\Services\Results\ResultLabels::outcome($c['old_outcome']) }}</td>
                            <td>{{ \App\Services\Results\ResultLabels::outcome($c['new_outcome']) }}</td>
                            <td class="num">{{ count($c['subjects']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <p class="small">المعروض {{ count($changes) }} من {{ $run['summary']['changed'] }}.</p>
        @endif
    </div>
@endif
</div>

<script>
(function () {
    const msg = document.getElementById('msg');
    function show(ok, text) { msg.className = ok ? 'ok' : 'err'; msg.textContent = text; }
    async function post(url, body, button, then) {
        button.disabled = true;
        try {
            const res = await fetch(url, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify(body || {}),
            });
            const json = await res.json().catch(() => ({}));
            if (res.ok) { show(true, json.message || 'تمت العملية.'); setTimeout(() => then(json), 800); return; }
            const first = json.errors ? Object.values(json.errors)[0] : null;
            show(false, (json.message || 'تعذر تنفيذ العملية.') + (first ? ' ' + first.join(' ') : ''));
        } catch (e) { show(false, 'تعذر الاتصال بالخادم.'); }
        button.disabled = false;
    }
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
    const fy = document.getElementById('f-year'), fb = document.getElementById('f-branch');
    if (fy && fb) {
        const params = new URLSearchParams(location.search);
        if (!params.has('run') && restoreOnce('results.recompute', '/results/recompute', { elements: { year: fy, branch: fb } }, ['year'])) return;
        const saved = PageState.restore('results.recompute', { branch: '' });
        if (saved.branch && Array.from(fb.options).some(o => o.value === saved.branch)) fb.value = saved.branch;
        const keep = () => PageState.save('results.recompute', { year: fy.value, branch: fb.value }, { url: false });
        keep(); fy.addEventListener('change', keep); fb.addEventListener('change', keep);
    }
    const cs = document.getElementById('change-search');
    if (cs) cs.addEventListener('input', function () {
        const t = cs.value.trim().toLowerCase();
        document.querySelectorAll('#changes-table tbody tr').forEach(r => { r.style.display = !t || r.textContent.toLowerCase().includes(t) ? '' : 'none'; });
    });
    const runId = {{ $run ? (int) $run['id'] : 'null' }};
    const form = document.getElementById('preview-form');
    if (form) form.addEventListener('submit', function (e) {
        e.preventDefault();
        const body = { year: +document.getElementById('f-year').value };
        const branch = document.getElementById('f-branch').value;
        if (branch) body.branch_ids = [+branch];
        post('/api/v1/recompute-runs', body, document.getElementById('btn-preview'), function (json) {
            location.href = '/results/recompute?run=' + json.data.id;
        });
    });
    const approve = document.getElementById('btn-approve');
    if (approve) approve.addEventListener('click', function () {
        const notes = document.getElementById('approve-notes').value.trim();
        if (notes.length < 5) { show(false, 'ملاحظات الاعتماد مطلوبة (5 أحرف على الأقل).'); return; }
        post('/api/v1/recompute-runs/' + runId + '/approve', { notes: notes }, approve, () => location.reload());
    });
    const apply = document.getElementById('btn-apply');
    if (apply) apply.addEventListener('click', function () {
        if (!confirm('ستُغيَّر النتائج المخزنة وفق المعاينة المعتمدة. المتابعة؟')) return;
        post('/api/v1/recompute-runs/' + runId + '/apply', {}, apply, () => location.reload());
    });
})();
</script>
</body>
</html>
