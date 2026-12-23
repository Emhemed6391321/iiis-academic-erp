<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>الدور الثاني</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: var(--app-font-family); background: #f1f5f9; color: #0f172a; margin: 0; line-height: 1.6; }
        .page { max-width: 1200px; margin: 0 auto; padding: 16px; }
        .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; margin-bottom: 12px; }
        h1 { font-size: 20px; margin: 0; color: var(--primary-dark); }
        .card { background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
        .filters { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; }
        .filters label { font-size: 13px; color: #475569; display: flex; flex-direction: column; gap: 3px; }
        select { padding: 6px; border: 1px solid #94a3b8; border-radius: 6px; font-size: 14px; background: #fff; min-width: 150px; }
        button.btn { padding: 7px 16px; border-radius: 8px; border: 1px solid var(--primary-dark); background: var(--primary-dark); color: #fff; font-size: 14px; cursor: pointer; }
        button.btn.secondary { background: #fff; color: var(--primary-dark); }
        button.btn:disabled { opacity: .5; cursor: default; }
        .wrap { overflow-x: auto; }
        table { border-collapse: collapse; width: 100%; background: #fff; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: right; font-size: 14px; }
        th { background: #e2e8f0; color: #334155; white-space: nowrap; }
        .badge { display: inline-block; padding: 1px 10px; border-radius: 999px; font-size: 12px; border: 1px solid #94a3b8; background: #f8fafc; }
        .badge.warn { border-color: #d97706; background: #fffbeb; color: #92400e; }
        .badge.ok { border-color: #16a34a; background: #f0fdf4; color: #166534; }
        .badge.off { border-color: #94a3b8; color: #64748b; }
        .small { font-size: 12px; color: #64748b; }
        #rounds-message { font-size: 14px; margin-top: 8px; }
        a { color: var(--primary-dark); }
    </style>
    @include('partials.service-page')
</head>
<body>
<div class="page">
    <div class="bar">
        <h1>الدور الثاني</h1>
        @include('partials.back-link', ['href' => '/results?year=' . $yearId, 'label' => 'العودة إلى النتائج'])
    </div>
    @include('partials.page-guide', ['key' => 'results.rounds', 'steps' => [
        'اختر العام والدور واضغط «عرض».',
        'اضغط «تحديث المقترحات من النتائج» ليُقترح من رسب أو يحتاج دوراً آخر من نتائج الدور الأول.',
        'راجع الجدول، وابحث عن طالب أو اختر حالة من الفلاتر.',
        'اضغط «تأكيد المقترحات» لتصل الإحالات إلى كشوف الرصد.',
    ], 'tips' => [
        'إن تغيّرت النتيجة بعد إعادة الاحتساب تُلغى الإحالة وتبقى الدرجات المرصودة.',
    ]])

    <form method="get" action="/rounds" class="card" id="rounds-filters">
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
                    <option value="">كل الأدوار</option>
                    @foreach(['SECOND', 'SPECIAL', 'SUPPLEMENTARY'] as $code)
                        <option value="{{ $code }}" @selected($roundFilter === $code)>{{ \App\Services\Results\ResultLabels::round($code) }}</option>
                    @endforeach
                </select>
            </label>
            <label>الحالة
                <select id="rounds-status">
                    <option value="">كل الحالات</option>
                    <option value="PROPOSED">بانتظار التأكيد</option>
                    <option value="CONFIRMED">مؤكدة</option>
                    <option value="CANCELLED">ملغاة</option>
                </select>
            </label>
            <label>بحث
                <input type="search" id="rounds-search" placeholder="اسم الطالب أو رقمه" style="padding:6px; border:1px solid #94a3b8; border-radius:6px; min-width:180px;">
            </label>
            <button type="submit" class="btn">عرض</button>
        </div>
    </form>

    <div class="card">
        <p class="small">تُقترح الإحالات تلقائياً من نتائج الدور الأول المحتسبة، ولا تصل إلى كشوف الرصد إلا بعد تأكيدها. عند تغيّر النتيجة بعد إعادة الاحتساب تُلغى الإحالة وتبقى الدرجات المرصودة.</p>
        <button type="button" class="btn secondary" id="btn-propose">تحديث المقترحات من النتائج</button>
        <button type="button" class="btn" id="btn-confirm" @disabled($pending === 0)>تأكيد المقترحات ({{ $pending }})</button>
        <div id="rounds-message" role="status"></div>
    </div>

    <div class="card wrap" id="rounds-table">
        @if(count($rows) === 0)
            <p id="rounds-empty">لا توجد إحالات لهذا العام وفق المعايير المختارة.</p>
        @else
            <table>
                <thead>
                <tr>
                    <th>الطالب</th>
                    <th>الرقم الأكاديمي</th>
                    <th>المستوى</th>
                    <th>نوع القيد</th>
                    <th>الدور</th>
                    <th>السبب</th>
                    <th>المقررات</th>
                    <th>الحالة</th>
                </tr>
                </thead>
                <tbody>
                @foreach($rows as $row)
                    <tr data-assignment="{{ $row['id'] }}" data-enrollment="{{ $row['enrollment_id'] }}">
                        <td><a href="/results/enrollments/{{ $row['enrollment_id'] }}">{{ $row['student_name'] ?? '-' }}</a></td>
                        <td>{{ $row['academic_number'] ?? '-' }}</td>
                        <td>{{ $row['level_name'] ?? '-' }}</td>
                        <td>{{ \App\Services\Results\ResultLabels::enrollmentType($row['enrollment_type']) }}</td>
                        <td>{{ \App\Services\Results\ResultLabels::round($row['round']) }}</td>
                        <td>{{ \App\Services\Results\ResultLabels::assignmentReason($row['reason']) }}</td>
                        <td>{{ collect($row['subjects'])->pluck('name')->filter()->implode('، ') ?: '-' }}</td>
                        <td>
                            <span class="badge {{ ['PROPOSED' => 'warn', 'CONFIRMED' => 'ok', 'CANCELLED' => 'off'][$row['status']] ?? '' }}">{{ \App\Services\Results\ResultLabels::assignmentStatus($row['status']) }}</span>
                            @if($row['cancelled_reason'])<div class="small">{{ $row['cancelled_reason'] }}</div>@endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
</div>
<script>
    (function () {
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
            const form = document.getElementById('rounds-filters');
            if (restoreOnce('results.rounds', '/rounds', form, ['year', 'round'])) return;
            const st = document.getElementById('rounds-status'), box = document.getElementById('rounds-search');
            const rows = Array.from(document.querySelectorAll('#rounds-table tbody tr'));
            const saved = PageState.restore('results.rounds', { status: '', q: '' });
            st.value = saved.status; box.value = saved.q;
            function keep() { PageState.save('results.rounds', { year: form.elements.year.value, round: form.elements.round.value, status: st.value, q: box.value }, { url: false }); }
            function apply() {
                const t = box.value.trim().toLowerCase();
                const label = st.options[st.selectedIndex].text;
                rows.forEach(function (r) {
                    const b = r.querySelector('.badge');
                    r.style.display = (!t || r.textContent.toLowerCase().includes(t)) && (!st.value || (b && b.textContent.trim() === label)) ? '' : 'none';
                });
                keep();
            }
            st.addEventListener('change', apply); box.addEventListener('input', apply);
            box.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
            form.addEventListener('submit', keep);
            apply();
        })();
        const year = {{ (int) $yearId }};
        const branch = @json($branchId ? (int) $branchId : null);
        const roundFilter = @json($roundFilter);
        const headers = { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
        const message = document.getElementById('rounds-message');

        async function post(path, extra) {
            const body = Object.assign({ year: year }, extra || {});
            if (branch) { body.branch = branch; }
            message.textContent = 'جارٍ التنفيذ...';
            const buttons = [document.getElementById('btn-propose'), document.getElementById('btn-confirm')];
            buttons.forEach(function (b) { b.disabled = true; });
            try {
                const res = await fetch('/api/v1/rounds/assignments/' + path, { method: 'POST', headers: headers, credentials: 'same-origin', body: JSON.stringify(body) });
                const json = await res.json();
                if (!res.ok) { message.textContent = json.message || 'تعذّر تنفيذ العملية.'; buttons.forEach(function (b) { b.disabled = false; }); return; }
                message.textContent = json.message;
                window.location.reload();
            } catch (e) {
                message.textContent = 'تعذّر الاتصال بالخادم.';
                buttons.forEach(function (b) { b.disabled = false; });
            }
        }

        document.getElementById('btn-propose').addEventListener('click', function () { post('propose'); });
        document.getElementById('btn-confirm').addEventListener('click', function () { post('confirm', roundFilter ? { round: roundFilter } : {}); });
    })();
</script>
</body>
</html>
