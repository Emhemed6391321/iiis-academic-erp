<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>التظلمات</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: var(--app-font-family); background: #f1f5f9; color: #0f172a; margin: 0; line-height: 1.6; }
        .page { max-width: 1200px; margin: 0 auto; padding: 16px; }
        .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; margin-bottom: 12px; }
        h1 { font-size: 20px; margin: 0; color: var(--primary-dark); }
        h2 { font-size: 16px; margin: 0 0 8px; color: var(--primary-dark); }
        .card { background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
        .filters { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; }
        .filters label, .form label { font-size: 13px; color: #475569; display: flex; flex-direction: column; gap: 3px; }
        select, input[type=text], input[type=number], textarea { padding: 6px; border: 1px solid #94a3b8; border-radius: 6px; font-size: 14px; background: #fff; min-width: 140px; font-family: inherit; }
        textarea { width: 100%; min-height: 60px; }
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
        .form { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; }
        .checks { display: flex; flex-wrap: wrap; gap: 12px; margin: 6px 0; }
        .checks label { flex-direction: row; align-items: center; gap: 6px; font-size: 14px; color: #0f172a; }
        details { margin-top: 6px; }
        summary { cursor: pointer; color: var(--primary-dark); font-size: 13px; }
        .sub { border-top: 1px dashed #cbd5e1; padding: 6px 0; }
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
        <h1>التظلمات</h1>
        <a href="/" class="small">العودة إلى لوحة التحكم</a>
    </div>
    @include('partials.page-guide', ['key' => 'results.appeals', 'steps' => [
        'اختر العام والحالة والفرع واضغط «عرض»، أو ابحث عن طعن باسم الطالب أو رقم الطعن.',
        'لتقديم طعن: ابحث عن الطالب، اختر الدور، ثم «عرض المقررات المتاحة للطعن».',
        'علّم المقررات، واكتب أسباب الطعن، واضغط «تقديم الطعن».',
        'الفرع يفتح «مراجعة الفرع» ويدخل القيم ثم «حفظ المراجعة»، ثم يرفع التقرير ويحيل الطعن للإدارة العامة.',
        'الإدارة العامة تختار القرار وتكتب المبررات ثم «إصدار القرار».',
    ], 'tips' => [
        'الخطوات الظاهرة لك تتبع صلاحيتك.',
        'مبررات القرار وملاحظات المراجعة إلزامية.',
    ]])
    <div id="msg" role="status"></div>

    <form method="get" action="/appeals" class="card" id="appeal-filters">
        <div class="filters">
            <label>العام الدراسي
                <select name="year">
                    <option value="">كل الأعوام</option>
                    @foreach($years as $y)
                        <option value="{{ $y->id }}" @selected((int) $yearId === (int) $y->id)>{{ $y->name }}</option>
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
            <label>الدور
                <select id="appeal-round">
                    <option value="">كل الأدوار</option>
                    @foreach(collect($rows)->pluck('round_label')->unique()->filter() as $rl)
                        <option value="{{ $rl }}">{{ $rl }}</option>
                    @endforeach
                </select>
            </label>
            <label>بحث
                <input type="search" id="appeal-search" placeholder="اسم الطالب أو رقم الطعن" style="padding:6px; border:1px solid #94a3b8; border-radius:6px; min-width:180px;">
            </label>
            <button class="btn" type="submit">عرض</button>
        </div>
    </form>

    @if($canFile)
        <div class="card" id="file-card">
            <h2>تقديم طعن جديد</h2>
            <div class="form">
                <label>الطالب
                    <div class="student-lookup" data-year="{{ $yearId ?? $years->firstWhere('is_current', true)?->id }}" style="min-width:280px">
                        <input type="text" class="sl-input" placeholder="الاسم أو الرقم الأكاديمي" autocomplete="off">
                        <input type="hidden" class="sl-value" id="f-enrollment">
                        <div class="sl-list"></div>
                        <div class="small sl-note"></div>
                    </div>
                </label>
                <label>الدور
                    <select id="f-round">
                        @foreach($rounds as $code => $label)
                            <option value="{{ $code }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="btn alt" type="button" id="f-load">عرض المقررات المتاحة للطعن</button>
            </div>
            <div id="f-info" class="small"></div>
            <div class="checks" id="f-subjects"></div>
            <label style="display:none" id="f-reason-wrap">أسباب الطعن
                <textarea id="f-reason" placeholder="اكتب أسباب الطعن كما قدمها الطالب"></textarea>
            </label>
            <button class="btn" type="button" id="f-submit" style="display:none; margin-top:8px">تقديم الطعن</button>
        </div>
    @endif

    <div class="card wrap">
        <table>
            <thead><tr><th>رقم الطعن</th><th>الطالب</th><th>الفرع</th><th>الدور</th><th>الحالة</th><th>آخر موعد</th><th>التفاصيل والإجراءات</th></tr></thead>
            <tbody>
            @forelse($rows as $a)
                <tr data-appeal="{{ $a['id'] }}">
                    <td>{{ $a['appeal_number'] }}</td>
                    <td>{{ $a['student_name'] ?? '-' }}</td>
                    <td>{{ $a['branch_name'] ?? '-' }}</td>
                    <td>{{ $a['round_label'] }}</td>
                    <td>
                        <span class="badge {{ $a['status'] === 'DECIDED' ? 'ok' : ($a['status'] === 'ESCALATED' ? 'warn' : '') }}">{{ $a['status_label'] }}</span>
                        @if($a['correction_pending'])<br><span class="badge warn">التصحيح قيد التنفيذ</span>@endif
                    </td>
                    <td class="small">{{ $a['deadline_at'] ? \Illuminate\Support\Carbon::parse($a['deadline_at'])->format('Y-m-d H:i') : '-' }}</td>
                    <td>
                        <div class="small">{{ $a['filing_reason'] }}</div>
                        @foreach($a['subjects'] as $s)
                            <div class="sub" data-subject="{{ $s['subject_id'] }}">
                                <b>{{ $s['subject_name'] }}</b> - {{ $s['review_outcome_label'] }}
                                @if($s['recorded_mark'] !== null) <span class="small">(درجة النظام {{ $s['recorded_mark'] }})</span>@endif
                                @if($s['unlock_status_label']) <span class="badge">{{ $s['unlock_status_label'] }}</span>@endif
                                @if($s['inside_vs_outside_match'] !== null || $s['system_vs_paper_match'] !== null || $s['system_vs_teacher_match'] !== null)
                                    <div class="small">
                                        الورقة الداخلية والخارجية: {{ $s['inside_vs_outside_match'] === null ? '-' : ($s['inside_vs_outside_match'] ? 'متطابقتان' : 'مختلفتان') }}
                                        | النظام والورقة: {{ $s['system_vs_paper_match'] === null ? '-' : ($s['system_vs_paper_match'] ? 'متطابقان' : 'مختلفان') }}
                                        | النظام وكشف المدرس: {{ $s['system_vs_teacher_match'] === null ? '-' : ($s['system_vs_teacher_match'] ? 'متطابقان' : 'مختلفان') }}
                                    </div>
                                @endif
                            </div>
                        @endforeach

                        @if($a['branch_report'])
                            <div class="small">تقرير الفرع: {{ $a['branch_report'] }}</div>
                        @endif
                        @if($a['has_report'] && ($canReview || $canDecide))
                            <a class="small" href="/api/v1/appeals/{{ $a['id'] }}/report" target="_blank" rel="noopener">فتح التقرير المرفق</a>
                        @endif
                        @if($a['decision_notes'])
                            <div class="small">قرار الإدارة: {{ $a['decision_notes'] }}</div>
                        @endif

                        @if($canReview && in_array($a['status'], ['FILED', 'UNDER_REVIEW'], true))
                            <details>
                                <summary>مراجعة الفرع</summary>
                                <div class="review" data-id="{{ $a['id'] }}">
                                    @foreach($a['subjects'] as $s)
                                        <div class="sub review-row" data-subject="{{ $s['subject_id'] }}">
                                            <b>{{ $s['subject_name'] }}</b>
                                            <div class="form">
                                                <label>الورقة الداخلية <input type="number" step="0.01" min="0" class="v-inside" value="{{ $s['inside_paper_value'] }}"></label>
                                                <label>الورقة الخارجية <input type="number" step="0.01" min="0" class="v-outside" value="{{ $s['outside_paper_value'] }}"></label>
                                                <label>كشف المدرس <input type="number" step="0.01" min="0" class="v-teacher" value="{{ $s['teacher_sheet_value'] }}"></label>
                                                <label>النتيجة
                                                    <select class="v-outcome">
                                                        <option value="CONFIRMED" @selected($s['review_outcome'] !== 'CORRECTION')>الدرجة صحيحة</option>
                                                        <option value="CORRECTION" @selected($s['review_outcome'] === 'CORRECTION')>تصحيح الدرجة</option>
                                                    </select>
                                                </label>
                                                <label>الخانة المراد تصحيحها
                                                    <select class="v-mark">
                                                        <option value="">-</option>
                                                        @foreach($s['candidate_marks'] as $m)
                                                            <option value="{{ $m['id'] }}" @selected($s['mark_id'] === $m['id'])>{{ $m['label'] }}{{ $m['value'] !== null ? ' (' . $m['value'] . ')' : '' }}</option>
                                                        @endforeach
                                                    </select>
                                                </label>
                                                <label>الدرجة الصحيحة <input type="number" step="1" min="0" class="v-corrected" value="{{ $s['corrected_value'] === null ? '' : (float) $s['corrected_value'] }}"></label>
                                            </div>
                                        </div>
                                    @endforeach
                                    <label>ملاحظات المراجعة <textarea class="v-notes" placeholder="ملاحظات المراجعة (إلزامية)"></textarea></label>
                                    <button class="btn alt save-review" type="button" data-id="{{ $a['id'] }}">حفظ المراجعة</button>
                                </div>
                                @if($a['status'] === 'UNDER_REVIEW')
                                    <div class="form" style="margin-top:8px">
                                        <label>التقرير المفصل (PDF أو صورة) <input type="file" class="r-file" accept=".pdf,.jpg,.jpeg,.png,.webp"></label>
                                        <label style="flex:1">نص تقرير الفرع <textarea class="r-text" placeholder="ملخص تقرير الفرع"></textarea></label>
                                        <button class="btn submit-report" type="button" data-id="{{ $a['id'] }}">رفع التقرير وإحالة الطعن للإدارة العامة</button>
                                    </div>
                                @endif
                            </details>
                        @endif

                        @if($canDecide && $a['status'] === 'ESCALATED')
                            <details open>
                                <summary>قرار الإدارة العامة</summary>
                                <div class="form">
                                    <label>القرار
                                        <select class="d-decision">
                                            <option value="CONFIRMED">تثبيت النتيجة</option>
                                            <option value="CORRECTION">تصحيح الدرجات المطعون فيها</option>
                                        </select>
                                    </label>
                                    <label style="flex:1">مبررات القرار <textarea class="d-notes" placeholder="مبررات القرار (إلزامية)"></textarea></label>
                                    <button class="btn decide" type="button" data-id="{{ $a['id'] }}">إصدار القرار</button>
                                </div>
                            </details>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="small">لا توجد طعون مطابقة.</td></tr>
            @endforelse
            </tbody>
        </table>
        @if(count($rows) >= 500)<p class="small">المعروض أحدث 500 طعن فقط. ضيّق البحث بالعام أو الحالة أو الفرع.</p>@endif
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
    async function send(method, url, body, button, isForm) {
        if (button) button.disabled = true;
        try {
            const headers = { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
            if (!isForm) headers['Content-Type'] = 'application/json';
            const res = await fetch(url, { method: method, credentials: 'same-origin', headers: headers, body: isForm ? body : JSON.stringify(body || {}) });
            const json = await res.json().catch(function () { return {}; });
            if (res.ok) { show(true, json.message || 'تمت العملية.'); setTimeout(function () { location.reload(); }, 900); return json; }
            show(false, problems(json));
        } catch (e) { show(false, 'تعذر الاتصال بالخادم.'); }
        if (button) button.disabled = false;
        return null;
    }
    async function get(url) {
        const res = await fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
        return { ok: res.ok, json: await res.json().catch(function () { return {}; }) };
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
        const form = document.getElementById('appeal-filters'), key = 'results.appeals';
        if (restoreOnce(key, '/appeals', form, ['year', 'status', 'branch'])) return;
        const rd = document.getElementById('appeal-round'), sb = document.getElementById('appeal-search');
        const saved = PageState.restore(key, { round: '', q: '' });
        if (Array.from(rd.options).some(o => o.value === saved.round)) rd.value = saved.round;
        sb.value = saved.q;
        const keep = () => PageState.save(key, { year: form.elements.year.value, status: form.elements.status.value, branch: form.elements.branch ? form.elements.branch.value : '', round: rd.value, q: sb.value }, { url: false });
        const apply = () => {
            const t = sb.value.trim().toLowerCase();
            document.querySelectorAll('tr[data-appeal]').forEach(r => {
                const c = r.children;
                r.style.display = (!t || (c[0].textContent + ' ' + c[1].textContent).toLowerCase().includes(t)) && (!rd.value || c[3].textContent.trim() === rd.value) ? '' : 'none';
            });
            keep();
        };
        rd.addEventListener('change', apply); sb.addEventListener('input', apply);
        sb.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); });
        form.addEventListener('submit', keep); apply();
    })();
    const load = document.getElementById('f-load');
    if (load) {
        load.addEventListener('click', async function () {
            const enrollment = document.getElementById('f-enrollment').value;
            const round = document.getElementById('f-round').value;
            if (!enrollment) { show(false, 'اختر الطالب أولاً.'); return; }
            const r = await get('/api/v1/appeals/eligible-subjects?enrollment_id=' + encodeURIComponent(enrollment) + '&round=' + encodeURIComponent(round));
            if (!r.ok) { show(false, problems(r.json)); return; }
            const d = r.json.data;
            const box = document.getElementById('f-subjects');
            box.innerHTML = '';
            d.subjects.forEach(function (s) {
                const l = document.createElement('label');
                const c = document.createElement('input');
                c.type = 'checkbox'; c.value = s.id;
                l.appendChild(c); l.appendChild(document.createTextNode(' ' + (s.name || '') + ' - ' + s.outcome_label));
                box.appendChild(l);
            });
            let info = d.max_subjects !== null ? 'الحد الأعلى للمقررات: ' + d.max_subjects + '. ' : '';
            if (d.deadline_at) info += 'آخر موعد لتقديم الطعن: ' + d.deadline_at.substring(0, 16).replace('T', ' ') + '. ';
            if (d.open_appeal_id) info += 'يوجد طعن مفتوح لهذا الطالب في هذا الدور.';
            if (!d.subjects.length) info += 'لا توجد مقررات متاحة للطعن.';
            document.getElementById('f-info').textContent = info;
            const has = d.subjects.length > 0;
            document.getElementById('f-reason-wrap').style.display = has ? 'flex' : 'none';
            document.getElementById('f-submit').style.display = has ? 'inline-block' : 'none';
        });
    }
    const submit = document.getElementById('f-submit');
    if (submit) {
        submit.addEventListener('click', function () {
            const ids = Array.from(document.querySelectorAll('#f-subjects input:checked')).map(function (c) { return +c.value; });
            if (!ids.length) { show(false, 'اختر مقرراً واحداً على الأقل.'); return; }
            send('POST', '/api/v1/appeals', {
                enrollment_id: +document.getElementById('f-enrollment').value, round: document.getElementById('f-round').value,
                subject_ids: ids, reason: document.getElementById('f-reason').value.trim(),
            }, submit);
        });
    }

    document.querySelectorAll('button.save-review').forEach(function (b) {
        b.addEventListener('click', function () {
            const box = b.closest('.review');
            const subjects = Array.from(box.querySelectorAll('.review-row')).map(function (row) {
                const num = function (sel) { const v = row.querySelector(sel).value; return v === '' ? null : +v; };
                const mark = row.querySelector('.v-mark').value;
                return {
                    subject_id: +row.dataset.subject, inside_paper_value: num('.v-inside'), outside_paper_value: num('.v-outside'),
                    teacher_sheet_value: num('.v-teacher'), review_outcome: row.querySelector('.v-outcome').value,
                    mark_id: mark === '' ? null : +mark, corrected_value: num('.v-corrected'),
                };
            });
            send('PUT', '/api/v1/appeals/' + b.dataset.id + '/review', { subjects: subjects, notes: box.querySelector('.v-notes').value.trim() }, b);
        });
    });
    document.querySelectorAll('button.submit-report').forEach(function (b) {
        b.addEventListener('click', function () {
            const holder = b.parentElement;
            const file = holder.querySelector('.r-file').files[0];
            if (!file) { show(false, 'اختر ملف التقرير المفصل.'); return; }
            const fd = new FormData();
            fd.append('report', file); fd.append('branch_report', holder.querySelector('.r-text').value.trim());
            send('POST', '/api/v1/appeals/' + b.dataset.id + '/submit-report', fd, b, true);
        });
    });
    document.querySelectorAll('button.decide').forEach(function (b) {
        b.addEventListener('click', function () {
            const holder = b.parentElement;
            const notes = holder.querySelector('.d-notes').value.trim();
            if (notes.length < 5) { show(false, 'مبررات القرار مطلوبة (5 أحرف على الأقل).'); return; }
            send('POST', '/api/v1/appeals/' + b.dataset.id + '/decide', { decision: holder.querySelector('.d-decision').value, notes: notes }, b);
        });
    });
})();
</script>
</body>
</html>
