<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>الترحيل السنوي</title>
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
        button.btn.danger { background: #991b1b; border-color: #991b1b; }
        button.btn[disabled] { opacity: .5; cursor: wait; }
        .wrap { overflow-x: auto; }
        table { border-collapse: collapse; width: 100%; background: #fff; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: right; font-size: 14px; }
        th { background: #e2e8f0; color: #334155; white-space: nowrap; }
        td.num { text-align: center; }
        tr.twofail td { background: #fef2f2; }
        tr.twofail td:first-child { border-right: 4px solid #dc2626; }
        tr.error td { background: #fff7ed; }
        .badge { display: inline-block; padding: 1px 10px; border-radius: 999px; font-size: 12px; border: 1px solid #94a3b8; background: #f8fafc; }
        .badge.warn { border-color: #d97706; background: #fffbeb; color: #92400e; }
        .badge.ok { border-color: #16a34a; background: #f0fdf4; color: #166534; }
        .badge.bad { border-color: #dc2626; background: #fef2f2; color: #991b1b; }
        .facts { display: flex; flex-wrap: wrap; gap: 18px; font-size: 14px; }
        .facts b { color: #334155; }
        .small { font-size: 12px; color: #64748b; }
        .bar-progress { background: #e2e8f0; border-radius: 999px; height: 14px; overflow: hidden; margin: 8px 0; }
        .bar-progress > div { background: var(--primary-dark); height: 100%; width: 0; transition: width .3s; }
        .actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-top: 10px; }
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
        <h1>{{ $canPlan ? 'الترحيل السنوي' : 'تجديد قيد المنتسبين' }}</h1>
        <a href="/" class="small">العودة إلى لوحة التحكم</a>
    </div>
    @if($canPlan)
        @include('partials.page-guide', ['key' => 'results.rollover', 'steps' => [
            'اختر «من العام» و«إلى العام» والفرع، ثم «معاينة الترحيل»؛ المعاينة لا تغيّر بيانات.',
            'راجع الأعداد وجدول «قيود الفرع»، وابحث باسم الطالب أو رقمه أو بالقرار.',
            'اضغط «اعتماد الخطة (تخطيط الترحيل)».',
            'اكتب ملاحظات قرار الترحيل (5 أحرف على الأقل) واضغط «بدء الترحيل» ثم «متابعة التنفيذ» حتى يكتمل.',
            'راجع تقرير المطابقة، وبعدها يمكن «إغلاق العام» بسبب مكتوب.',
        ], 'tips' => [
            'الطلبة المحجوبون يظهر سبب الحجب أمامهم، ومن رسب عامين متتاليين يحتاج «سنة استثنائية بقرار».',
            'زر «التراجع عن الترحيل» يطلب سبباً ويلغي القيود الجديدة دون حذف.',
        ]])
    @else
        @include('partials.page-guide', ['key' => 'results.rollover-renewals', 'steps' => [
            'راجع جدول «تجديد قيد المنتسبين المؤقت» وعمود «المتبقي» لكل قيد.',
            'حدّد القيود المطلوب تأكيدها.',
            'اضغط «تأكيد تجديد المحدَّدين».',
        ], 'tips' => [
            'القيد الذي انتهت مهلته لا يمكن تحديده.',
        ]])
    @endif
    <div id="msg" role="status"></div>

    @if($canPlan)
    <form method="get" action="/rollover" class="card" id="rollover-filters">
        <div class="filters">
            <label>من العام
                <select name="from_year">
                    <option value="">اختر العام</option>
                    @foreach($years as $y)
                        <option value="{{ $y->id }}" @selected((int) $from === (int) $y->id)>{{ $y->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>إلى العام
                <select name="to_year">
                    <option value="">اختر العام</option>
                    @foreach($years as $y)
                        <option value="{{ $y->id }}" @selected((int) $to === (int) $y->id)>{{ $y->name }}</option>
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
            <button class="btn" type="submit">معاينة الترحيل</button>
        </div>
    </form>

    @if($blockedMessage)
        <div class="card"><span class="badge bad">محجوب</span> {{ $blockedMessage }}</div>
    @elseif($plan === null)
        <div class="card">اختر عام المصدر وعام الوجهة (والفرع) لمعاينة الترحيل. المعاينة لا تغيّر أي بيانات.</div>
    @else
        <div class="card" @if($run) data-run="{{ $run->id }}" @endif>
            <h2>
                @if($run) حالة الترحيل: <span class="badge {{ in_array($run->status, ['COMPLETED']) ? 'ok' : (in_array($run->status, ['COMPLETED_WITH_ERRORS', 'CANCELLED', 'REVERTED']) ? 'bad' : 'warn') }}">{{ \App\Services\Rollover\RolloverLabels::runStatus($run->status) }}</span>
                @else معاينة الترحيل (لم يُخطَّط بعد) @endif
            </h2>
            <div class="facts">
                <span><b>إجمالي القيود:</b> {{ $plan['source_total'] }}</span>
                @foreach($plan['totals'] as $code => $count)
                    @if($count > 0)<span><b>{{ $outcomes[$code] ?? '-' }}:</b> {{ $count }}</span>@endif
                @endforeach
                @if(($plan['two_consecutive_fails'] ?? 0) > 0)<span><b>راسبون عامين متتاليين:</b> {{ $plan['two_consecutive_fails'] }}</span>@endif
                @if(($plan['history_unknown_count'] ?? 0) > 0)<span><b>سجل سابق غير معروف (غير محجوب):</b> {{ $plan['history_unknown_count'] }}</span>@endif
            </div>
            @if($run && $run->deadline_at)<p class="small">آخر موعد للترحيل: {{ $run->deadline_at->format('Y-m-d') }}</p>@endif
            @if($run && $run->backup_ref)<p class="small">النسخة الاحتياطية الموثقة قبل الترحيل: بصمة {{ \Illuminate\Support\Str::limit($run->backup_sha256, 16, '…') }} - {{ \App\Support\InstituteClock::show($run->backup_verified_at) }}</p>@endif

            @if($progress)
                <div class="bar-progress" aria-label="تقدم الترحيل"><div id="progress-fill" style="width: {{ $progress['percent'] }}%"></div></div>
                <div class="facts" id="progress-facts">
                    <span><b>تم:</b> <span id="p-done">{{ $progress['done'] }}</span></span>
                    <span><b>المتبقي:</b> <span id="p-pending">{{ $progress['pending'] }}</span></span>
                    <span><b>أخطاء:</b> <span id="p-errors">{{ $progress['errors'] }}</span></span>
                </div>
            @endif

            <div class="actions">
                @if($canPlan && (! $run || in_array($run->status, ['PLANNED', 'CANCELLED', 'REVERTED'])) && $branchId)
                    <button class="btn alt" id="btn-plan" type="button" data-branch="{{ $branchId }}" data-from="{{ $from }}" data-to="{{ $to }}">{{ $run ? 'إعادة التخطيط' : 'اعتماد الخطة (تخطيط الترحيل)' }}</button>
                @endif
                @if($canRun && $run && in_array($run->status, ['PLANNED', 'PAUSED']))
                    <input type="text" id="start-notes" placeholder="ملاحظات قرار الترحيل (إلزامية)" aria-label="ملاحظات قرار الترحيل">
                    <button class="btn" id="btn-start" type="button" data-id="{{ $run->id }}">{{ $run->status === 'PAUSED' ? 'استئناف الترحيل' : 'بدء الترحيل' }}</button>
                @endif
                @if($canRun && $run && $run->status === 'RUNNING')
                    <button class="btn" id="btn-advance" type="button" data-id="{{ $run->id }}">متابعة التنفيذ</button>
                    <button class="btn alt" id="btn-pause" type="button" data-id="{{ $run->id }}">إيقاف مؤقت</button>
                @endif
                @if($canRun && $run && in_array($run->status, ['PLANNED', 'RUNNING', 'PAUSED']))
                    <input type="text" id="cancel-reason" placeholder="سبب الإلغاء" aria-label="سبب الإلغاء">
                    <button class="btn alt" id="btn-cancel" type="button" data-id="{{ $run->id }}">إلغاء الترحيل</button>
                @endif
                @if($canRevert && $run && in_array($run->status, ['PAUSED', 'COMPLETED', 'COMPLETED_WITH_ERRORS']))
                    <input type="text" id="revert-reason" placeholder="سبب التراجع (إلزامي)" aria-label="سبب التراجع">
                    <button class="btn danger" id="btn-revert" type="button" data-id="{{ $run->id }}">التراجع عن الترحيل</button>
                @endif
                @if($run && in_array($run->status, ['COMPLETED', 'COMPLETED_WITH_ERRORS']))
                    <a class="btn alt" style="text-decoration:none;padding:7px 16px;border:1px solid var(--primary-dark);border-radius:8px" href="/api/v1/rollover/runs/{{ $run->id }}/reconciliation?print=1" target="_blank">تقرير المطابقة للطباعة</a>
                @endif
            </div>
        </div>

        @if($report)
            <div class="card">
                <h2>تقرير المطابقة <span class="badge {{ $report['balanced'] && count($report['discrepancies']) === 0 && $report['errors'] === 0 ? 'ok' : 'bad' }}">{{ $report['balanced'] && count($report['discrepancies']) === 0 && $report['errors'] === 0 ? 'متوازن' : 'يحتاج إلى مراجعة' }}</span></h2>
                <div class="facts">
                    @foreach($labels as $key => $label)<span><b>{{ $label }}:</b> {{ $report['counts'][$key] ?? 0 }}</span>@endforeach
                </div>
                @foreach($report['discrepancies'] as $d)<p class="badge bad">{{ $d['message'] }} ({{ $d['count'] }})</p>@endforeach
            </div>
        @endif

        <div class="card wrap">
            <h2>قيود الفرع</h2>
            <div class="filters" style="margin-bottom:8px">
                <label>القرار
                    <select id="row-outcome">
                        <option value="">كل القرارات</option>
                        @foreach(collect($rows)->pluck('outcome_label')->unique()->filter() as $ol)
                            <option value="{{ $ol }}">{{ $ol }}</option>
                        @endforeach
                    </select>
                </label>
                <label>بحث
                    <input type="search" id="row-search" placeholder="اسم الطالب أو رقمه" style="padding:6px; border:1px solid #94a3b8; border-radius:6px; min-width:180px;">
                </label>
            </div>
            @if(($plan['source_total'] ?? 0) > count($rows))
                <p class="small">المعروض {{ count($rows) }} من {{ $plan['source_total'] }} قيد (الأخطاء والمحجوبة أولاً).</p>
            @endif
            <table>
                <thead><tr><th>الطالب</th><th>الرقم الأكاديمي</th><th>المستوى</th><th>الصفة</th><th>القرار</th><th>القيد الجديد</th><th>سبب الحجب</th><th>الحالة</th><th>إجراء</th></tr></thead>
                <tbody>
                @forelse($rows as $r)
                    <tr class="{{ $r['consecutive_fails_flag'] ? 'twofail' : '' }} {{ ($r['status'] ?? null) === 'ERROR' ? 'error' : '' }}" data-enrollment="{{ $r['source_enrollment_id'] }}">
                        <td>{{ $r['student_name'] }} @if($r['consecutive_fails_flag'])<span class="badge bad">رسوب {{ $r['consecutive_fails'] }} أعوام متتالية</span>@endif</td>
                        <td class="num">{{ $r['academic_number'] }}</td>
                        <td>{{ $r['level_name'] }}</td>
                        <td>{{ $r['enrollment_type_label'] }}</td>
                        <td>{{ $r['outcome_label'] }}</td>
                        <td>{{ $r['target_level_name'] ?? '—' }}</td>
                        <td>{{ $r['block_reason_label'] }}</td>
                        <td>{{ $r['status_label'] ?? 'معاينة' }}@if(! empty($r['error']))<div class="small">{{ $r['error'] }}</div>@endif</td>
                        <td>
                            @if(($r['status'] ?? null) === 'ERROR' && $canRun && ! empty($r['item_id']))
                                <button class="btn alt retry" type="button" data-id="{{ $r['item_id'] }}">إعادة المعالجة</button>
                            @endif
                            @if($canRun && ($r['block_reason'] ?? null) === 'TWO_CONSECUTIVE_FAILS' && ! empty($r['item_id']))
                                <input type="text" class="exc-notes" placeholder="ملاحظات القرار الاستثنائي" aria-label="ملاحظات القرار الاستثنائي">
                                <button class="btn alt exceptional" type="button" data-id="{{ $r['item_id'] }}">سنة استثنائية بقرار</button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="small">لا توجد قيود.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    @endif
    @endif

    <div class="card wrap" id="intisab-renewals">
        <h3>تجديد قيد المنتسبين المؤقت</h3>
        @foreach($renewals['warnings'] as $w)
            <p class="small"><span class="badge bad">تنبيه</span> {{ $w['message'] }}</p>
        @endforeach
        @if(count($renewals['rows']) === 0)
            <p class="small">لا توجد قيود منتسبين بانتظار التأكيد.</p>
        @else
            <table>
                <thead><tr>@if($canConfirmRenewal)<th></th>@endif<th>الطالب</th><th>الفرع</th><th>المستوى</th><th>العام</th><th>آخر موعد للتأكيد</th><th>المتبقي</th></tr></thead>
                <tbody>
                @foreach($renewals['rows'] as $r)
                    <tr>
                        @if($canConfirmRenewal)<td><input type="checkbox" class="renewal-pick" value="{{ $r['enrollment_id'] }}" aria-label="تحديد"@if($r['expired']) disabled @endif></td>@endif
                        <td>{{ $r['student'] }}</td><td>{{ $r['branch'] }}</td><td>{{ $r['level'] }}</td><td>{{ $r['year'] }}</td>
                        <td>{{ $r['deadline'] ?? 'غير محددة' }}</td>
                        <td>@if($r['days_remaining'] === null)<span class="badge">بلا مهلة</span>@elseif($r['expired'])<span class="badge bad">انتهت المهلة</span>@else{{ $r['days_remaining'] }} يوماً@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @if($canConfirmRenewal)
                <div class="actions"><button class="btn" id="btn-confirm-renewals" type="button">تأكيد تجديد المحدَّدين</button></div>
            @endif
        @endif
    </div>

    @if($canMovementException)
        <div class="card" id="movement-exception">
            <h2>استثناء حركة طالب</h2>
            <p class="small">يسمح بنقل طالب أو تعديل قيده أثناء الترحيل، بقرار مرقم من الإدارة العامة.</p>
            <div class="actions">
                <input type="text" id="mx-number" placeholder="الرقم الأكاديمي للطالب" aria-label="الرقم الأكاديمي للطالب">
                <input type="text" id="mx-reason" placeholder="سبب الاستثناء (إلزامي)" aria-label="سبب الاستثناء">
                <button class="btn alt" id="btn-movement-exception" type="button">تسجيل الاستثناء</button>
            </div>
        </div>
    @endif

    @if(count($overdue) > 0)
        <div class="card wrap" id="overdue-board">
            <h2>فروع متأخرة في الترحيل</h2>
            <table>
                <thead><tr><th>الفرع</th><th>الحالة</th><th>آخر موعد</th><th>أيام التأخير</th></tr></thead>
                <tbody>
                @foreach($overdue as $o)
                    <tr><td>{{ $o['branch'] }}</td><td>{{ $o['status'] }}</td><td class="num">{{ $o['deadline'] }}</td><td class="num">{{ $o['days'] }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if($closeStatus)
        <div class="card" id="year-close">
            <h2>إغلاق العام الدراسي</h2>
            <p>
                الحالة: <span class="badge {{ $closeStatus['closed'] ? 'bad' : 'ok' }}">{{ $closeStatus['closed'] ? 'مغلق' : 'مفتوح' }}</span>
                @if($closeStatus['last']) - آخر إجراء: {{ $closeStatus['last']->action === 'CLOSE' ? 'إغلاق' : 'إعادة فتح' }} ({{ \App\Support\InstituteClock::show($closeStatus['last']->created_at) }}) @endif
            </p>
            @if(! $closeStatus['closed'] && count($closeStatus['unfinished']) > 0)
                <p class="small">فروع لم يكتمل ترحيلها: {{ implode('، ', $closeStatus['unfinished']) }}. يلزم قرار مركزي يسرد استثناءاتها للإغلاق.</p>
            @endif
            <div class="actions">
                <input type="text" id="year-reason" placeholder="سبب الإغلاق / إعادة الفتح (إلزامي)" aria-label="سبب الإغلاق أو إعادة الفتح">
                @if(! $closeStatus['closed'])
                    <button class="btn danger" id="btn-close-year" type="button" data-year="{{ $from }}" data-basis="{{ count($closeStatus['unfinished']) === 0 ? 'ALL_ROLLED' : 'CENTRAL_DECISION' }}" data-exceptions="{{ json_encode($closeStatus['unfinished_ids']) }}">إغلاق العام</button>
                @else
                    <button class="btn alt" id="btn-reopen-year" type="button" data-year="{{ $from }}">إعادة فتح العام</button>
                @endif
            </div>
        </div>
    @endif
</div>

<script>
(function () {
    const msg = document.getElementById('msg');
    function show(ok, text) { msg.className = ok ? 'ok' : 'err'; msg.textContent = text; }
    function detail(json) {
        const errs = json.errors ? Object.values(json.errors).flat().filter(function (x) { return typeof x === 'string'; }).join(' ') : '';
        return (json.message || 'تعذر تنفيذ العملية.') + ' ' + errs;
    }
    async function call(method, url, body, button, reload) {
        if (button) button.disabled = true;
        try {
            const res = await fetch(url, {
                method: method, credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: method === 'GET' ? undefined : JSON.stringify(body || {}),
            });
            const json = await res.json().catch(function () { return {}; });
            if (res.ok) { if (reload !== false) { show(true, json.message || 'تمت العملية.'); setTimeout(function () { location.reload(); }, 800); } return json; }
            show(false, detail(json));
        } catch (e) { show(false, 'تعذر الاتصال بالخادم.'); }
        if (button) button.disabled = false;
        return null;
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
        const form = document.querySelector('form.card[action="/rollover"]'), key = 'results.rollover';
        if (!form) return;
        if (restoreOnce(key, '/rollover', form, ['from_year', 'to_year', 'branch'])) return;
        const get = n => form.elements[n] ? form.elements[n].value : '';
        const keep = () => PageState.save(key, { from_year: get('from_year'), to_year: get('to_year'), branch: get('branch') }, { url: false });
        keep(); form.addEventListener('submit', keep);
        const oc = document.getElementById('row-outcome'), sb = document.getElementById('row-search');
        if (!oc || !sb) return;
        const apply = () => {
            const t = sb.value.trim().toLowerCase();
            document.querySelectorAll('tr[data-enrollment]').forEach(r => {
                r.style.display = (!t || (r.children[0].textContent + ' ' + r.children[1].textContent).toLowerCase().includes(t)) && (!oc.value || r.children[4].textContent.trim() === oc.value) ? '' : 'none';
            });
        };
        oc.addEventListener('change', apply); sb.addEventListener('input', apply);
        sb.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); });
    })();
    function need(input, label) {
        const v = input ? input.value.trim() : '';
        if (v.length < 5) { show(false, label + ' مطلوب (5 أحرف على الأقل).'); return null; }
        return v;
    }
    function bind(id, handler) { const el = document.getElementById(id); if (el) el.addEventListener('click', function () { handler(el); }); }

    bind('btn-confirm-renewals', function (b) {
        const ids = Array.prototype.map.call(document.querySelectorAll('.renewal-pick:checked'), function (c) { return +c.value; });
        if (ids.length === 0) { show(false, 'حدّد قيداً واحداً على الأقل.'); return; }
        call('POST', '/api/v1/rollover/intisab/confirm', { ids: ids }, b);
    });
    bind('btn-plan', function (b) {
        call('POST', '/api/v1/rollover/runs', { branch: +b.dataset.branch, from_year: +b.dataset.from, to_year: +b.dataset.to }, b);
    });
    bind('btn-start', function (b) {
        const notes = need(document.getElementById('start-notes'), 'ملاحظات قرار الترحيل');
        if (notes) call('POST', '/api/v1/rollover/runs/' + b.dataset.id + '/start', { notes: notes }, b);
    });
    bind('btn-pause', function (b) { call('POST', '/api/v1/rollover/runs/' + b.dataset.id + '/pause', {}, b); });
    bind('btn-cancel', function (b) {
        const reason = need(document.getElementById('cancel-reason'), 'سبب الإلغاء');
        if (reason) call('POST', '/api/v1/rollover/runs/' + b.dataset.id + '/cancel', { reason: reason }, b);
    });
    bind('btn-revert', function (b) {
        const reason = need(document.getElementById('revert-reason'), 'سبب التراجع');
        if (reason && confirm('سيُلغى القيد الجديد لكل طالب دون حذف، وتُعاد حالات المصدر. متابعة؟')) call('POST', '/api/v1/rollover/runs/' + b.dataset.id + '/revert', { reason: reason }, b);
    });
    bind('btn-advance', async function (b) {
        b.disabled = true;
        // each call works for a few seconds at most; the page asks again until nothing is pending
        for (let i = 0; i < 400; i++) {
            const json = await call('POST', '/api/v1/rollover/runs/' + b.dataset.id + '/advance', {}, null, false);
            if (!json) { b.disabled = false; return; }
            const p = json.data;
            document.getElementById('progress-fill').style.width = p.percent + '%';
            document.getElementById('p-done').textContent = p.done;
            document.getElementById('p-pending').textContent = p.pending;
            document.getElementById('p-errors').textContent = p.errors;
            if (p.pending === 0) { show(true, 'اكتمل التنفيذ: ' + p.status_label); setTimeout(function () { location.reload(); }, 900); return; }
        }
        b.disabled = false;
    });
    document.querySelectorAll('button.retry').forEach(function (b) {
        b.addEventListener('click', function () { call('POST', '/api/v1/rollover/items/' + b.dataset.id + '/retry', {}, b); });
    });
    document.querySelectorAll('button.exceptional').forEach(function (b) {
        b.addEventListener('click', function () {
            const notes = need(b.closest('td').querySelector('.exc-notes'), 'ملاحظات القرار الاستثنائي');
            if (notes) call('POST', '/api/v1/rollover/items/' + b.dataset.id + '/exceptional', { notes: notes }, b);
        });
    });
    bind('btn-movement-exception', async function (b) {
        const number = document.getElementById('mx-number').value.trim();
        if (!number) { show(false, 'الرقم الأكاديمي مطلوب.'); return; }
        const reason = need(document.getElementById('mx-reason'), 'سبب الاستثناء');
        if (!reason) return;
        const found = await call('GET', '/api/v1/students?search=' + encodeURIComponent(number), null, b, false);
        if (!found) return;
        const list = (found.data && found.data.data) || [];
        const student = list.find(function (x) { return String(x.academic_number) === number; });
        if (!student) { show(false, 'لا يوجد طالب بهذا الرقم الأكاديمي.'); b.disabled = false; return; }
        if (!confirm('تسجيل استثناء حركة للطالب ' + (student.full_name || number) + '؟')) { b.disabled = false; return; }
        const done = await call('POST', '/api/v1/rollover/students/' + student.id + '/movement-exception', { reason: reason }, b, false);
        if (done) {
            show(true, (done.message || 'سُجّل الاستثناء.') + (done.data && done.data.decision_number ? ' رقم القرار: ' + done.data.decision_number : ''));
            document.getElementById('mx-number').value = ''; document.getElementById('mx-reason').value = ''; b.disabled = false;
        }
    });
    bind('btn-close-year', function (b) {
        const reason = need(document.getElementById('year-reason'), 'سبب الإغلاق');
        if (!reason) return;
        const exceptions = JSON.parse(b.dataset.exceptions || '[]');
        if (b.dataset.basis === 'CENTRAL_DECISION' && !confirm('سيُغلق العام بقرار مركزي مع استثناء الفروع التي لم يكتمل ترحيلها (' + exceptions.length + '). متابعة؟')) return;
        call('POST', '/api/v1/rollover/years/' + b.dataset.year + '/close', { basis: b.dataset.basis, reason: reason, exception_branch_ids: exceptions }, b);
    });
    bind('btn-reopen-year', function (b) {
        const reason = need(document.getElementById('year-reason'), 'سبب إعادة الفتح');
        if (reason) call('POST', '/api/v1/rollover/years/' + b.dataset.year + '/reopen', { reason: reason }, b);
    });
})();
</script>
</body>
</html>
