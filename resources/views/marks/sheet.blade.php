<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>رصد الدرجات - كشف رقم {{ $sheetId }}</title>
    <style>
        [x-cloak] { display: none !important; }
        * { box-sizing: border-box; }
        body { font-family: var(--app-font-family); background: #f1f5f9; color: #0f172a; margin: 0; line-height: 1.6; }
        .page { max-width: 1100px; margin: 0 auto; padding: 16px; }
        .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; margin-bottom: 12px; }
        h1 { font-size: 20px; margin: 0; color: var(--primary-dark); }
        .card { background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
        .meta { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 6px 16px; font-size: 14px; }
        .meta b { color: #475569; font-weight: 600; }
        .badge { display: inline-block; padding: 1px 10px; border-radius: 999px; font-size: 12px; border: 1px solid #94a3b8; background: #f8fafc; }
        .badge.ok { border-color: #16a34a; background: #f0fdf4; color: #166534; }
        .badge.warn { border-color: #d97706; background: #fffbeb; color: #92400e; }
        .badge.bad { border-color: #dc2626; background: #fef2f2; color: #991b1b; }
        .msg { padding: 8px 12px; border-radius: 8px; margin-bottom: 10px; font-size: 14px; }
        .msg.err { background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; }
        .msg.info { background: rgb(var(--shade-50, 239 246 255)); border: 1px solid rgb(var(--shade-300, 147 197 253)); color: rgb(var(--shade-900, 30 58 138)); }
        .msg.warn { background: #fffbeb; border: 1px solid #fcd34d; color: #92400e; }
        .msg.okm { background: #f0fdf4; border: 1px solid #86efac; color: #166534; }
        .wrap { overflow: auto; max-height: 72vh; }
        table { border-collapse: collapse; width: 100%; background: #fff; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: right; font-size: 14px; vertical-align: middle; }
        th { background: #e2e8f0; position: sticky; top: 0; z-index: 2; }
        td.num { text-align: center; white-space: nowrap; }
        input.val { width: 90px; padding: 5px 6px; font-size: 15px; border: 1px solid #94a3b8; border-radius: 6px; text-align: center; direction: ltr; }
        input.val:disabled, select:disabled { background: #f1f5f9; color: #64748b; }
        select { padding: 5px; border: 1px solid #94a3b8; border-radius: 6px; font-size: 14px; background: #fff; }
        input.val.bad { border-color: #dc2626; background: #fef2f2; }
        tr.dirty td { background: #fffbeb; }
        tr.failed td { background: #fef2f2; }
        .sticky-progress { position: sticky; top: 0; z-index: 30; background: #fff; border-bottom: 1px solid #e2e8f0; margin: -12px -14px 10px; padding: 8px 14px; border-radius: 10px 10px 0 0; display: flex; flex-wrap: wrap; gap: 6px 14px; align-items: center; font-size: 14px; }
        .sticky-progress .push { margin-inline-start: auto; display: flex; gap: 6px; }
        .meta-line { display: flex; flex-wrap: wrap; gap: 6px 18px; align-items: center; font-size: 14px; }
        .meta-line b { color: #475569; font-weight: 600; }
        .pill { padding: 2px 10px; border-radius: 8px; font-size: 13px; }
        .pill.ok { background: #f0fdf4; border: 1px solid #86efac; color: #166534; }
        .pill.bad { background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; }
        .actions-row { display: flex; flex-wrap: wrap; gap: 8px 16px; align-items: center; justify-content: space-between; margin-top: 10px; padding-top: 10px; border-top: 1px solid #e2e8f0; }
        #mode-switcher { display: flex; flex-wrap: wrap; gap: 6px 10px; align-items: center; }
        #approval-bar { display: flex; flex-wrap: wrap; gap: 6px; }
        .tabs { display: inline-flex; border: 1px solid var(--primary-dark); border-radius: 8px; overflow: hidden; }
        .tabs button { border: 0; background: #fff; color: var(--primary-dark); padding: 5px 14px; font: inherit; font-size: 14px; cursor: pointer; }
        .tabs button + button { border-inline-start: 1px solid var(--primary-dark); }
        .tabs button.on { background: var(--primary-dark); color: #fff; font-weight: 700; }
        .sticky-progress .track { flex: 1 1 120px; height: 8px; background: #e2e8f0; border-radius: 999px; overflow: hidden; }
        .sticky-progress .fill { height: 100%; background: #16a34a; }
        .linklike { background: none; border: 0; padding: 0; color: var(--primary-dark); text-decoration: underline; cursor: pointer; font: inherit; }
        .tools { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 8px; font-size: 14px; }
        select.st { width: 110px; }
        tr.conflict td { background: #fee2e2; }
        tr.excluded td { color: #94a3b8; }
        tr.norule td { color: #94a3b8; background: #f8fafc; }
        .cellmsg { font-size: 12px; color: #b91c1c; display: block; }
        button.btn { padding: 7px 16px; border-radius: 8px; border: 1px solid var(--primary-dark); background: var(--primary-dark); color: #fff; font-size: 14px; cursor: pointer; }
        button.btn.sec { background: #fff; color: var(--primary-dark); }
        button.btn:disabled { opacity: .5; cursor: not-allowed; }
        .small { font-size: 12px; color: #64748b; }
        /* US3: locked cells, approval bar and the approve / missing-students dialog */
        tr.locked td { background: #f8fafc; }
        a.btn { display: inline-block; text-decoration: none; padding: 7px 16px; border-radius: 8px; border: 1px solid var(--primary-dark); background: #fff; color: var(--primary-dark); font-size: 14px; }
        button.btn.approve { background: #166534; border-color: #166534; }
        .overlay { position: fixed; inset: 0; background: rgba(15, 23, 42, .55); display: flex; align-items: center; justify-content: center; z-index: 50; padding: 12px; }
        .dialog { background: #fff; border-radius: 12px; max-width: 520px; width: 100%; max-height: 85vh; overflow: auto; padding: 16px 18px; }
        .dialog h2 { margin: 0 0 8px; font-size: 18px; color: var(--primary-dark); }
        .dialog ol { margin: 8px 0; padding-inline-start: 22px; }
        .dialog .actions { display: flex; gap: 8px; justify-content: flex-end; margin-top: 12px; }
        /* page title and the navigation between sheets */
        .eyebrow { font-size: 12px; color: #64748b; font-weight: 700; }
        .subtitle { font-size: 13px; color: #475569; margin-top: 2px; }
        #sheet-nav { background: #f8fafc; }
        .nav-row { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; }
        .nav-row label { display: flex; flex-direction: column; font-size: 12px; color: #475569; gap: 2px; }
        .nav-row select { min-width: 150px; }
        .nav-steps { display: flex; gap: 6px; margin-inline-start: auto; }
        th .sub { display: block; font-size: 11px; font-weight: 400; color: #64748b; }
        td.total { font-weight: 700; color: var(--primary-dark); }
    </style>
    @include('partials.service-page')
</head>
<body>
{{-- US8 BEGIN --}}
@php
    $canAuditView = (bool) (auth()->user()?->hasPermission('marks.audit_view'));
@endphp
{{-- US8 END --}}
<div class="page" x-data="marksSheetPage({{ (int) $sheetId }})" x-init="load().then(() => { autoSyncRoster(); navInit(); })">
    <div class="bar">
        <div>
            <div class="eyebrow">رصد الدرجات</div>
            <h1 x-text="sheet.subject_name || 'رصد الدرجات'">رصد الدرجات</h1>
            <div class="subtitle" x-show="sheet.id" x-cloak x-text="[sheet.level_name, periodLabel(), roundLabel(), navBranchName()].filter(Boolean).join(' · ')"></div>
        </div>
        <div>
            @include('partials.back-link', ['href' => '/marks/sheets', 'label' => 'العودة إلى كشوف الرصد'])
        </div>
    </div>

    {{-- navigation between sheets of the same year: only sheets this user can open (the list API is scoped to the user's branch,
         sections and diploma permission); the branch picker is offered to a general-administration user only --}}
    <div class="card" id="sheet-nav" x-show="sheet.id" x-cloak>
        <div class="nav-row">
            @if (count($nav['branches']))
            <label>الفرع
                <select id="nav-branch" x-model="nav.branch" @change="navChangeScope()" :disabled="navBusy">
                    @foreach ($nav['branches'] as $b)
                        <option value="{{ $b['id'] }}">{{ $b['name'] }}</option>
                    @endforeach
                </select>
            </label>
            @endif
            <label>المرحلة
                <select id="nav-level" x-model="nav.level" @change="navChangeScope()" :disabled="navBusy">
                    @foreach ($nav['levels'] as $l)
                        <option value="{{ $l['id'] }}">{{ $l['name'] }}</option>
                    @endforeach
                </select>
            </label>
            <label>المقرر
                <select id="nav-subject" x-model="nav.subject" @change="navGo()" :disabled="navBusy">
                    <template x-for="s in navSubjects()" :key="s.id">
                        <option :value="String(s.id)" x-text="s.name" :selected="String(s.id) === String(nav.subject)"></option>
                    </template>
                </select>
            </label>
            <label>فترة الرصد
                <select id="nav-period" x-model="nav.period" @change="navGo()" :disabled="navBusy">
                    <template x-for="(label, key) in NAV.periods" :key="key">
                        <option :value="key" x-text="label + (navCount(key) ? '' : ' (لا كشوف)')" :selected="key === nav.period"></option>
                    </template>
                </select>
            </label>
            <label>الدور
                <select id="nav-round" x-model="nav.round" @change="navGo()" :disabled="navBusy">
                    <template x-for="(label, key) in NAV.rounds" :key="key">
                        <option :value="key" x-text="label" :selected="key === nav.round"></option>
                    </template>
                </select>
            </label>
            <div class="nav-steps">
                <button type="button" class="btn sec" id="nav-prev" @click="navStep(-1)" :disabled="navBusy || !navNeighbour(-1)" :title="navNeighbour(-1) ? navNeighbour(-1).subject_name : ''">→ المقرر السابق</button>
                <button type="button" class="btn sec" id="nav-next" @click="navStep(1)" :disabled="navBusy || !navNeighbour(1)" :title="navNeighbour(1) ? navNeighbour(1).subject_name : ''">المقرر التالي ←</button>
            </div>
        </div>
        <div class="msg warn" style="margin:8px 0 0" x-show="navMissing" x-cloak>
            <span x-text="navMissingText()"></span>
            @if ($nav['can_create'])
            <button type="button" class="btn" style="margin-inline-start:8px" @click="navCreate()" :disabled="navBusy">فتح هذا الكشف</button>
            @endif
            <button type="button" class="btn sec" style="margin-inline-start:4px" @click="navReset()">رجوع للكشف الحالي</button>
        </div>
    </div>
    @include('partials.page-guide', ['key' => 'marks.sheet', 'steps' => [
        'اكتب درجة كل طالب في خانته؛ تُحفظ تلقائياً.',
        'تنقّل بين الخانات بمفتاح Enter أو الأسهم.',
        'للغائب بلا عذر اكتب «غ»، وللغائب بعذر «ع»، وللغش «غش».',
        'لنقل عمود من Excel: انسخه ثم الصق في أول خانة.',
        'حين تكتمل الخانات اضغط «اعتماد نهائي».',
    ], 'tips' => [
        'الخانة الحمراء قيمتها غير مقبولة.',
    ], 'closed' => true])

    <noscript><div class="msg err">يلزم تفعيل جافاسكربت لاستخدام شاشة الرصد.</div></noscript>

    <div class="msg info" x-show="loading">جارٍ تحميل الكشف...</div>
    <div class="msg err" x-show="errorMessage" x-text="errorMessage"></div>
    <div class="msg okm" x-show="notice" x-text="notice"></div>
    <div class="msg info" x-show="sectionRestricted" x-cloak>تعرض طلاب شعبك فقط.</div>

    <div class="msg warn" x-show="sheet.status === 'returned' && sheet.return_reason" x-cloak>أُعيد الكشف إلى الفرع. السبب: <b x-text="sheet.return_reason"></b></div>

    {{-- one card for the sheet state, the period, the entry modes and the approval actions --}}
    <div class="card" id="sheet-header">
        <div class="meta-line">
            <span class="badge" :class="statusClass()" x-text="statusLabel()"></span>
            <span x-show="sheet.requires_central">يحتاج اعتماداً مركزياً</span>
            <span x-show="sheet.teacher_name"><b>المدرس:</b> <span x-text="sheet.teacher_name"></span></span>
            {{-- US7 BEGIN: assessment-period banner and countdown --}}
            <span id="period-banner" class="pill" :class="period.open ? 'ok' : 'bad'" x-show="sheet.id" x-cloak>
                <template x-if="period.open">
                    <span>فترة الرصد مفتوحة<span x-show="windowClosesAt"> وتنتهي في <b x-text="windowClosesText()"></b> (متبقٍ: <b x-text="countdownText()"></b>)</span>.</span>
                </template>
                <template x-if="!period.open">
                    <span><b x-text="periodClosedText()"></b></span>
                </template>
            </span>
            {{-- US7 END --}}
        </div>
        <div class="msg warn" style="margin:8px 0 0" x-show="sheet.locked">الكشف معتمد ومقفل؛ لتعديل درجة بعينها قدّم طلب فك اعتماد.</div>
        <div class="actions-row">
            {{-- US2 BEGIN: entry-mode switcher (by subject = this page, by student, by group) and roster sync --}}
            <div id="mode-switcher" class="small">
                <label>الشعبة:
                    <select id="group-select" x-model="group" @change="changeGroup()">
                        <option value="">كل الطلبة</option>
                        <template x-for="g in groups" :key="g.id">
                            <option :value="g.id" x-text="g.name"></option>
                        </template>
                    </select>
                </label>
                <label x-show="cells.some(c => c.gender === 'MALE') && cells.some(c => c.gender === 'FEMALE')">
                    <select x-model="gender" aria-label="الطلبة أو الطالبات">
                        <option value="">الطلبة والطالبات</option>
                        <option value="MALE">الطلبة فقط</option>
                        <option value="FEMALE">الطالبات فقط</option>
                    </select>
                </label>
                <label x-show="!blind">
                    <select x-model="studentJump" @change="openStudent()">
                        <option value="">رصد طالب واحد بكل مقرراته</option>
                        <template x-for="c in tabCells()" :key="c.mark_id">
                            <option :value="c.enrollment_id" x-text="c.student_name"></option>
                        </template>
                    </select>
                </label>
                <button type="button" class="btn sec" x-show="canBlind" @click="toggleBlind()" :disabled="saving || loading" x-text="blind ? 'إيقاف الرصد المحجوب' : 'الرصد المحجوب'"></button>
                <button type="button" class="btn sec" @click="syncRoster()" :disabled="saving || syncing || sheet.locked">تحديث قائمة الطلاب</button>
            </div>
            {{-- US2 END --}}
            {{-- US3: review print and branch final approval --}}
            <div id="approval-bar">
                <a class="btn" :href="'/marks/sheets/' + id + '/review-print'" target="_blank" rel="noopener">طباعة كشف المراجعة</a>
                <button type="button" class="btn approve" x-show="sheet.can_approve" @click="askApprove()" :disabled="saving || approving">اعتماد نهائي</button>
                {{-- US5 BEGIN --}}
                <a class="btn" href="/marks/unlock-requests" target="_blank" rel="noopener">طلبات فك الاعتماد</a>
                <button type="button" class="btn approve" x-show="canReapprove" @click="askReapprove()" :disabled="saving || approving">إعادة الاعتماد</button>
                <button type="button" class="btn sec" x-show="canReturnLate" @click="errorMessage = ''; dialog = 'return-late'" :disabled="approving">إعادة إلى الفرع لإضافة طلاب</button>
                {{-- US5 END --}}
                {{-- US8 BEGIN --}}
                @if($canAuditView ?? false)
                <button type="button" class="btn sec" @click="openHistory(null)">سجل الكشف</button>
                @endif
                {{-- US8 END --}}
            </div>
        </div>
    </div>

    <div class="card" id="grid-card">
        {{-- stays on screen while scrolling: the tab, its progress, unsaved changes and the save buttons --}}
        <div class="sticky-progress" id="progress-sticky">
            <div class="tabs" id="type-tabs" role="tablist" x-show="hasBothTypes()" x-cloak>
                <button type="button" role="tab" :aria-selected="kind === 'REGULAR'" :class="{ on: kind === 'REGULAR' }" @click="setKind('REGULAR')" x-text="'طلاب النظام (' + typeCount('REGULAR') + ')'"></button>
                <button type="button" role="tab" :aria-selected="kind === 'INTISAB'" :class="{ on: kind === 'INTISAB' }" @click="setKind('INTISAB')" x-text="'طلاب الانتساب (' + typeCount('INTISAB') + ')'"></button>
            </div>
            <span class="badge" x-show="!hasBothTypes() && onlyType() === 'INTISAB'" x-cloak>طلاب الانتساب</span>
            <span><b>المُنجَز:</b> <span x-text="tabProgress().filled_required + ' من ' + tabProgress().required"></span></span>
            <div class="track"><div class="fill" :style="'width:' + progressPercent() + '%'"></div></div>
            <span class="small" x-show="hasBothTypes()" x-cloak x-text="'الكشف كله: ' + progress.filled_required + ' من ' + progress.required"></span>
            <span class="badge warn" x-show="dirtyCount() > 0" x-text="'لم تُحفظ: ' + dirtyCount()"></span>
            <span class="badge bad" x-show="failedCount() > 0" x-text="'بها خطأ: ' + failedCount()"></span>
            <span class="small" x-show="dirtyCount() === 0 && savedAt" x-text="'آخر حفظ: ' + savedAt"></span>
            <span class="push">
                <button type="button" class="btn sec" @click="reload()" :disabled="saving || loading">تحديث</button>
                <button type="button" class="btn" @click="save()" :disabled="saving || dirtyCount() === 0" x-text="saving ? 'جارٍ الحفظ...' : 'حفظ الآن'"></button>
            </span>
        </div>

        {{-- marks the rules in force refuse, left by a change of the rules --}}
        <div class="msg err" id="over-limit" x-show="overCount() > 0" x-cloak>
            <span x-text="'درجات أعلى من الحد في القواعد الحالية: ' + overCount() + '. صحّحها قبل الاعتماد، وإذا كان الحد صفراً فاترك الخانة فارغة.'"></span>
            <button type="button" class="linklike" @click="toggleOver()" x-text="onlyOver ? 'عرض كل الطلبة' : 'عرضها وحدها'"></button>
        </div>

        <div class="tools">
            <input type="text" x-model="search" id="student-search" placeholder="بحث عن طالب بالاسم أو الرقم" style="padding:5px 8px;border:1px solid #94a3b8;border-radius:6px;min-width:220px" @keydown.enter.prevent="focusFirstVisible()">
            <label><input type="checkbox" x-model="onlyEmpty"> الخانات الفارغة فقط</label>
            <button type="button" class="btn sec" @click="focusNextEmpty()">الخانة الفارغة التالية</button>
            <span class="small" x-show="blind">الرصد المحجوب: تظهر الأرقام السرية بدل أسماء الطلبة.</span>
        </div>

        <div class="wrap">
            <table id="marks-grid">
                <thead>
                    <tr>
                        <th>#</th>
                        <th x-text="blind ? 'الرقم السري' : 'الطالب'"></th>
                        <th x-show="!blind">الرقم الأكاديمي</th>
                        <th x-show="hasSeats()">رقم الجلوس</th>
                        <th>الحالة</th>
                        <th>الدرجة</th>
                        <th>الحد الأعلى</th>
                        <th title="مجموع الطالب في المقرر حتى الآن">مجموع المقرر<span class="sub">من كل الفترات</span></th>
                        {{-- US5 BEGIN --}}
                        <th x-show="sheet.locked">فك الاعتماد</th>
                        {{-- US5 END --}}
                        {{-- US8 BEGIN --}}
                        @if($canAuditView ?? false)<th>السجل</th>@endif
                        {{-- US8 END --}}
                    </tr>
                </thead>
                <tbody>
                    <template x-for="cell in visibleCells()" :key="cell.mark_id">
                        <tr :id="'row-' + cell.mark_id" :class="{ dirty: cell.dirty, failed: cell.bad || cell.over, conflict: cell.conflict, excluded: cell.roster_state !== 'ACTIVE', norule: cell.no_rule, locked: sheet.locked && !cell.editable }">
                            <td class="num" x-text="cell.n"></td>
                            <td>
                                <span x-text="who(cell)" :title="cell.no_rule ? 'لا توجد قاعدة لصفة قيد هذا الطالب' : null"></span>
                                <span class="badge warn" x-show="cell.dirty && !cell.bad">لم يُحفظ</span>
                                <span class="badge bad" x-show="cell.bad">لم يُحفظ: خطأ</span>
                                <span class="badge bad" x-show="cell.over && !cell.dirty">أعلى من الحد</span>
                                <span class="badge" x-show="cell.status !== 'VALUE' && cell.status !== 'EMPTY'" x-text="statusName(cell.status)"></span>
                                <span class="badge" x-show="!cell.is_required">غير مطلوب</span>
                                <span class="badge warn" x-show="cell.roster_state !== 'ACTIVE'">خارج الكشف</span>
                                <span class="badge" x-show="sheet.locked && !cell.editable && cell.roster_state === 'ACTIVE'">مقفلة</span>
                                <span class="badge ok" x-show="sheet.locked && cell.editable">مفتوحة بطلب فك اعتماد</span>
                                <span class="cellmsg" x-show="cell.message" x-text="cell.message"></span>
                            </td>
                            <td class="num" x-show="!blind" x-text="cell.academic_number || '-'"></td>
                            <td class="num" x-show="hasSeats()" x-text="cell.seat_number || '-'"></td>
                            <td>
                                <select class="st" tabindex="-1" x-model="cell.status" :disabled="!cell.editable" @change="onStatus(cell)">
                                    <option value="VALUE">درجة</option>
                                    <option value="EMPTY">فارغة</option>
                                    <option value="ABSENT_EXCUSED">غائب بعذر</option>
                                    <option value="ABSENT_UNEXCUSED">غائب بلا عذر</option>
                                    <option value="CHEATING">غش</option>
                                </select>
                            </td>
                            <td class="num">
                                <input class="val" type="text" inputmode="numeric" autocomplete="off" data-grid="1"
                                       :class="{ bad: cell.bad }" :title="cell.no_rule ? 'لا توجد قاعدة لصفة قيد هذا الطالب' : null"
                                       @paste="onPaste($event, cell)"
                                       x-model="cell.input" :disabled="!cell.editable || (cell.status !== 'VALUE' && cell.status !== 'EMPTY')"
                                       @input="onInput(cell, $event)" @change="onCommit(cell)"
                                       @keydown.enter.prevent="moveFocus($event, 1, cell)" @keydown.arrow-down.prevent="moveFocus($event, 1, cell)" @keydown.arrow-up.prevent="moveFocus($event, -1, cell)">
                            </td>
                            <td class="num" x-text="cell.max_value === null ? '-' : cell.max_value"></td>
                            <td class="num total" x-text="derivedTotal(cell)" :title="derivedTitle(cell)"></td>
                            {{-- US5 BEGIN: single-cell unlock request action and state --}}
                            <td class="num" x-show="sheet.locked">
                                <button type="button" class="btn sec" x-show="cell.can_request_unlock" @click="askUnlock(cell)">طلب فك اعتماد</button>
                                <span class="badge warn" x-show="cell.unlock && cell.unlock.status === 'PENDING'" x-text="'طلب قيد الانتظار ' + (cell.unlock ? cell.unlock.number : '')"></span>
                                <span class="badge ok" x-show="cell.unlock && cell.unlock.status === 'APPROVED'" x-text="cell.unlock && cell.unlock.changed ? 'عُدِّلت' : 'بانتظار التعديل'"></span>
                            </td>
                            {{-- US5 END --}}
                            {{-- US8 BEGIN --}}
                            @if($canAuditView ?? false)
                            <td class="num"><button type="button" class="btn sec" @click="openHistory(cell)">سجل الخانة</button></td>
                            @endif
                            {{-- US8 END --}}
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
        <div class="small" style="margin-top:6px" x-show="!loading && cells.length === 0">لا يوجد طلاب مقيّدون في هذا الكشف.</div>
        <div class="small" style="margin-top:8px">اختصارات: غ = غائب بلا عذر، ع = غائب بعذر، غش = غش.</div>
    </div>

    {{-- US3: confirm approval --}}
    <div class="overlay" id="approve-dialog" x-cloak x-show="dialog === 'confirm'">
        <div class="dialog">
            <h2>اعتماد الكشف نهائياً</h2>
            <p>سيُقفل الكشف بعد الاعتماد ولا يُعدَّل أي رقم فيه إلا بطلب فك اعتماد فردي يوافق عليه مدير مكتب الدراسة والامتحانات. هل راجعت الدرجات مع أوراق الإجابة؟</p>
            <div class="msg err" x-show="approveError" x-text="approveError"></div>
            <div class="actions">
                <button type="button" class="btn sec" @click="closeDialog()" :disabled="approving">إلغاء</button>
                <button type="button" class="btn approve" @click="approve()" :disabled="approving" x-text="approving ? 'جارٍ الاعتماد...' : 'نعم، اعتماد نهائي'"></button>
            </div>
        </div>
    </div>

    {{-- US3: students still without a mark --}}
    <div class="overlay" id="missing-dialog" x-cloak x-show="dialog === 'missing'">
        <div class="dialog">
            <h2>الطلاب الذين لم تُرصد درجاتهم</h2>
            <p>لا يمكن اعتماد الكشف قبل أن يكون لكل طالب درجة أو حالة (غائب أو غش). أدخل ما يلزم لهؤلاء الطلاب ثم أعد الاعتماد.</p>
            <ol>
                <template x-for="m in missing" :key="m.enrollment_id">
                    <li><button type="button" class="linklike" @click="goToEnrollment(m.enrollment_id)" x-text="missingName(m)"></button></li>
                </template>
            </ol>
            <div class="actions">
                <button type="button" class="btn" @click="closeDialog()">حسناً، سأكمل الإدخال</button>
            </div>
        </div>
    </div>

    {{-- roster drift: the roster changed after the sheet was opened --}}
    <div class="overlay" id="roster-dialog" x-cloak x-show="dialog === 'roster'">
        <div class="dialog">
            <h2>تغيّرت قائمة الطلاب</h2>
            <p>تغيّرت قائمة الطلاب بعد فتح الكشف. حدّث القائمة ثم أعد الاعتماد.</p>
            <template x-if="rosterDrift.added.length">
                <div><strong>طلاب أُضيفوا</strong>
                    <ol><template x-for="m in rosterDrift.added" :key="m.enrollment_id"><li x-text="m.name || ('#' + m.enrollment_id)"></li></template></ol></div>
            </template>
            <template x-if="rosterDrift.left.length">
                <div><strong>طلاب خرجوا من القائمة</strong>
                    <ol><template x-for="m in rosterDrift.left" :key="m.enrollment_id"><li x-text="m.name || ('#' + m.enrollment_id)"></li></template></ol></div>
            </template>
            <div class="actions">
                <button type="button" class="btn" @click="closeDialog(); syncRoster()" :disabled="syncing">تحديث القائمة</button>
                <button type="button" class="btn sec" @click="closeDialog()">إغلاق</button>
            </div>
        </div>
    </div>

    {{-- US5 BEGIN: single-cell unlock request dialog and the re-approval dialog --}}
    <div class="overlay" id="unlock-dialog" x-cloak x-show="dialog === 'unlock'">
        <div class="dialog">
            <h2>طلب فك اعتماد درجة</h2>
            <p>الطالب: <b x-text="who(unlockCell)"></b> — الدرجة الحالية: <b x-text="unlockCurrent()"></b>. يفتح قبول الطلب هذه الخانة وحدها، ولا يوافق عليه إلا مدير مكتب الدراسة والامتحانات.</p>
            <label class="small" for="unlock-kind">الدرجة المطلوبة</label>
            <select id="unlock-kind" x-model="unlockForm.status">
                <option value="VALUE">درجة</option>
                <option value="ABSENT_EXCUSED">غائب بعذر</option>
                <option value="ABSENT_UNEXCUSED">غائب بدون عذر</option>
                <option value="CHEATING">غش</option>
            </select>
            <input class="val" type="text" inputmode="numeric" autocomplete="off" x-model="unlockForm.value" x-show="unlockForm.status === 'VALUE'" placeholder="الدرجة">
            <div style="margin-top:8px">
                <label class="small" for="unlock-reason">سبب طلب فك الاعتماد</label>
                <textarea id="unlock-reason" x-model="unlockForm.reason" maxlength="1000" style="width:100%;min-height:80px" placeholder="مثال: خطأ في نقل الدرجة من ورقة الإجابة"></textarea>
            </div>
            <div class="msg err" x-show="unlockError" x-text="unlockError"></div>
            <div class="actions">
                <button type="button" class="btn sec" @click="closeDialog()" :disabled="unlockBusy">إلغاء</button>
                <button type="button" class="btn" @click="sendUnlock()" :disabled="unlockBusy || unlockForm.reason.trim().length < 5" x-text="unlockBusy ? 'جارٍ الإرسال...' : 'إرسال الطلب'"></button>
            </div>
        </div>
    </div>

    <div class="overlay" id="return-late-dialog" x-cloak x-show="dialog === 'return-late'">
        <div class="dialog">
            <h2>إعادة إلى الفرع لإضافة طلاب</h2>
            <p>قُيّد طلاب بعد اعتماد هذا الكشف وليست لهم خانات فيه. عند الإعادة يُلغى اعتماد الفرع وتبقى الدرجات كما هي. بعدها يحدّث الفرع قائمة الطلاب ويرصد درجات الجدد ويعتمد الكشف من جديد قبل إغلاق فترة الرصد.</p>
            <div class="msg err" x-show="errorMessage" x-text="errorMessage"></div>
            <div class="actions">
                <button type="button" class="btn sec" @click="closeDialog()" :disabled="approving">إلغاء</button>
                <button type="button" class="btn" @click="returnLate()" :disabled="approving" x-text="approving ? 'جارٍ الإعادة...' : 'تأكيد الإعادة'"></button>
            </div>
        </div>
    </div>

    <div class="overlay" id="reapprove-dialog" x-cloak x-show="dialog === 'reapprove'">
        <div class="dialog">
            <h2>إعادة الاعتماد</h2>
            <p>ستُقفل الخانات المفتوحة التالية من جديد<span x-show="sheet.requires_central"> ويعود الكشف إلى قائمة الاعتماد المركزي</span>. الخانة التي لم تُعدَّل يلزم تأكيد أن درجتها صحيحة كما هي.</p>
            <ol>
                <template x-for="c in openCells()" :key="c.mark_id">
                    <li>
                        <span x-text="who(c)"></span>
                        <span class="small" x-text="'(' + (c.unlock ? c.unlock.number : '') + ')'"></span>
                        <button type="button" class="btn sec" x-show="!(c.unlock && c.unlock.changed)" @click="toggleConfirm(c.mark_id)" x-text="isConfirmed(c.mark_id) ? 'تم التأكيد: الدرجة صحيحة كما هي' : 'أؤكد أن الدرجة صحيحة كما هي'"></button>
                        <span class="badge ok" x-show="c.unlock && c.unlock.changed">عُدِّلت</span>
                    </li>
                </template>
            </ol>
            <div class="msg err" x-show="reapproveError" x-text="reapproveError"></div>
            <div class="actions">
                <button type="button" class="btn sec" @click="closeDialog()" :disabled="approving">إلغاء</button>
                <button type="button" class="btn approve" @click="reapprove()" :disabled="approving" x-text="approving ? 'جارٍ إعادة الاعتماد...' : 'تأكيد إعادة الاعتماد'"></button>
            </div>
        </div>
    </div>
    {{-- US5 END --}}

    {{-- US8 BEGIN: history drawer (only rendered for holders of marks.audit_view; the server enforces it again) --}}
    @if($canAuditView ?? false)
    <div class="overlay" id="history-drawer" x-cloak x-show="dialog === 'history'">
        <div class="dialog" style="max-width:720px">
            <h2 x-text="histTitle"></h2>
            <div class="msg info" x-show="histBusy">جارٍ تحميل السجل...</div>
            <div class="msg err" x-show="histError" x-text="histError"></div>
            <div class="small" x-show="!histBusy && !histError && histEntries.length === 0">لا توجد أحداث مسجلة بعد.</div>
            <ol style="list-style:none;padding:0;margin:0">
                <template x-for="e in histEntries" :key="e.id">
                    <li style="border-bottom:1px solid #e2e8f0;padding:8px 0">
                        <div><b x-text="e.event_label"></b> <span class="small" x-text="e.at"></span></div>
                        <div class="small" x-text="'بواسطة: ' + (e.actor && e.actor.name ? e.actor.name : '-') + (e.student_name ? ' — الطالب: ' + e.student_name : '')"></div>
                        <div class="small" x-show="histChange(e)" x-text="histChange(e)"></div>
                        <div class="small" x-show="e.approver && e.approver.name" x-text="'المعتمِد: ' + (e.approver ? e.approver.name : '')"></div>
                        <div class="small" x-show="e.request_no" x-text="'رقم الطلب: ' + e.request_no"></div>
                        <div class="small" x-show="e.reason" x-text="'السبب: ' + e.reason"></div>
                    </li>
                </template>
            </ol>
            <div class="actions">
                <button type="button" class="btn sec" @click="dialog = ''">إغلاق</button>
            </div>
        </div>
    </div>
    @endif
    {{-- US8 END --}}
</div>

<script type="application/json" id="sheet-nav-data">@json($nav)</script>
<script>
function marksSheetPage(sheetId) {
    const PERIODS = {
        S1_COURSEWORK: 'أعمال الفصل الأول', S1_EXAM: 'امتحان الفصل الأول', S2_COURSEWORK: 'أعمال الفصل الثاني', S2_EXAM: 'امتحان الفصل الثاني',
        P1_COURSEWORK: 'أعمال الفترة الأولى', P2_COURSEWORK: 'أعمال الفترة الثانية', P1_EXAM: 'امتحان الفترة الأولى', P2_EXAM: 'امتحان الفترة الثانية', DIPLOMA_FINAL: 'امتحان الدبلوم', SECOND_ROUND: 'الدور الثاني',
        SECOND_ROUND_DIPLOMA: 'الدور الثاني للدبلوم'
    };
    const COMPONENTS = { COURSEWORK: 'أعمال السنة', EXAM: 'امتحان', PERIOD: 'أعمال الفترة', PERIOD_EXAM: 'امتحان الفترة', DIPLOMA_EXAM: 'امتحان الدبلوم' };
    const ROUNDS = { FIRST: 'الدور الأول', SECOND: 'الدور الثاني', SPECIAL: 'امتحان خاص', SUPPLEMENTARY: 'امتحان تكميلي' };
    const STATUSES = { draft: 'مسودة', branch_approved: 'معتمد من الفرع', central_approved: 'معتمد مركزياً', returned: 'معاد للفرع' };
    const MAX_CELLS = 200; // same limit as the server
    // navigation choices this user may use (SheetPageController), from the JSON block above the script
    const NAV = (function () {
        const el = document.getElementById('sheet-nav-data');
        try { return Object.assign({ branches: [], levels: [], periods: {}, rounds: {}, can_create: false }, el ? JSON.parse(el.textContent) : {}); } catch (e) { return { branches: [], levels: [], periods: {}, rounds: {}, can_create: false }; }
    })();

    // Pure paste logic (node-checkable): text -> one entry per line; cells = visible rows in displayed order.
    const PASTE_CODES = { 'غش': 'CHEATING', 'ع': 'ABSENT_EXCUSED', 'غ': 'ABSENT_UNEXCUSED' };
    function parsePasteText(text) {
        const lines = String(text).replace(/\r\n?/g, '\n').split('\n');
        if (lines.length > 1 && lines[lines.length - 1] === '') { lines.pop(); } // Excel ends a copied column with a newline
        return lines.map(line => {
            const v = line.split('\t')[0].trim();
            if (v === '') { return { kind: 'skip' }; }
            if (PASTE_CODES[v]) { return { kind: 'status', status: PASTE_CODES[v] }; }
            const n = v
                .replace(/[٠-٩]/g, d => String(d.charCodeAt(0) - 0x0660))
                .replace(/[۰-۹]/g, d => String(d.charCodeAt(0) - 0x06F0))
                .replace(/[٫,،]/g, '.').replace(/\s+/g, '').replace(/\.$/, '');
            return /^\d+(\.0*)?$/.test(n) ? { kind: 'value', value: n } : { kind: 'bad', raw: v };
        });
    }
    function planPaste(text, cells, startIdx) {
        const entries = parsePasteText(text);
        const out = { assign: [], locked: 0, bad: [], pasted: 0 };
        entries.forEach((e, i) => {
            const cell = cells[startIdx + i];
            if (!cell || e.kind === 'skip') { return; }
            if (!cell.editable || cell.no_rule || cell.roster_state !== 'ACTIVE') { out.locked++; return; }
            if (e.kind === 'bad') { out.bad.push(cell); return; }
            out.assign.push({ cell, entry: e });
            out.pasted++;
        });
        return out;
    }
    const ENTRY_NAMES = { VALUE: 'درجة', EMPTY: 'فارغة', ABSENT_EXCUSED: 'غائب بعذر', ABSENT_UNEXCUSED: 'غائب بلا عذر', CHEATING: 'غش' };
    const HEADERS = { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };

    return {
        id: sheetId,
        NAV: NAV,
        nav: { branch: '', level: '', subject: '', period: '', round: 'FIRST' },
        navRows: [],      // the sheets of the chosen level (and branch) in this year, as the list API gives them to this user
        navBusy: false,
        navMissing: false,
        loading: false,
        saving: false,
        errorMessage: '',
        notice: '',
        savedAt: '',
        sheet: {},
        period: { open: true },
        windowClosesAt: null, // US7
        nowTick: Date.now(),  // US7: refreshed by a timer so the countdown moves
        tickTimer: null,      // US7
        progress: { required: 0, filled_required: 0 },
        kind: 'REGULAR',    // the tab on screen: regular students or انتساب students (each type has its own rules and maximums)
        group: '',          // US2: department filter (group mode)
        groups: [],         // US2
        studentJump: '',    // US2: by-student mode
        syncing: false,     // US2
        canEnter: false,
        autoSynced: false,  // M-3: the automatic roster sync runs once per page open
        cells: [],
        timer: null,
        blind: false,        // E8: blind marking (central committee only)
        canBlind: false,     // E8
        sectionRestricted: false, // the view shows only the user's sections
        prevGroup: '',       // E4: the group that is on screen, restored when a switch is refused
        search: '',          // U11
        onlyEmpty: false,    // U8
        onlyOver: false,     // only the marks above their limit
        gender: '',          // boys / girls filter, shown only when the sheet has both
        firstFocused: false, // U1
        lastDerivedAt: 0,    // E5
        derivedTimer: null,  // E5
        // US3 approval state
        dialog: '',
        approving: false,
        approveError: '',
        missing: [],
        rosterDrift: { added: [], left: [] },
        // US5 BEGIN
        canReapprove: false,
        canReturnLate: false,
        unlockCell: {},
        unlockForm: { status: 'VALUE', value: '', reason: '' },
        unlockError: '',
        unlockBusy: false,
        confirmedMarks: [],
        reapproveError: '',
        // US5 END
        // US8 BEGIN
        histTitle: '',
        histEntries: [],
        histBusy: false,
        histError: '',
        // US8 END

        // US7 BEGIN: period banner helpers
        windowClosesText() { return this.windowClosesAt ? new Date(this.windowClosesAt).toLocaleString('ar-LY') : ''; },
        countdownText() {
            if (!this.windowClosesAt) { return ''; }
            const ms = new Date(this.windowClosesAt).getTime() - this.nowTick;
            if (ms <= 0) { return 'انتهت'; }
            const mins = Math.floor(ms / 60000);
            const d = Math.floor(mins / 1440), h = Math.floor((mins % 1440) / 60), m = mins % 60;
            return (d ? d + ' يوم ' : '') + (h || d ? h + ' ساعة ' : '') + m + ' دقيقة';
        },
        periodClosedText() {
            const when = this.windowClosesText();
            switch (this.period.reason_code) {
                case 'NOT_STARTED': return 'فترة الرصد لم تبدأ بعد' + (when ? ' (تبدأ في ' + when + ').' : '.');
                case 'NOT_CONFIGURED': case 'DISABLED': return 'فترة الرصد غير مفتوحة لهذا العام.';
                case 'LEVEL_NOT_IN_SCOPE': return 'فترة الرصد لا تشمل هذه المرحلة الدراسية.';
                default: return 'فترة الرصد مغلقة' + (when ? ' (انتهت في ' + when + ').' : '.');
            }
        },
        // US7 END
        periodLabel() { return PERIODS[this.sheet.period_key] || '...'; },
        componentLabel() { return COMPONENTS[this.sheet.component] || '...'; },
        roundLabel() { return ROUNDS[this.sheet.round] || '...'; },
        statusLabel() { return STATUSES[this.sheet.status] || '...'; },
        statusClass() { return this.sheet.status === 'draft' ? 'warn' : (this.sheet.status === 'returned' ? 'bad' : 'ok'); },
        dirtyCount() { return this.cells.filter(c => c.dirty).length; },
        failedCount() { return this.cells.filter(c => c.bad).length; },
        progressPercent() { const p = this.tabProgress(); return p.required > 0 ? Math.min(100, Math.round(p.filled_required * 100 / p.required)) : 0; },
        // BEGIN regular / انتساب tabs: shown only when the sheet has students of both types
        typeOf(c) { return c.enrollment_type === 'INTISAB' ? 'INTISAB' : 'REGULAR'; },
        typeCount(t) { return this.cells.filter(c => this.typeOf(c) === t && c.roster_state === 'ACTIVE').length; },
        hasBothTypes() { return this.cells.some(c => this.typeOf(c) === 'REGULAR') && this.cells.some(c => this.typeOf(c) === 'INTISAB'); },
        onlyType() { return this.cells.length ? this.typeOf(this.cells[0]) : ''; },
        tabCells() { return this.hasBothTypes() ? this.cells.filter(c => this.typeOf(c) === this.kind) : this.cells; },
        tabProgress() {
            const parts = this.progress.by_type || {};
            return this.hasBothTypes() && parts[this.kind] ? parts[this.kind] : this.progress;
        },
        setKind(t) {
            if (this.kind === t) { return; }
            this.kind = t;
            this.search = '';
            this.$nextTick(() => { const w = document.querySelector('.wrap'); if (w) { w.scrollTop = 0; } });
        },
        // a sheet with one type only keeps no hidden tab: the tab follows the students that exist
        settleKind() {
            if (!this.cells.some(c => this.typeOf(c) === this.kind) && this.cells.length) { this.kind = this.typeOf(this.cells[0]); }
            const seq = {};
            this.cells.forEach(c => { const t = this.typeOf(c); seq[t] = (seq[t] || 0) + 1; c.n = seq[t]; });
        },
        // END regular / انتساب tabs
        hasSeats() { return !this.blind && this.cells.some(c => c.seat_number); },
        statusName(st) { return ENTRY_NAMES[st] || ''; },
        who(cell) {
            if (!cell) { return '-'; }
            if (this.blind) { return cell.confidential_code || '-'; }
            return cell.student_name || '-';
        },
        missingName(m) {
            const c = this.cells.find(x => Number(x.enrollment_id) === Number(m.enrollment_id));
            if (this.blind) { return c ? this.who(c) : 'طالب رقم ' + m.enrollment_id; }
            return m.name || (c ? this.who(c) : 'طالب رقم ' + m.enrollment_id);
        },
        digits(v) {
            return String(v === null || v === undefined ? '' : v)
                .replace(/[\u0660-\u0669]/g, d => String(d.charCodeAt(0) - 0x0660))
                .replace(/[\u06F0-\u06F9]/g, d => String(d.charCodeAt(0) - 0x06F0));
        },
        // U5: Arabic-Indic digits and the Arabic decimal mark become plain digits and a dot before anything is checked or sent
        norm(v) {
            return this.digits(v).replace(/[\u066B,\u060C]/g, '.').replace(/\s+/g, '').replace(/\.$/, '');
        },
        keyOf(cell) { return cell.status + '|' + (cell.status === 'VALUE' ? this.norm(cell.input) : ''); },
        overCount() { return this.cells.filter(c => c.over).length; },
        toggleOver() {
            this.onlyOver = !this.onlyOver;
            const first = this.cells.find(c => c.over);
            if (this.onlyOver && first && !this.tabCells().some(c => c.over)) { this.kind = this.typeOf(first); } // they may be on the other tab
        },
        visibleCells() {
            const q = this.digits(this.search).trim().toLowerCase();
            const onlyOver = this.onlyOver && this.tabCells().some(c => c.over);
            return this.tabCells().filter(c => {
                if (this.gender && c.gender !== this.gender) { return false; }
                if (onlyOver && !c.over) { return false; }
                if (this.onlyEmpty && !(c.dirty || (c.wasEmpty && c.editable))) { return false; }
                if (q) {
                    const hay = this.digits([this.who(c), this.blind ? '' : c.academic_number, this.blind ? '' : c.seat_number].join(' ')).toLowerCase();
                    if (!hay.includes(q)) { return false; }
                }
                return true;
            });
        },
        // BEGIN navigation between sheets
        navBranchName() {
            const b = NAV.branches.find(x => String(x.id) === String(this.sheet.branch_id));
            return b ? b.name : '';
        },
        navInit() {
            const s = this.sheet;
            if (!s.id) { return; }
            this.navMissing = false;
            this.nav = { branch: String(s.branch_id || ''), level: String(s.study_level_id || ''), subject: String(s.subject_id || ''), period: s.period_key || '', round: s.round || 'FIRST' };
            return this.navLoad();
        },
        async navLoad() {
            const q = new URLSearchParams({ year: this.sheet.academic_year_id, level: this.nav.level });
            if (NAV.branches.length && this.nav.branch) { q.set('branch_id', this.nav.branch); }
            this.navBusy = true;
            try {
                const res = await fetch('/api/v1/marks/sheets?' + q.toString(), { headers: HEADERS, credentials: 'same-origin' });
                const body = await res.json().catch(() => ({}));
                this.navRows = res.ok ? (body.data || []).filter(r => !NAV.branches.length || !this.nav.branch || String(r.branch_id) === String(this.nav.branch)) : [];
            } catch (e) {
                this.navRows = [];
            } finally {
                this.navBusy = false;
            }
        },
        navSubjects() {
            const seen = {};
            const out = [];
            this.navRows.forEach(r => {
                if (!seen[r.subject_id]) { seen[r.subject_id] = true; out.push({ id: r.subject_id, name: r.subject_name || ('مقرر ' + r.subject_id) }); }
            });
            return out.sort((a, b) => a.name.localeCompare(b.name, 'ar'));
        },
        navCount(period) { return this.navRows.filter(r => r.period_key === period && r.round === this.nav.round).length; },
        navFind() {
            return this.navRows.find(r => String(r.subject_id) === String(this.nav.subject) && r.period_key === this.nav.period && r.round === this.nav.round) || null;
        },
        // the subjects of this sheet's period and round, by name: «previous» and «next» walk through them
        navNeighbour(step) {
            const list = this.navRows.filter(r => r.period_key === this.sheet.period_key && r.round === this.sheet.round
                && String(r.study_level_id) === String(this.sheet.study_level_id) && String(r.branch_id) === String(this.sheet.branch_id))
                .sort((a, b) => String(a.subject_name || '').localeCompare(String(b.subject_name || ''), 'ar'));
            const i = list.findIndex(r => Number(r.id) === Number(this.id));
            return i < 0 ? null : (list[i + step] || null);
        },
        async navStep(step) {
            const r = this.navNeighbour(step);
            if (r) { await this.navOpen(r.id); }
        },
        async navGo() {
            this.navMissing = false;
            const r = this.navFind();
            if (!r) { this.navMissing = true; return; }
            if (Number(r.id) !== Number(this.id)) { await this.navOpen(r.id); }
        },
        // another level or branch: its sheets are loaded, the same subject is kept when it exists there, otherwise the first one
        async navChangeScope() {
            await this.navLoad();
            const subjects = this.navSubjects();
            if (!subjects.some(x => String(x.id) === String(this.nav.subject))) { this.nav.subject = subjects.length ? String(subjects[0].id) : ''; }
            if (!this.nav.subject) { this.navMissing = true; return; }
            await this.navGo();
        },
        navMissingText() {
            if (!this.navSubjects().length) { return 'لا توجد كشوف رصد مفتوحة لهذه المرحلة في هذا العام.'; }
            const subject = this.navSubjects().find(x => String(x.id) === String(this.nav.subject));
            return 'لا يوجد كشف لمقرر «' + (subject ? subject.name : '') + '» في «' + (NAV.periods[this.nav.period] || '') + '»، ' + (NAV.rounds[this.nav.round] || '') + '.';
        },
        navReset() { this.navInit(); },
        // unsaved marks are saved before leaving; the move is refused while a cell still cannot be saved
        async navSettle() {
            const until = Date.now() + 10000;
            while (this.saving && Date.now() < until) { await new Promise(r => setTimeout(r, 150)); }
        },
        async navOpen(id) {
            this.navBusy = true;
            await this.navSettle(); // an autosave already on its way is waited for, not skipped
            if (this.dirtyCount() > 0) {
                await this.save();
                await this.navSettle();
                if (this.dirtyCount() > 0) {
                    this.navBusy = false;
                    this.errorMessage = 'لم تُحفظ كل الدرجات. صحّح الخانات الحمراء أو احفظها قبل الانتقال إلى كشف آخر.';
                    this.navInit();
                    return;
                }
            }
            this.navBusy = true;
            window.location.href = '/marks/sheets/' + id;
        },
        async navCreate() {
            if (!this.nav.subject || !this.nav.period) { return; }
            const payload = { academic_year_id: +this.sheet.academic_year_id, study_level_id: +this.nav.level, subject_id: +this.nav.subject, period_key: this.nav.period, round: this.nav.round };
            if (NAV.branches.length && this.nav.branch) { payload.branch_id = +this.nav.branch; }
            this.navBusy = true;
            this.errorMessage = '';
            try {
                const res = await fetch('/api/v1/marks/sheets', { method: 'POST', headers: HEADERS, credentials: 'same-origin', body: JSON.stringify(payload) });
                const body = await res.json().catch(() => ({}));
                if (res.ok && body.data && body.data.id) { this.navBusy = false; await this.navOpen(body.data.id); return; }
                this.errorMessage = this.explain(res.status, body);
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. أعد المحاولة.';
            } finally {
                this.navBusy = false;
            }
        },
        // END navigation between sheets

        derivedTotal(cell) {
            const d = cell.derived;
            if (!d || d.subject_total === null || d.subject_total === undefined) { return '-'; }
            return d.max ? d.subject_total + ' من ' + d.max : String(d.subject_total);
        },
        derivedTitle(cell) {
            const d = cell.derived;
            if (!d || d.subject_total === null || d.subject_total === undefined) { return 'لا يُحسب المجموع قبل رصد درجات المقرر.'; }
            const parts = [];
            if (d.coursework !== null && d.coursework !== undefined) { parts.push('أعمال السنة ' + d.coursework); }
            if (d.exam !== null && d.exam !== undefined) { parts.push('الامتحان ' + d.exam); }
            return (parts.length ? parts.join(' + ') + ' = ' : '') + d.subject_total + (d.max ? ' من ' + d.max : '');
        },

        // a saved mark above the limit: the rules changed after it was entered
        isOver(c) { return c.roster_state === 'ACTIVE' && c.value !== null && c.value !== undefined && c.max_value !== null && Number(c.value) > Number(c.max_value); },

        decorate(c, n) {
            return Object.assign({}, c, {
                input: c.value === null || c.value === undefined ? '' : String(c.value),
                dirty: false, conflict: false, bad: false, n: n,
                message: c.editable && c.value !== null && c.value !== undefined && Number(c.value) % 1 !== 0 ? 'درجة بكسر. اكتبها رقماً صحيحاً.' : '',
                wasEmpty: c.status === 'EMPTY', over: this.isOver(c)
            });
        },

        // E4: a reload never throws away unsaved cells: it saves first and stops when something is still unsaved
        async reload() {
            if (this.saving) { return false; }
            await this.save();
            if (this.dirtyCount() > 0) {
                if (!this.errorMessage) { this.errorMessage = 'توجد تعديلات لم تُحفظ. صحّح الخانات المعلَّمة بالأحمر ثم حاول مرة أخرى.'; }
                return false;
            }
            return this.load();
        },
        async changeGroup() {
            const next = this.group;
            await this.save();
            if (this.dirtyCount() > 0) {
                this.group = this.prevGroup;
                if (!this.errorMessage) { this.errorMessage = 'توجد تعديلات لم تُحفظ. صحّح الخانات المعلَّمة بالأحمر ثم غيّر المجموعة.'; }
                return;
            }
            this.group = next;
            await this.load();
        },
        async toggleBlind() {
            const was = this.blind;
            await this.save();
            if (this.dirtyCount() > 0) {
                if (!this.errorMessage) { this.errorMessage = 'توجد تعديلات لم تُحفظ. صحّح الخانات المعلَّمة بالأحمر ثم بدّل الوضع.'; }
                return;
            }
            this.blind = !was;
            if (!(await this.load())) { this.blind = was; }
        },

        async load() {
            this.loading = true;
            this.errorMessage = '';
            let ok = false;
            try {
                const params = new URLSearchParams();
                if (this.group) { params.set('group', this.group); } // US2
                if (this.blind) { params.set('blind', '1'); }       // E8
                const q = params.toString() ? '?' + params.toString() : '';
                const res = await fetch(`/api/v1/marks/sheets/${this.id}${q}`, { headers: HEADERS, credentials: 'same-origin' });
                const body = await res.json().catch(() => ({}));
                if (!res.ok) { this.errorMessage = this.explain(res.status, body); return false; }
                this.groups = body.data.groups || []; // US2
                this.sheet = body.data.sheet;
                this.sheet.can_approve = !!body.data.can_approve; // the server sends it beside the sheet, the button reads it from the sheet
                this.period = body.data.period;
                this.windowClosesAt = body.data.window_closes_at || null; // US7
                if (!this.tickTimer) { this.tickTimer = setInterval(() => { this.nowTick = Date.now(); }, 30000); } // US7
                this.progress = body.data.progress;
                this.canEnter = !!body.data.can_enter;
                this.canReapprove = !!body.data.can_reapprove; // US5
                this.canReturnLate = !!body.data.can_return_late;
                this.canBlind = !!body.data.can_blind;         // E8
                this.sectionRestricted = !!body.data.section_restricted;
                // cells still holding unsaved typing keep it when the server copy did not change meanwhile
                const kept = {};
                this.cells.filter(c => c.dirty).forEach(c => { kept[c.mark_id] = c; });
                this.cells = body.data.cells.map((c, i) => {
                    const fresh = this.decorate(c, i + 1);
                    const old = kept[fresh.mark_id];
                    if (old && fresh.editable && Number(old.version) === Number(fresh.version)) {
                        fresh.status = old.status; fresh.input = old.input; fresh.dirty = true; fresh.bad = old.bad; fresh.message = old.message;
                    }
                    return fresh;
                });
                this.settleKind();
                this.prevGroup = this.group;
                this.lastDerivedAt = Date.now();
                ok = true;
                this.focusFirstEmptyOnce();
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. تحقق من الشبكة ثم أعد المحاولة.';
            } finally {
                this.loading = false;
            }
            return ok;
        },

        // M-3 BEGIN: opening an editable sheet pulls late enrollments in silently; GET stays read-only, so the client asks for the sync
        async autoSyncRoster() {
            if (this.autoSynced) { return; }
            this.autoSynced = true;
            const editable = this.canEnter && ['draft', 'returned'].includes(this.sheet.status) && !this.sheet.locked && this.period && this.period.open;
            if (!editable || this.syncing || this.saving) { return; }
            this.syncing = true;
            try {
                const res = await fetch(`/api/v1/marks/sheets/${this.id}/sync-roster`, { method: 'POST', headers: HEADERS, credentials: 'same-origin' });
                const body = await res.json().catch(() => ({}));
                if (!res.ok) { this.notice = 'تعذّرت المزامنة التلقائية لقائمة الطلبة؛ يمكنك استخدام زر المزامنة يدوياً.'; return; }
                const d = body.data || {};
                const changed = (d.added || 0) + (d.excluded || 0) + (d.reactivated || 0);
                if (changed > 0) {
                    const parts = [];
                    if (d.added) { parts.push('طلاب جدد أُضيفوا إلى الكشف: ' + d.added); }
                    if (d.excluded) { parts.push('طلاب استُبعدوا: ' + d.excluded); }
                    if (d.reactivated) { parts.push('طلاب أُعيدوا: ' + d.reactivated); }
                    await this.load();
                    this.notice = parts.join('، ') + '.';
                }
            } catch (e) {
                this.notice = 'تعذّرت المزامنة التلقائية لقائمة الطلبة؛ يمكنك استخدام زر المزامنة يدوياً.';
            } finally {
                this.syncing = false;
            }
        },
        // M-3 END

        // US2 BEGIN
        openStudent() {
            if (this.studentJump) { window.location.href = '/marks/by-student/' + encodeURIComponent(this.studentJump); }
        },
        async syncRoster() {
            if (this.syncing || this.saving) { return; }
            this.syncing = true;
            this.errorMessage = '';
            this.notice = '';
            try {
                const res = await fetch(`/api/v1/marks/sheets/${this.id}/sync-roster`, { method: 'POST', headers: HEADERS, credentials: 'same-origin' });
                const body = await res.json().catch(() => ({}));
                if (!res.ok) { this.errorMessage = this.explain(res.status, body); return; }
                const d = body.data || {};
                this.notice = 'المزامنة: أُضيف ' + (d.added || 0) + '، واستُبعد ' + (d.excluded || 0) + '، وأُعيد ' + (d.reactivated || 0) + '.';
                await this.load();
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. تحقق من الشبكة ثم أعد المحاولة.';
            } finally {
                this.syncing = false;
            }
        },
        // US2 END

        // ---- keyboard flow (U1) ----
        gridInputs() { return Array.from(document.querySelectorAll('#marks-grid input[data-grid]:not(:disabled)')); },
        neighbour(el, dir) {
            const list = this.gridInputs();
            const i = list.indexOf(el);
            return i >= 0 ? (list[i + dir] || null) : null;
        },
        moveFocus(ev, dir, cell) {
            const next = this.neighbour(ev.target, dir);
            if (cell && this.applyCode(cell, true)) { cell.dirty = true; this.schedule(); }
            if (next) { this.focusInput(next, false); }
        },
        onPaste(ev, cell) {
            const text = (ev.clipboardData || window.clipboardData).getData('text');
            if (!/[\r\n\t]/.test(text.replace(/\r?\n$/, ''))) { return; } // a single value keeps the browser default
            ev.preventDefault();
            const cells = this.visibleCells();
            const start = cells.findIndex(c => c.mark_id === cell.mark_id);
            if (start < 0) { return; }
            const plan = planPaste(text, cells, start);
            plan.assign.forEach(({ cell: c, entry }) => {
                if (entry.kind === 'status') { c.status = entry.status; c.input = ''; } else { c.status = 'VALUE'; c.input = entry.value; }
                c.dirty = true; c.conflict = false; c.bad = false; c.message = '';
                const r = this.checkCell(c, false);
                if (r.error) { c.bad = true; c.message = r.error; }
            });
            plan.bad.forEach(c => { c.dirty = true; c.bad = true; c.message = 'قيمة غير مقبولة. الدرجة رقم صحيح بلا كسور.'; });
            this.notice = 'لُصقت ' + plan.pasted + ' درجة.' + (plan.locked ? ' تُخطّيت ' + plan.locked + ' خانة مقفلة.' : '') + (plan.bad.length ? ' ' + plan.bad.length + ' قيمة غير مقبولة (الدرجة رقم صحيح بلا كسور).' : '');
            if (plan.assign.length) { this.schedule(); }
        },
        // this page opens inside the dashboard frame: focus() and scrollIntoView() would also scroll the dashboard around it and
        // leave an empty strip below, so the page focuses without scrolling and moves only the grid box and its own window
        focusInput(input, center) {
            input.focus({ preventScroll: true });
            input.select();
            this.reveal(input.closest('tr') || input, center);
        },
        reveal(el, center) {
            if (!el) { return; }
            const wrap = el.closest('.wrap');
            if (wrap) {
                const w = wrap.getBoundingClientRect();
                const r = el.getBoundingClientRect();
                const head = wrap.querySelector('thead');
                const top = w.top + (head ? head.offsetHeight : 0);
                if (center) { wrap.scrollTop += (r.top - w.top) - (wrap.clientHeight - r.height) / 2; }
                else if (r.top < top) { wrap.scrollTop -= top - r.top; }
                else if (r.bottom > w.bottom) { wrap.scrollTop += r.bottom - w.bottom; }
            }
            const r2 = el.getBoundingClientRect();
            const bar = document.getElementById('progress-sticky');
            const covered = bar ? bar.getBoundingClientRect().bottom : 0;
            if (r2.top < covered || r2.bottom > window.innerHeight) { window.scrollBy(0, r2.top - Math.max(covered, window.innerHeight / 3)); }
        },
        focusFirstVisible() {
            const first = this.gridInputs()[0];
            if (first) { this.focusInput(first, false); }
        },
        focusNextEmpty(silent) {
            const rows = this.visibleCells();
            const active = document.activeElement && document.activeElement.closest ? document.activeElement.closest('tr') : null;
            const curId = active && active.id ? Number(active.id.replace('row-', '')) : null;
            const isEmpty = c => c.editable && c.roster_state === 'ACTIVE' && c.status === 'EMPTY' && !c.dirty;
            const at = curId === null ? -1 : rows.findIndex(c => c.mark_id === curId);
            const target = rows.slice(at + 1).find(isEmpty) || rows.find(isEmpty);
            if (!target) { if (!silent) { this.notice = 'لا توجد خانات فارغة.'; } return; }
            this.$nextTick(() => {
                const row = document.getElementById('row-' + target.mark_id);
                const input = row ? row.querySelector('input[data-grid]') : null;
                if (input && !input.disabled) { this.focusInput(input, true); }
            });
        },
        focusFirstEmptyOnce() {
            if (this.firstFocused) { return; }
            this.firstFocused = true;
            if (this.canEnter && !this.sheet.locked) { this.focusNextEmpty(true); }
        },
        goToEnrollment(eid) { // U12
            const c = this.cells.find(x => Number(x.enrollment_id) === Number(eid));
            this.dialog = '';
            if (!c) { this.notice = 'الطالب خارج المجموعة المعروضة. اعرض كل الطلبة ثم ابحث عنه.'; return; }
            this.search = '';
            this.onlyEmpty = false;
            this.onlyOver = false;
            if (this.hasBothTypes()) { this.kind = this.typeOf(c); } // the student may be on the other tab
            this.$nextTick(() => {
                const row = document.getElementById('row-' + c.mark_id);
                if (!row) { return; }
                const input = row.querySelector('input[data-grid]');
                if (input && !input.disabled) { this.focusInput(input, true); } else { this.reveal(row, true); }
            });
        },

        // U3: typed codes set the status; a lone letter ghain waits until the cell is committed because the cheating code starts with it
        applyCode(cell, final) {
            if (cell.status !== 'VALUE' && cell.status !== 'EMPTY') { return false; }
            const v = String(cell.input === null || cell.input === undefined ? '' : cell.input).trim();
            const codes = { 'غش': 'CHEATING', 'ع': 'ABSENT_EXCUSED' };
            if (final) { codes['غ'] = 'ABSENT_UNEXCUSED'; }
            if (!codes[v]) { return false; }
            cell.status = codes[v];
            cell.input = '';
            return true;
        },

        // E2 / U4: one cell checked in the browser the same way the server checks it
        checkCell(cell, final) {
            if (cell.status === 'VALUE' || cell.status === 'EMPTY') {
                const v = this.norm(cell.input);
                if (v === '') {
                    if (final) { cell.status = 'EMPTY'; return { payload: { mark_id: cell.mark_id, status: 'EMPTY', expected_version: cell.version } }; }
                    return {};
                }
                if (!final && String(cell.input).trim() === 'غ') { return {}; }
                if (!/^\d+(\.0*)?$/.test(v)) { return { error: 'الدرجة يجب أن تكون رقماً صحيحاً بلا كسور.' }; }
                if (cell.max_value !== null && cell.max_value !== undefined && Math.round(parseFloat(v) * 100) > Math.round(Number(cell.max_value) * 100)) {
                    return { error: 'الدرجة أكبر من الحد الأعلى (' + Number(cell.max_value) + ').' };
                }
                cell.status = 'VALUE';
                return { payload: { mark_id: cell.mark_id, status: 'VALUE', expected_version: cell.version, value: v } };
            }
            return { payload: { mark_id: cell.mark_id, status: cell.status, expected_version: cell.version } };
        },

        onInput(cell, ev) {
            cell.dirty = true; cell.conflict = false; cell.message = ''; cell.bad = false;
            const next = ev && ev.target ? this.neighbour(ev.target, 1) : null;
            if (this.applyCode(cell, false) && next) { this.$nextTick(() => { this.focusInput(next, false); }); }
            if (cell.status === 'EMPTY' && this.norm(cell.input) !== '') { cell.status = 'VALUE'; }
            const r = this.checkCell(cell, false);
            if (r.error) { cell.bad = true; cell.message = r.error; }
            this.schedule();
        },
        onCommit(cell) {
            if (this.applyCode(cell, true)) { cell.dirty = true; this.schedule(); }
        },
        onStatus(cell) {
            if (cell.status !== 'VALUE') { cell.input = ''; }
            this.onInput(cell, null);
        },
        schedule() {
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.save(), 1500);
        },

        async save() {
            clearTimeout(this.timer);
            if (this.saving) { return; }
            // E2: bad cells stay out of the batch and are flagged at the input; the rest is saved (at most 200 cells)
            const batch = [];
            this.cells.filter(c => c.dirty && c.editable && !c.bad).forEach(c => {
                if (batch.length >= MAX_CELLS) { return; }
                this.applyCode(c, true);
                const r = this.checkCell(c, true);
                if (r.error) { c.bad = true; c.message = r.error; return; }
                batch.push({ cell: c, payload: r.payload, key: this.keyOf(c) });
            });
            if (batch.length === 0) {
                if (this.failedCount() > 0) { this.errorMessage = 'بعض الخانات بها خطأ ولم تُحفظ. صحّحها المعلَّمة بالأحمر.'; }
                return;
            }
            this.saving = true;
            this.errorMessage = '';
            this.notice = '';
            try {
                const res = await fetch(`/api/v1/marks/sheets/${this.id}/marks`, {
                    method: 'POST', headers: HEADERS, credentials: 'same-origin',
                    body: JSON.stringify({ batch_uuid: this.uuid(), cells: batch.map(b => b.payload) })
                });
                const body = await res.json().catch(() => ({}));
                if (res.ok) {
                    const versions = {};
                    body.data.cells.forEach(c => { versions[c.mark_id] = c.version; });
                    batch.forEach(b => {
                        const c = b.cell;
                        c.version = versions[c.mark_id] || c.version;
                        // E3: only a cell that still holds what was sent is clean; a later edit stays unsaved
                        if (this.keyOf(c) === b.key) { c.dirty = false; c.message = ''; c.bad = false; c.over = false; }
                    });
                    this.savedAt = new Date().toLocaleTimeString('ar-LY');
                    this.notice = 'تم حفظ الدرجات.';
                    if (this.failedCount() > 0) { this.errorMessage = 'بعض الخانات بها خطأ ولم تُحفظ. صحّحها المعلَّمة بالأحمر.'; }
                    this.scheduleDerived();
                    if (this.cells.some(c => c.dirty && c.editable && !c.bad)) { this.schedule(); }
                } else if (res.status === 409) {
                    this.applyConflicts(body);
                } else if (res.status === 422 && body.errors && body.errors.cells) {
                    body.errors.cells.forEach(e => {
                        const cell = this.cells.find(c => c.mark_id === e.mark_id);
                        if (cell) { cell.message = e.message; cell.bad = true; }
                    });
                    this.errorMessage = body.message || 'تعذّر الحفظ، راجع الخانات المعلَّمة.';
                    if (this.cells.some(c => c.dirty && c.editable && !c.bad)) { this.schedule(); }
                } else if (res.status === 429) {
                    // E5: too many requests; the edits stay on screen and are saved again after a pause
                    const wait = Math.max(5, parseInt(res.headers.get('Retry-After'), 10) || 10);
                    this.errorMessage = 'الطلبات كثيرة في وقت قصير. ستُعاد محاولة الحفظ تلقائياً بعد ' + wait + ' ثوانٍ.';
                    this.timer = setTimeout(() => this.save(), wait * 1000);
                } else if (res.status === 503) {
                    this.errorMessage = body.message || 'النظام مشغول حالياً. ستُعاد محاولة الحفظ بعد لحظات.';
                    this.timer = setTimeout(() => this.save(), 3000);
                } else {
                    this.errorMessage = this.explain(res.status, body);
                }
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. تعديلاتك ما زالت على الشاشة وسيُعاد الحفظ عند عودة الاتصال.';
                this.timer = setTimeout(() => this.save(), 5000);
            } finally {
                this.saving = false;
            }
        },

        applyConflicts(body) {
            const list = (body.errors && body.errors.conflicts) || [];
            list.forEach(s => {
                const cell = this.cells.find(c => c.mark_id === s.mark_id);
                if (!cell) { return; }
                cell.version = s.server_version;
                cell.status = s.server_status;
                cell.value = s.server_value;
                cell.over = this.isOver(cell);
                cell.input = s.server_value === null || s.server_value === undefined ? '' : String(s.server_value);
                cell.dirty = false;
                cell.conflict = true;
                const who = s.updated_by && s.updated_by.name ? ' (بواسطة ' + s.updated_by.name + ')' : '';
                cell.message = 'عدّلها مستخدم آخر' + who + '. القيمة الحالية ظاهرة الآن، أعد إدخال تعديلك إن لزم.';
            });
            this.errorMessage = 'لم يُحفظ شيء: عُدّلت بعض الخانات من مستخدم آخر. الخانات المعلَّمة بالأحمر حُدّثت بقيمها الحالية.';
        },

        // E5: the derived preview is refetched at most once every 10 seconds, not after every save
        scheduleDerived() {
            if (this.derivedTimer) { return; }
            const wait = Math.max(0, this.lastDerivedAt + 10000 - Date.now());
            this.derivedTimer = setTimeout(() => { this.derivedTimer = null; this.refreshDerived(); }, wait);
        },
        async refreshDerived() {
            this.lastDerivedAt = Date.now();
            try {
                const q = this.group ? '?group=' + encodeURIComponent(this.group) : '';
                const res = await fetch(`/api/v1/marks/sheets/${this.id}${q}`, { headers: HEADERS, credentials: 'same-origin' });
                if (!res.ok) { return; }
                const body = await res.json();
                this.progress = body.data.progress;
                body.data.cells.forEach(fresh => {
                    const cell = this.cells.find(c => c.mark_id === fresh.mark_id);
                    if (cell) { cell.derived = fresh.derived; }
                });
            } catch (e) { /* the derived preview is a convenience; the save already succeeded */ }
        },

        explain(status, body) {
            if (status === 423) { return body.message || 'هذه الوحدة أو هذا الكشف مغلق حالياً.'; }
            if (status === 403) { return 'ليست لديك صلاحية لهذا الإجراء.'; }
            if (status === 404) { return 'الكشف غير موجود أو لا يتبع فرعك.'; }
            if (status === 401) { return 'انتهت الجلسة، سجّل الدخول من جديد.'; }
            if (status === 429) { return 'الطلبات كثيرة في وقت قصير. انتظر لحظات ثم أعد المحاولة.'; }
            return body.message || 'حدث خطأ غير متوقع، أعد المحاولة.';
        },

        // ---- US3: branch final approval ----
        closeDialog() { this.dialog = ''; this.approveError = ''; },

        async askApprove() {
            this.notice = '';
            this.errorMessage = '';
            await this.save(); // unsaved edits are saved first so the approval sees them
            if (this.dirtyCount() > 0) {
                if (!this.errorMessage) { this.errorMessage = 'توجد خانات لم تُحفظ. صحّحها ثم أعد الاعتماد.'; }
                return;
            }
            await this.load();
            this.dialog = 'confirm';
        },

        async approve() {
            this.approving = true;
            this.approveError = '';
            try {
                const res = await fetch(`/api/v1/marks/sheets/${this.id}/approve-branch`, {
                    method: 'POST', headers: HEADERS, credentials: 'same-origin',
                    body: JSON.stringify({ version: this.sheet.version })
                });
                const body = await res.json().catch(() => ({}));
                if (res.ok) {
                    this.dialog = '';
                    this.notice = body.message || 'تم اعتماد الكشف.';
                    await this.load();
                } else if (res.status === 422 && body.code === 'incomplete_sheet') {
                    this.missing = (body.errors && body.errors.missing) || [];
                    this.dialog = 'missing';
                } else if (res.status === 422 && body.code === 'roster_changed') {
                    this.rosterDrift = { added: (body.errors && body.errors.added) || [], left: (body.errors && body.errors.left) || [] };
                    this.dialog = 'roster';
                } else if (res.status === 409) {
                    this.approveError = body.message || 'تغيّر الكشف بعد تحميلك له. حدّث الصفحة ثم أعد المحاولة.';
                    await this.load();
                } else {
                    this.approveError = this.explain(res.status, body);
                }
            } catch (e) {
                this.approveError = 'تعذّر الاتصال بالخادم. لم يُعتمد الكشف، أعد المحاولة.';
            } finally {
                this.approving = false;
            }
        },

        // US5 BEGIN: single-cell unlock request and re-approval
        unlockCurrent() {
            const c = this.unlockCell;
            if (c.status && c.status !== 'VALUE') { return ({ EMPTY: 'فارغة', ABSENT_EXCUSED: 'غائب بعذر', ABSENT_UNEXCUSED: 'غائب بدون عذر', CHEATING: 'غش' })[c.status] || '-'; }
            return c.value === null || c.value === undefined ? '-' : c.value;
        },
        askUnlock(cell) {
            this.notice = '';
            this.errorMessage = '';
            this.unlockCell = cell;
            this.unlockForm = { status: 'VALUE', value: '', reason: '' };
            this.unlockError = '';
            this.dialog = 'unlock';
        },
        async sendUnlock() {
            this.unlockBusy = true;
            this.unlockError = '';
            const payload = { mark_id: this.unlockCell.mark_id, reason: this.unlockForm.reason.trim() };
            if (this.unlockForm.status === 'VALUE') {
                payload.requested_value = String(this.unlockForm.value).trim().replace(',', '.');
            } else {
                payload.requested_status = this.unlockForm.status;
            }
            try {
                const res = await fetch('/api/v1/marks/unlock-requests', { method: 'POST', headers: HEADERS, credentials: 'same-origin', body: JSON.stringify(payload) });
                const body = await res.json().catch(() => ({}));
                if (res.ok) {
                    this.dialog = '';
                    this.notice = body.message || 'أُرسل طلب فك الاعتماد.';
                    await this.load();
                } else {
                    this.unlockError = this.explain(res.status, body);
                }
            } catch (e) {
                this.unlockError = 'تعذّر الاتصال بالخادم. لم يُرسل الطلب، أعد المحاولة.';
            } finally {
                this.unlockBusy = false;
            }
        },
        isConfirmed(id) { return this.confirmedMarks.includes(id); },
        toggleConfirm(id) {
            this.confirmedMarks = this.isConfirmed(id) ? this.confirmedMarks.filter(x => x !== id) : this.confirmedMarks.concat([id]);
        },
        openCells() { return this.cells.filter(c => c.editable && c.unlock && c.unlock.status === 'APPROVED'); },
        askReapprove() {
            this.notice = '';
            this.errorMessage = '';
            this.confirmedMarks = [];
            this.reapproveError = '';
            this.dialog = 'reapprove';
        },
        async returnLate() {
            this.approving = true;
            this.errorMessage = '';
            try {
                const res = await fetch(`/api/v1/marks/central/sheets/${this.id}/return`, {
                    method: 'POST', headers: HEADERS, credentials: 'same-origin',
                    body: JSON.stringify({ version: this.sheet.version, reason: 'قُيّد طلاب بعد الاعتماد. حدّثوا قائمة الطلاب وارصدوا درجات الجدد ثم أعيدوا الاعتماد.' })
                });
                const body = await res.json().catch(() => ({}));
                if (!res.ok) { this.errorMessage = this.explain(res.status, body); return; }
                this.dialog = '';
                this.notice = body.message;
                await this.load();
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. لم يُعَد الكشف، أعد المحاولة.';
            } finally {
                this.approving = false;
            }
        },
        async reapprove() {
            this.approving = true;
            this.reapproveError = '';
            try {
                const res = await fetch(`/api/v1/marks/sheets/${this.id}/reapprove`, {
                    method: 'POST', headers: HEADERS, credentials: 'same-origin',
                    body: JSON.stringify({ version: this.sheet.version, confirm_unchanged_marks: this.confirmedMarks.map(Number) })
                });
                const body = await res.json().catch(() => ({}));
                if (res.ok) {
                    this.dialog = '';
                    this.notice = body.message || 'أُعيد قفل الخانة.';
                    await this.load();
                } else if (res.status === 409) {
                    this.reapproveError = body.message || 'تغيّر الكشف بعد تحميلك له. حدّث الصفحة ثم أعد المحاولة.';
                    await this.load();
                } else {
                    this.reapproveError = this.explain(res.status, body);
                }
            } catch (e) {
                this.reapproveError = 'تعذّر الاتصال بالخادم. لم تُنفَّذ إعادة الاعتماد، أعد المحاولة.';
            } finally {
                this.approving = false;
            }
        },
        // US5 END

        // US8 BEGIN: who changed what and when, from the protected audit ledger (GET /api/v1/marks/audit)
        async openHistory(cell) {
            this.dialog = 'history';
            this.histBusy = true;
            this.histError = '';
            this.histEntries = [];
            this.histTitle = cell ? 'سجل خانة: ' + (this.who(cell) === '-' ? '' : this.who(cell)) : 'سجل الكشف';
            const q = new URLSearchParams({ sheet: this.id });
            if (cell) { q.set('enrollment', cell.enrollment_id); q.set('subject', this.sheet.subject_id); } else { q.set('sheet_only', '1'); } // E13
            const names = {};
            this.cells.forEach(c => { names[c.enrollment_id] = this.who(c) === '-' ? '' : this.who(c); });
            try {
                const res = await fetch('/api/v1/marks/audit?' + q.toString(), { headers: HEADERS, credentials: 'same-origin' });
                const body = await res.json().catch(() => ({}));
                if (!res.ok) { this.histError = this.explain(res.status, body); return; }
                this.histEntries = (body.data.entries || []).map(e => Object.assign({}, e, { student_name: cell ? '' : (names[e.enrollment_id] || '') }));
            } catch (e) {
                this.histError = 'تعذّر الاتصال بالخادم. أعد المحاولة.';
            } finally {
                this.histBusy = false;
            }
        },
        histValue(v) {
            if (v === null || v === undefined) { return ''; }
            const ENTRY = { EMPTY: 'فارغة', VALUE: 'درجة', ABSENT_EXCUSED: 'غائب بعذر', ABSENT_UNEXCUSED: 'غائب بدون عذر', CHEATING: 'غش' };
            if (v.status !== undefined && v.value !== undefined) {
                return v.value !== null ? String(v.value) : (ENTRY[v.status] || '-');
            }
            if (v.status !== undefined) { return STATUSES[v.status] || ''; }
            return '';
        },
        histChange(e) {
            const from = this.histValue(e.old), to = this.histValue(e.new);
            return from !== '' || to !== '' ? 'من: ' + (from || '-') + ' إلى: ' + (to || '-') : '';
        },
        // US8 END

        uuid() {
            if (window.crypto && crypto.randomUUID) { return crypto.randomUUID(); }
            return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, ch => {
                const r = Math.random() * 16 | 0;
                return (ch === 'x' ? r : (r & 0x3 | 0x8)).toString(16);
            });
        }
    };
}
window.addEventListener('beforeunload', function (e) {
    const root = document.querySelector('[x-data^="marksSheetPage"]');
    if (root && root._x_dataStack && root._x_dataStack[0].dirtyCount && root._x_dataStack[0].dirtyCount() > 0) {
        e.preventDefault(); e.returnValue = '';
    }
});
</script>
<script defer src="{{ asset('js/alpine.min.js') }}" onerror="this.onerror=null;this.src='https://cdn.jsdelivr.net/npm/alpinejs@3.14.1/dist/cdn.min.js'"></script>
</body>
</html>
