<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>النتائج</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: Cairo, Tahoma, Arial, sans-serif; background: #f1f5f9; color: #0f172a; margin: 0; line-height: 1.6; }
        .page { max-width: 1200px; margin: 0 auto; padding: 16px; }
        .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; margin-bottom: 12px; }
        h1 { font-size: 20px; margin: 0; color: #14268d; }
        .card { background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
        .filters { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; }
        .filters label { font-size: 13px; color: #475569; display: flex; flex-direction: column; gap: 3px; }
        select { padding: 6px; border: 1px solid #94a3b8; border-radius: 6px; font-size: 14px; background: #fff; min-width: 150px; }
        button.btn { padding: 7px 16px; border-radius: 8px; border: 1px solid #14268d; background: #14268d; color: #fff; font-size: 14px; cursor: pointer; }
        .wrap { overflow-x: auto; }
        table { border-collapse: collapse; width: 100%; background: #fff; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: right; font-size: 14px; }
        th { background: #e2e8f0; color: #334155; white-space: nowrap; }
        td.num { text-align: center; }
        tr.fail-streak td { background: #fee2e2; }
        tr.fail-streak td:first-child { border-right: 5px solid #dc2626; }
        .badge { display: inline-block; padding: 1px 10px; border-radius: 999px; font-size: 12px; border: 1px solid #94a3b8; background: #f8fafc; }
        .badge.bad { border-color: #dc2626; background: #fef2f2; color: #991b1b; }
        .badge.warn { border-color: #d97706; background: #fffbeb; color: #92400e; }
        .badge.ok { border-color: #16a34a; background: #f0fdf4; color: #166534; }
        .small { font-size: 12px; color: #64748b; }
        .legend { display: flex; gap: 8px; align-items: center; font-size: 13px; }
        .swatch { display: inline-block; width: 28px; height: 14px; background: #fee2e2; border-right: 5px solid #dc2626; }
        a { color: #14268d; }
    </style>
    @include('partials.service-page')
</head>
<body>
<div class="page">
    <div class="bar">
        <h1>النتائج</h1>
        <a href="/" class="small">العودة إلى لوحة التحكم</a>
    </div>
    @include('partials.page-guide', ['key' => 'results.index', 'steps' => [
        'اختر العام والدور، ثم المستوى والقرار إن أردت، واضغط «عرض».',
        'اضغط «احتساب النتائج» ليُحتسب الدور المختار من الدرجات المعتمدة.',
        'راجع الجدول، وللبحث عن طالب اكتب اسمه أو رقمه في خانة «بحث».',
        'اضغط اسم الطالب لترى تفاصيل نتيجته في كل مقرر.',
    ], 'tips' => [
        'الصف المظلل بالأحمر طالب رسب سنتين متتاليتين أو أكثر.',
        'الفلاتر تُحفظ، وتجدها كما تركتها حين تعود للصفحة.',
    ]])
    <div id="results-msg" role="status" class="small" style="display:none; padding:8px 12px; border-radius:8px; margin-bottom:10px;"></div>
    @if($canCompute || $canRecompute)
        <div class="card" style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
            @if($canCompute)
                <button type="button" class="btn" id="btn-compute" data-year="{{ $yearId }}" data-round="{{ $round }}">احتساب النتائج</button>
            @endif
            @if($canRecompute)
                <a href="/results/recompute?year={{ $yearId }}">إعادة الاحتساب بعد تغيير القواعد</a>
            @endif
        </div>
    @endif

    <form method="get" action="/results" class="card" id="results-filters">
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
            <label>المستوى
                <select name="level">
                    <option value="">كل المستويات</option>
                    @foreach($levels as $l)
                        <option value="{{ $l->level_order }}" @selected((string) $levelFilter === (string) $l->level_order)>{{ $l->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>القرار
                <select name="outcome">
                    <option value="">كل القرارات</option>
                    @foreach(\App\Services\Results\ResultLabels::outcomes() as $code => $label)
                        <option value="{{ $code }}" @selected($outcomeFilter === $code)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>بحث
                <input type="search" id="results-search" placeholder="اسم الطالب أو رقمه" style="padding:6px; border:1px solid #94a3b8; border-radius:6px; min-width:180px;">
            </label>
            <button type="submit" class="btn">عرض</button>
        </div>
    </form>

    <div class="card legend" id="results-legend">
        <span class="swatch"></span>
        <span>صف مظلل بالأحمر: الطالب رسب في سنتين دراسيتين متتاليتين أو أكثر، وهو بحاجة إلى متابعة.</span>
    </div>

    <div class="card wrap" id="results-table">
        @if(count($rows) === 0)
            <p id="results-empty">لا توجد نتائج محتسبة لهذا العام وفق المعايير المختارة.</p>
        @else
            <table>
                <thead>
                <tr>
                    <th>الطالب</th>
                    <th>الرقم الأكاديمي</th>
                    <th>المستوى</th>
                    <th>نوع القيد</th>
                    <th>القرار</th>
                    <th>النسبة</th>
                    <th>التقدير</th>
                    <th>أيام الغياب بدون عذر</th>
                    <th>الحالة</th>
                    <th>سنوات الرسوب المتتالية</th>
                </tr>
                </thead>
                <tbody>
                @foreach($rows as $row)
                    <tr class="{{ $row['consecutive_fails_flag'] ? 'fail-streak' : '' }}" data-enrollment="{{ $row['enrollment_id'] }}" @if($row['consecutive_fails_flag']) data-fail-streak="{{ $row['consecutive_fails'] }}" @endif>
                        <td><a href="/results/enrollments/{{ $row['enrollment_id'] }}">{{ $row['student_name'] ?? '-' }}</a></td>
                        <td class="num">{{ $row['academic_number'] ?? '-' }}</td>
                        <td>{{ $row['level_name'] ?? '-' }}</td>
                        <td>{{ \App\Services\Results\ResultLabels::enrollmentType($row['enrollment_type']) }}</td>
                        <td>{{ \App\Services\Results\ResultLabels::outcome($row['outcome']) }}</td>
                        <td class="num">{{ $row['percentage'] === null ? '-' : number_format($row['percentage'], 2) . '%' }}</td>
                        <td>{{ $bands[$row['grade_band']] ?? '-' }}</td>
                        <td class="num">{{ $row['unexcused_absences'] }}</td>
                        <td><span class="badge {{ $row['state'] === 'STALE' ? 'warn' : 'ok' }}">{{ \App\Services\Results\ResultLabels::state($row['state']) }}</span></td>
                        <td class="num">
                            @if($row['consecutive_fails_flag'])
                                <span class="badge bad">{{ $row['consecutive_fails'] }} سنوات متتالية</span>
                            @else
                                {{ $row['consecutive_fails'] }}
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            <p class="small">عدد القيود: {{ $total }}. المعروض من {{ ($page - 1) * $perPage + 1 }} إلى {{ ($page - 1) * $perPage + count($rows) }}.</p>
            @if($page > 1 || $total > $page * $perPage)
                <p class="small">
                    @if($page > 1)<a href="{{ request()->fullUrlWithQuery(['page' => $page - 1]) }}">الصفحة السابقة</a>@endif
                    @if($total > $page * $perPage)<a href="{{ request()->fullUrlWithQuery(['page' => $page + 1]) }}">الصفحة التالية</a>@endif
                </p>
            @endif
        @endif
    </div>
</div>
<script>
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
    const form = document.getElementById('results-filters');
    const names = ['year', 'round', 'level', 'outcome'];
    if (restoreOnce('results.index', '/results', form, names)) return;
    const keep = () => { const v = {}; names.forEach(n => { v[n] = form.elements[n].value; }); PageState.save('results.index', v, { url: false }); };
    keep(); form.addEventListener('submit', keep);
    const box = document.getElementById('results-search');
    const rows = Array.from(document.querySelectorAll('#results-table tbody tr'));
    function apply() { const t = box.value.trim().toLowerCase(); rows.forEach(r => { r.style.display = !t || r.textContent.toLowerCase().includes(t) ? '' : 'none'; }); }
    box.addEventListener('input', apply);
    box.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); });
})();
</script>
@if($canCompute)
<script>
(function () {
    const btn = document.getElementById('btn-compute');
    const box = document.getElementById('results-msg');
    function show(ok, text) { box.style.display = 'block'; box.style.fontSize = '14px'; box.style.background = ok ? '#f0fdf4' : '#fef2f2'; box.style.border = '1px solid ' + (ok ? '#16a34a' : '#dc2626'); box.style.color = ok ? '#166534' : '#991b1b'; box.textContent = text; }
    btn.addEventListener('click', async function () {
        if (!confirm('سيُحتسب الدور المختار للعام المختار من الدرجات المعتمدة، وتُحدَّث النتائج المحتسبة. المتابعة؟')) return;
        btn.disabled = true;
        try {
            const res = await fetch('/api/v1/results/compute', {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ year: +btn.dataset.year, round: btn.dataset.round }),
            });
            const json = await res.json().catch(() => ({}));
            if (res.ok) {
                const n = json.data ? json.data.computed : 0, m = json.data && json.data.incomplete ? json.data.incomplete.length : 0;
                show(true, (json.message || 'تم احتساب النتائج.') + ' عدد القيود: ' + n + (m ? ' - غير مكتملة الدرجات: ' + m : ''));
                setTimeout(() => location.reload(), 1500); return;
            }
            show(false, json.message || 'تعذر احتساب النتائج.');
        } catch (e) { show(false, 'تعذر الاتصال بالخادم.'); }
        btn.disabled = false;
    });
})();
</script>
@endif
</body>
</html>
