<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $mode === 'board' ? 'لوحة الاعتماد المركزي' : 'إعلان النتائج' }}</title>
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
        button.btn.alt { background: #fff; color: var(--primary-dark); }
        button.btn[disabled] { opacity: .5; cursor: wait; }
        .wrap { overflow-x: auto; }
        table { border-collapse: collapse; width: 100%; background: #fff; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: right; font-size: 14px; }
        th { background: #e2e8f0; color: #334155; white-space: nowrap; }
        td.num { text-align: center; }
        .badge { display: inline-block; padding: 1px 10px; border-radius: 999px; font-size: 12px; border: 1px solid #94a3b8; background: #f8fafc; }
        .badge.warn { border-color: #d97706; background: #fffbeb; color: #92400e; }
        .badge.ok { border-color: #16a34a; background: #f0fdf4; color: #166534; }
        .badge.bad { border-color: #dc2626; background: #fef2f2; color: #991b1b; }
        .steps { display: flex; flex-wrap: wrap; gap: 8px; margin: 6px 0 10px; }
        .step { padding: 4px 14px; border-radius: 999px; border: 1px solid #cbd5e1; background: #f8fafc; font-size: 13px; color: #64748b; }
        .step.done { border-color: #16a34a; background: #f0fdf4; color: #166534; }
        .step.now { border-color: var(--primary-dark); background: rgb(var(--shade-d-100, 224 231 255)); color: var(--primary-dark); font-weight: 700; }
        .facts { display: flex; flex-wrap: wrap; gap: 18px; font-size: 14px; }
        .facts b { color: #334155; }
        .small { font-size: 12px; color: #64748b; }
        #msg { display: none; padding: 8px 12px; border-radius: 8px; margin-bottom: 10px; font-size: 14px; }
        #msg.ok { display: block; background: #f0fdf4; border: 1px solid #16a34a; color: #166534; }
        #msg.err { display: block; background: #fef2f2; border: 1px solid #dc2626; color: #991b1b; }
        @media print { .bar, form, #msg, .card:not(#out-card), #out-actions { display: none !important; } #out-card { border: 0; padding: 0; margin: 0; } .page { max-width: none; padding: 0; } body { background: #fff; } @page { size: A4; margin: 10mm 12mm 12mm; @bottom-center { content: "صفحة " counter(page) " من " counter(pages); font: 8pt 'IBM Plex Sans Arabic', sans-serif; color: #64748b; } } }
        a { color: var(--primary-dark); }
    </style>
    @include('documents._scoped_css')
    <link href="{{ asset('css/fonts.css') }}" rel="stylesheet">
    @include('partials.service-page')
</head>
<body>
<div class="page">
    <div class="bar">
        <h1>{{ $mode === 'board' ? 'لوحة الاعتماد المركزي' : 'إعلان النتائج' }}</h1>
        <a href="/" class="small">العودة إلى لوحة التحكم</a>
    </div>
    @if($mode === 'board')
        @include('partials.page-guide', ['key' => 'results.releases-board', 'steps' => [
            'اختر العام، وإن أردت اختر حالة معينة من «الحالة».',
            'ابحث عن فرع بخانة «بحث» أو صفِّ حسب «الدور».',
            'راجع عدد الطلبة والناجحين لكل فرع.',
            'اكتب ملاحظات الاعتماد (5 أحرف على الأقل) واضغط «اعتماد مركزي» أمام الفرع المرسَل.',
        ], 'tips' => [
            'يظهر الاعتماد فقط للنتائج التي أرسلها الفرع، ولمن يملك صلاحية الاعتماد.',
        ]])
    @else
        @include('partials.page-guide', ['key' => 'results.releases', 'steps' => [
            'اختر العام والدور والفرع واضغط «عرض».',
            'راجع حالة الدور في الشريط، ثم الكشف العام.',
            'اضغط «إرسال النتائج للاعتماد المركزي» حين تكتمل النتائج.',
            'بعد الاعتماد المركزي اضغط «إعلان النتائج وبدء مهلة الطعون».',
        ], 'tips' => [
            'أزرار «الكشف العام» و«قوائم الناجحين والراسبين» و«كشوف النجاح» تعرض الكشوف للطباعة.',
            'الزر الظاهر لك يتبع صلاحيتك.',
        ]])
    @endif
    <div id="msg" role="status"></div>

@if($mode === 'branch')
    <form method="get" action="/releases" class="card" id="release-filters">
        <div class="filters">
            <label>العام الدراسي
                <select name="year">
                    @foreach($years as $y)
                        <option value="{{ $y->id }}" @selected((int) $yearId === (int) $y->id)>{{ $y->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>الدور
                <select name="round">
                    @foreach($rounds as $code => $label)
                        <option value="{{ $code }}" @selected($round === $code)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            @if($branches->isNotEmpty())
                <label>الفرع
                    <select name="branch">
                        <option value="">اختر الفرع</option>
                        @foreach($branches as $b)
                            <option value="{{ $b->id }}" @selected((int) $branchId === (int) $b->id)>{{ $b->name }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <button class="btn" type="submit">عرض</button>
        </div>
    </form>

    @if($summary === null)
        <div class="card">اختر الفرع والعام لعرض حالة إعلان النتائج.</div>
    @else
        <div class="card" data-release="{{ $summary['id'] }}">
            <h2>حالة الدور: {{ $summary['round_label'] }}</h2>
            @php($order = array_keys($states))
            @php($at = array_search($summary['state'], $order, true))
            <div class="steps">
                @foreach($states as $code => $label)
                    @php($idx = array_search($code, $order, true))
                    <span class="step {{ $idx < $at ? 'done' : ($idx === $at ? 'now' : '') }}">{{ $label }}</span>
                @endforeach
            </div>
            <div class="facts">
                @if($summary['decision_number'])<span><b>رقم قرار الاعتماد:</b> {{ $summary['decision_number'] }}</span>@endif
                @if($summary['announced_at'])<span><b>تاريخ الإعلان:</b> {{ \Illuminate\Support\Carbon::parse($summary['announced_at'])->format('Y-m-d H:i') }}</span>@endif
                @if($summary['appeal_deadline_at'])
                    <span><b>آخر موعد لتقديم الطعون:</b> {{ $summary['appeal_deadline_at'] }}</span>
                    <span><b>مدة الطعن:</b> {{ $summary['appeal_days'] }} يوم</span>
                    @if($summary['appeal_max_subjects'] !== null)<span><b>أقصى عدد مواد للطعن:</b> {{ $summary['appeal_max_subjects'] }}</span>@endif
                @endif
            </div>
            <div style="margin-top:10px; display:flex; gap:8px;">
                @if($canRequest)
                    <button class="btn" id="btn-request" type="button" data-year="{{ $yearId }}" data-round="{{ $round }}" data-branch="{{ $branchId }}">إرسال النتائج للاعتماد المركزي</button>
                @endif
                @if($canAnnounce)
                    <button class="btn" id="btn-announce" type="button" data-id="{{ $summary['id'] }}">إعلان النتائج وبدء مهلة الطعون</button>
                @endif
            </div>
            @if(!empty($summary['reopened_at']) && $summary['state'] === 'NONE')<p class="small" data-reopened>أُعيد فتح الإعلان بعد تعديل درجة. أعد الاحتساب ثم اطلب الاعتماد من جديد. ({{ \Illuminate\Support\Carbon::parse($summary['reopened_at'])->format('Y-m-d') }})</p>@endif
            @if($summary['state'] === 'BRANCH_READY')<p class="small">النتائج مبدئية إلى حين الاعتماد المركزي.</p>@endif
        </div>

        <div class="card" id="out-card" data-year="{{ $yearId }}" data-round="{{ $round }}" data-branch="{{ $branchId }}">
            <div id="out-actions" style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                <button class="btn alt out-btn" type="button" data-kind="general-sheet">الكشف العام</button>
                <button class="btn alt out-btn" type="button" data-kind="lists">قوائم الناجحين والراسبين</button>
                <button class="btn alt out-btn" type="button" data-kind="success-sheets">كشوف النجاح</button>
                <button class="btn" type="button" id="out-print" style="display:none">طباعة</button>
            </div>
            <div class="house-sheet" id="out-sheet" style="display:none; margin-top:10px">
                @include('documents._header', ['p' => ['header' => \App\Services\AdminSettingsService::letterhead($branchId ? \App\Models\Branch::withoutGlobalScopes()->whereKey($branchId)->value('name') : null)]])
                <div id="out-body"></div>
                <div class="muted doc-foot" style="padding-top: 6px;">طُبعت بواسطة: {{ auth()->user()->name }} - <span class="num">{{ now()->format('Y-m-d H:i') }}</span></div>
            </div>
        </div>

        @if($approvalState !== null)
            <div class="card">
                @if(! empty($sectionNote))<p class="small">{{ $sectionNote }}</p>@endif
                <h2>الكشف العام <span class="badge {{ $approvalState === 'APPROVED' ? 'ok' : 'warn' }}">{{ $approvalState === 'APPROVED' ? 'معتمد' : 'مبدئي' }}</span></h2>
                <div class="facts"><span><b>عدد الطلبة:</b> {{ $totals['all'] }}</span><span><b>الناجحون:</b> {{ $totals['passed'] }}</span><span><b>الراسبون:</b> {{ $totals['failed'] }}</span></div>
                <input type="search" id="sheet-search" placeholder="بحث باسم الطالب أو رقمه" style="padding:6px; border:1px solid #94a3b8; border-radius:6px; margin:6px 0; min-width:220px;">
                <div class="wrap">
                    <table id="sheet-table">
                        <thead><tr><th>#</th><th>الطالب</th><th>الرقم الأكاديمي</th><th>المستوى</th><th>نوع القيد</th><th>النسبة</th><th>التقدير</th><th>القرار</th></tr></thead>
                        <tbody>
                        @foreach($rows as $i => $r)
                            <tr>
                                <td class="num">{{ $i + 1 }}</td>
                                <td>{{ $r['student_name'] }}</td>
                                <td class="num">{{ $r['academic_number'] }}</td>
                                <td>{{ $r['level_name'] }}</td>
                                <td>{{ $r['enrollment_type_label'] }}</td>
                                <td class="num">{{ $r['percentage'] !== null ? number_format($r['percentage'], 2) : '-' }}</td>
                                <td>{{ $r['grade_band_label'] ?? '-' }}</td>
                                <td>{{ $r['outcome_label'] }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @else
            <div class="card small">الكشف العام يتاح بعد أن يرسل الفرع نتائجه للاعتماد، وقوائم الناجحين والراسبين بعد الاعتماد المركزي.</div>
        @endif
    @endif
@else
    <form method="get" action="/releases/central-board" class="card" id="board-filters">
        <div class="filters">
            <label>العام الدراسي
                <select name="year">
                    @foreach($years as $y)
                        <option value="{{ $y->id }}" @selected((int) $yearId === (int) $y->id)>{{ $y->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>الحالة
                <select name="state">
                    <option value="">كل الحالات</option>
                    @foreach($states as $code => $label)
                        @if($code !== 'NONE')<option value="{{ $code }}" @selected($stateFilter === $code)>{{ $label }}</option>@endif
                    @endforeach
                </select>
            </label>
            <label>الدور
                <select id="board-round">
                    <option value="">كل الأدوار</option>
                    @foreach(collect($rows)->pluck('round_label')->unique()->filter() as $rl)
                        <option value="{{ $rl }}">{{ $rl }}</option>
                    @endforeach
                </select>
            </label>
            <label>بحث
                <input type="search" id="board-search" placeholder="اسم الفرع" style="padding:6px; border:1px solid #94a3b8; border-radius:6px; min-width:180px;">
            </label>
            <button class="btn" type="submit">عرض</button>
        </div>
    </form>
    <div class="card wrap">
        <table>
            <thead><tr><th>الفرع</th><th>العام</th><th>الدور</th><th>الطلبة</th><th>الناجحون</th><th>الحالة</th><th>قرار الاعتماد</th><th>إجراء</th></tr></thead>
            <tbody>
            @forelse($rows as $r)
                <tr data-release="{{ $r['id'] }}">
                    <td>{{ $r['branch_name'] }}</td>
                    <td>{{ $r['year_name'] }}</td>
                    <td>{{ $r['round_label'] }}</td>
                    <td class="num">{{ $r['students'] }}</td>
                    <td class="num">{{ $r['passed'] }}</td>
                    <td><span class="badge {{ $r['state'] === 'BRANCH_READY' ? 'warn' : 'ok' }}">{{ $r['state_label'] }}</span>@if(!empty($r['reopened_at']) && $r['state'] === 'NONE')<div class="small">أُعيد فتح الإعلان بعد تعديل درجة ({{ \Illuminate\Support\Carbon::parse($r['reopened_at'])->format('Y-m-d') }})</div>@endif</td>
                    <td>{{ $r['decision_number'] ?? '-' }}</td>
                    <td>
                        @if($canApprove && $r['state'] === 'BRANCH_READY')
                            <input type="text" class="notes" placeholder="ملاحظات الاعتماد (إلزامية)" aria-label="ملاحظات الاعتماد">
                            <button class="btn approve" type="button" data-id="{{ $r['id'] }}">اعتماد مركزي</button>
                        @else
                            -
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="small">لا توجد نتائج مرسلة للاعتماد.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
@endif
</div>

<script>
(function () {
    const msg = document.getElementById('msg');
    function show(ok, text) { msg.className = ok ? 'ok' : 'err'; msg.textContent = text; }
    async function post(url, body, button) {
        button.disabled = true;
        try {
            const res = await fetch(url, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify(body || {}),
            });
            const json = await res.json().catch(() => ({}));
            if (res.ok) { show(true, json.message || 'تمت العملية.'); setTimeout(() => location.reload(), 800); return; }
            const detail = json.errors && json.errors.notes ? json.errors.notes.join(' ') : '';
            show(false, (json.message || 'تعذر تنفيذ العملية.') + ' ' + detail);
        } catch (e) { show(false, 'تعذر الاتصال بالخادم.'); }
        button.disabled = false;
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
        const rowsOf = sel => Array.from(document.querySelectorAll(sel));
        const boardForm = document.getElementById('board-filters'), branchForm = document.getElementById('release-filters');
        if (boardForm) {
            const key = 'results.releases-board';
            if (restoreOnce(key, '/releases/central-board', boardForm, ['year', 'state'])) return;
            const rd = document.getElementById('board-round'), sb = document.getElementById('board-search');
            const saved = PageState.restore(key, { round: '', q: '' });
            if (Array.from(rd.options).some(o => o.value === saved.round)) rd.value = saved.round;
            sb.value = saved.q;
            const keep = () => PageState.save(key, { year: boardForm.elements.year.value, state: boardForm.elements.state.value, round: rd.value, q: sb.value }, { url: false });
            const apply = () => {
                const t = sb.value.trim().toLowerCase();
                rowsOf('tr[data-release]').forEach(r => {
                    const c = r.children;
                    r.style.display = (!t || c[0].textContent.toLowerCase().includes(t)) && (!rd.value || c[2].textContent.trim() === rd.value) ? '' : 'none';
                });
                keep();
            };
            rd.addEventListener('change', apply); sb.addEventListener('input', apply);
            sb.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); });
            boardForm.addEventListener('submit', keep); apply();
        }
        if (branchForm) {
            const key = 'results.releases';
            if (restoreOnce(key, '/releases', branchForm, ['year', 'round', 'branch'])) return;
            const keep = () => PageState.save(key, { year: branchForm.elements.year.value, round: branchForm.elements.round.value, branch: branchForm.elements.branch ? branchForm.elements.branch.value : '' }, { url: false });
            keep(); branchForm.addEventListener('submit', keep);
            const ss = document.getElementById('sheet-search');
            if (ss) {
                ss.addEventListener('input', () => { const t = ss.value.trim().toLowerCase(); rowsOf('#sheet-table tbody tr').forEach(r => { r.style.display = !t || r.textContent.toLowerCase().includes(t) ? '' : 'none'; }); });
                ss.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); });
            }
        }
    })();
    const outCard = document.getElementById('out-card');
    if (outCard) {
        const body = document.getElementById('out-body');
        const printBtn = document.getElementById('out-print');
        const el = (tag, text, cls) => { const n = document.createElement(tag); if (text !== undefined && text !== null) n.textContent = text; if (cls) n.className = cls; return n; };
        const pct = (v) => (v === null || v === undefined) ? '-' : Number(v).toFixed(2);
        const cols = [['م', (r, i) => i + 1, 'num'], ['اسم الطالب', r => r.student_name || '-'], ['رقم القيد', r => r.academic_number || '-', 'num'], ['السنة الدراسية', r => r.level_name || '-'], ['صفة القيد', r => r.enrollment_type_label || '-', 'center'], ['النسبة', r => pct(r.percentage), 'num'], ['التقدير', r => r.grade_band_label || '-', 'center'], ['القرار', r => r.outcome_label || '-']];
        function table(rows) {
            const t = el('table', null, 'grid small'); const hr = el('tr');
            cols.forEach(c => hr.appendChild(el('th', c[0])));
            t.appendChild(el('thead')).appendChild(hr);
            const tb = el('tbody');
            rows.forEach((r, i) => { const tr = el('tr'); cols.forEach(c => tr.appendChild(el('td', c[1](r, i), c[2]))); tb.appendChild(tr); });
            if (!rows.length) { const tr = el('tr'); const td = el('td', 'لا توجد أسماء.'); td.colSpan = cols.length; tr.appendChild(td); tb.appendChild(tr); }
            t.appendChild(tb);
            return t;
        }
        function section(title, rows) { const d = el('div'); d.appendChild(el('h2', title + ' (' + rows.length + ')')); d.appendChild(table(rows)); return d; }
        function head(title, data) {
            const d = el('div');
            d.appendChild(el('div', null, 'title')).appendChild(el('span', title + ' - ' + (data.release.round_label || '')));
            const facts = [{{ \Illuminate\Support\Js::from('العام الدراسي: ' . ($years->firstWhere('id', $yearId)?->name ?? '-')) }}, data.approval_state && (data.approval_state === 'APPROVED' ? 'نتائج معتمدة' : 'نتائج مبدئية'), data.release.decision_number && 'رقم قرار الاعتماد: ' + data.release.decision_number, data.section_note].filter(Boolean);
            const tr = d.appendChild(el('table', null, 'ctx')).appendChild(el('tr'));
            facts.forEach(f => tr.appendChild(el('td', f)));
            return d;
        }
        const views = {
            'general-sheet': (data) => { const d = head('الكشف العام', data); d.appendChild(table(data.rows)); return d; },
            'lists': (data) => { const d = head('قوائم الناجحين والراسبين', data); d.appendChild(section('الناجحون', data.passed)); d.appendChild(section('الراسبون', data.failed)); if (data.other.length) d.appendChild(section('بانتظار الدور التالي', data.other)); return d; },
            'success-sheets': (data) => { const d = head('كشوف النجاح', data); if (!data.levels.length) d.appendChild(el('p', 'لا توجد أسماء ناجحة.')); data.levels.forEach(l => d.appendChild(section(l.level_name || 'مستوى', l.rows))); return d; },
        };
        document.querySelectorAll('button.out-btn').forEach(function (b) {
            b.addEventListener('click', async function () {
                b.disabled = true; printBtn.style.display = 'none';
                const q = new URLSearchParams({ year: outCard.dataset.year, round: outCard.dataset.round });
                if (outCard.dataset.branch) q.set('branch', outCard.dataset.branch);
                try {
                    const res = await fetch('/api/v1/releases/' + b.dataset.kind + '?' + q.toString(), { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                    const json = await res.json().catch(() => ({}));
                    if (!res.ok) { body.textContent = ''; show(false, json.message || 'تعذر عرض الكشف.'); }
                    else { msg.className = ''; body.textContent = ''; body.appendChild(views[b.dataset.kind](json.data)); document.getElementById('out-sheet').style.display = ''; printBtn.style.display = ''; }
                } catch (e) { show(false, 'تعذر الاتصال بالخادم.'); }
                b.disabled = false;
            });
        });
        printBtn.addEventListener('click', () => window.print());
    }
    const req = document.getElementById('btn-request');
    if (req) req.addEventListener('click', () => post('/api/v1/releases/request', { year: +req.dataset.year, round: req.dataset.round, branch: +req.dataset.branch }, req));
    const ann = document.getElementById('btn-announce');
    if (ann) ann.addEventListener('click', () => post('/api/v1/releases/' + ann.dataset.id + '/announce', {}, ann));
    document.querySelectorAll('button.approve').forEach(function (b) {
        b.addEventListener('click', function () {
            const notes = b.closest('td').querySelector('.notes').value.trim();
            if (notes.length < 5) { show(false, 'ملاحظات الاعتماد مطلوبة (5 أحرف على الأقل).'); return; }
            post('/api/v1/releases/' + b.dataset.id + '/approve-central', { notes: notes }, b);
        });
    });
})();
</script>
</body>
</html>
