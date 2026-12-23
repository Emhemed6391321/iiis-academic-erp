<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>القاعات واللجان</title>
    <style>
        [x-cloak] { display: none !important; }
        * { box-sizing: border-box; }
        body { font-family: var(--app-font-family); background: #f1f5f9; color: #0f172a; margin: 0; line-height: 1.6; }
        .page { max-width: 1100px; margin: 0 auto; padding: 16px; }
        .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; margin-bottom: 12px; }
        h1 { font-size: 20px; margin: 0; }
        h2 { font-size: 16px; margin: 0 0 8px; }
        .card { background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
        .filters { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; }
        .filters label { display: flex; flex-direction: column; font-size: 13px; gap: 2px; }
        .filters label.check { flex-direction: row; align-items: center; gap: 6px; }
        select, input[type=text], input[type=number], input[type=date], input[type=time], input[type=search] { padding: 6px; border: 1px solid #94a3b8; border-radius: 6px; font-size: 14px; background: #fff; font-family: inherit; max-width: 100%; }
        input[type=number] { width: 90px; }
        .msg { padding: 8px 12px; border-radius: 8px; margin-bottom: 10px; font-size: 14px; }
        .msg.err { background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; }
        .msg.info { background: rgb(var(--shade-50, 239 246 255)); border: 1px solid rgb(var(--shade-300, 147 197 253)); color: rgb(var(--shade-900, 30 58 138)); }
        .msg.okm { background: #f0fdf4; border: 1px solid #86efac; color: #166534; }
        .wrap { overflow-x: auto; }
        table { border-collapse: collapse; width: 100%; background: #fff; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: right; font-size: 14px; }
        th { background: #e2e8f0; }
        td.num, th.num { text-align: center; white-space: nowrap; }
        button.btn { padding: 6px 14px; border-radius: 8px; border: 1px solid var(--primary-dark); background: var(--primary-dark); color: #fff; font-size: 14px; cursor: pointer; font-family: inherit; }
        button.btn.sec { background: #fff; color: var(--primary-dark); }
        button.btn:disabled { opacity: .5; cursor: not-allowed; }
        a.link { color: var(--primary-dark); font-size: 13px; }
        .small { font-size: 13px; color: #4b5565; }
        .tabs { display: flex; flex-wrap: wrap; gap: 4px; border-bottom: 1px solid #cbd5e1; margin-bottom: 12px; }
        .tabs button { background: none; border: 0; border-bottom: 2px solid transparent; padding: 8px 14px; font: inherit; font-size: 14px; color: #4b5565; cursor: pointer; }
        .tabs button[aria-selected=true] { border-color: var(--primary-dark); color: #111827; font-weight: 600; }
        .tabs button:focus-visible { outline: 2px solid var(--primary-dark); outline-offset: -2px; }
        dialog { border: 1px solid #cbd5e1; border-radius: 12px; padding: 16px; width: min(760px, 94vw); max-height: 90vh; color: inherit; font-family: inherit; }
        dialog::backdrop { background: rgb(15 23 42 / .4); }
        .foot { display: flex; gap: 8px; margin-top: 14px; }
        td input[type=text] { width: 100%; min-width: 150px; }
    </style>
    @include('partials.service-page')
</head>
<body>
<div class="page" x-data="controlPage()" x-init="restoreState(); load()">
    <div class="bar">
        <h1>القاعات واللجان</h1>
        <div><a href="/" class="link">العودة إلى لوحة التحكم</a></div>
    </div>
    @include('partials.page-guide', ['key' => 'marks.control', 'steps' => [
        'اختر العام والامتحان، وللإدارة العامة اختر الفرع أيضاً.',
        'أضف قاعات الفرع وسعة كل قاعة. تبقى القاعات محفوظة لكل الامتحانات.',
        'حدّد القاعات المستعملة ثم اضغط «توزيع الطلبة».',
        'شكّل لجان المراقبة والتصحيح من «اللجان».',
        'اطبع البطاقات والكشوف والأظرف والمحاضر من «الطباعة».',
    ], 'tips' => [
        'يُوزّع من له رقم جلوس فقط. ولّد الأرقام من شاشة «أرقام الجلوس» قبل التوزيع.',
        'التوزيع لا ينقل طالباً له مكان، ولا يجمع الطلاب والطالبات في قاعة واحدة.',
        'الموقوف والمحروم بالغياب لا يدخلان التوزيع ولا المطبوعات.',
    ]])

    <noscript><div class="msg err">يلزم تفعيل جافاسكربت لاستخدام هذه الشاشة.</div></noscript>

    <div class="card" id="control-filters">
        <div class="filters">
            <label>العام الدراسي
                <select id="filter-year" x-model="year" @change="changed()">
                    @foreach ($years as $y)
                        <option value="{{ $y->id }}">{{ $y->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>الامتحان
                <select id="filter-season" x-model="season" @change="changed()">
                    @foreach ($seasons as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            @if ($isHq)
                <label>الفرع
                    <select id="filter-branch" x-model="branchId" @change="changed()">
                        <option value="">اختر الفرع</option>
                        @foreach ($branches as $branch)
                            <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                        @endforeach
                    </select>
                </label>
            @else
                <div class="small">الفرع: <b>{{ $ownBranch?->name }}</b></div>
            @endif
        </div>
    </div>

    <div class="msg err" role="alert" x-show="errorMessage" x-text="errorMessage" x-cloak></div>
    <div class="msg okm" role="status" x-show="notice" x-text="notice" x-cloak></div>
    <div class="msg info" x-show="loading && !data" x-cloak>جارٍ التحميل...</div>
    <p class="small" x-show="!ready" x-cloak>اختر الفرع لعرض قاعاته ولجانه.</p>

    <template x-if="data">
    <div id="control-body">
        <div class="tabs" role="tablist" aria-label="أقسام الشاشة">
            <template x-for="t in tabs" :key="t[0]">
                <button type="button" role="tab" :id="'tab-' + t[0]" :aria-selected="tab === t[0] ? 'true' : 'false'" @click="tab = t[0]; saveState()" x-text="t[1]"></button>
            </template>
        </div>

        {{-- halls and distribution --}}
        <div x-show="tab === 'halls'" role="tabpanel" aria-labelledby="tab-halls">
            <div class="card">
                <h2>قاعات الفرع</h2>
                <div class="wrap">
                    <table id="control-halls">
                        <thead><tr><th class="num">تُستعمل</th><th>القاعة</th><th class="num">السعة</th><th class="num">الموزعون</th><th>الإجراء</th></tr></thead>
                        <tbody>
                            <template x-for="h in data.halls" :key="h.id">
                                <tr>
                                    <td class="num"><input type="checkbox" :value="h.id" x-model.number="chosen" :disabled="!h.is_active" :aria-label="'استعمال ' + h.name"></td>
                                    <td><span x-text="h.name"></span> <span class="small" x-show="!h.is_active">(موقوفة)</span></td>
                                    <td class="num" x-text="h.capacity"></td>
                                    <td class="num" x-text="h.seated"></td>
                                    <td>
                                        <button type="button" class="btn sec" :disabled="busy" @click="hall = { id: h.id, name: h.name, capacity: h.capacity, is_active: h.is_active }; $nextTick(() => $refs.hallName.focus())">تعديل</button>
                                    </td>
                                </tr>
                            </template>
                            <tr x-show="data.halls.length === 0"><td colspan="5" class="small">لا توجد قاعات. أضف أول قاعة من الأسفل.</td></tr>
                        </tbody>
                    </table>
                </div>
                <form class="filters" style="margin-top:12px" @submit.prevent="saveHall()">
                    <label>اسم القاعة <input type="text" id="hall-name" x-ref="hallName" x-model="hall.name" maxlength="60" required></label>
                    <label>السعة <input type="number" id="hall-capacity" x-model.number="hall.capacity" min="1" max="500" required></label>
                    <label class="check" x-show="hall.id"><input type="checkbox" x-model="hall.is_active"> القاعة مستعملة</label>
                    <button type="submit" class="btn" id="hall-save" :disabled="busy" x-text="hall.id ? 'حفظ التعديل' : 'إضافة القاعة'"></button>
                    <button type="button" class="btn sec" x-show="hall.id" @click="hall = blankHall()">رجوع</button>
                </form>
            </div>

            <div class="card">
                <h2>توزيع الطلبة</h2>
                <div class="wrap">
                    <table id="control-levels">
                        <thead><tr><th>المرحلة</th><th class="num">الطلبة</th><th class="num">بلا رقم جلوس</th><th class="num">لهم مكان</th><th class="num">ينتظرون</th></tr></thead>
                        <tbody>
                            <template x-for="l in data.levels" :key="l.level_id">
                                <tr>
                                    <td x-text="l.level_name"></td><td class="num" x-text="l.total"></td><td class="num" x-text="l.without_number"></td>
                                    <td class="num" x-text="l.seated"></td><td class="num" x-text="l.total - l.seated"></td>
                                </tr>
                            </template>
                            <tr x-show="data.levels.length === 0"><td colspan="5" class="small">لا يوجد طلبة لهذا الامتحان في الفرع.</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="filters" style="margin-top:12px">
                    <label>المرحلة
                        <select id="run-level" x-model="run.level">
                            <option value="">كل المراحل</option>
                            <template x-for="l in data.levels" :key="l.level_id"><option :value="l.level_id" x-text="l.level_name"></option></template>
                        </select>
                    </label>
                    <label x-show="data.mixed">الطلبة
                        <select id="run-gender" x-model="run.gender">
                            <option value="">الجميع</option><option value="MALE">الطلاب</option><option value="FEMALE">الطالبات</option>
                        </select>
                    </label>
                    <button type="button" class="btn" id="run-distribute" :disabled="busy || chosen.length === 0" @click="distribute()">توزيع الطلبة</button>
                    <button type="button" class="btn sec" id="run-clear" :disabled="busy || !data.levels.some(l => l.seated)" @click="$refs.clear.showModal()">إلغاء التوزيع</button>
                </div>
                <div class="small" style="margin-top:6px">يُملأ كل مكان بترتيب المرحلة ثم رقم الجلوس، في القاعات المحددة أعلاه.</div>
            </div>
        </div>

        {{-- students --}}
        <div x-show="tab === 'students'" role="tabpanel" aria-labelledby="tab-students" class="card">
            <div class="filters" style="margin-bottom:10px">
                <label>القاعة
                    <select id="students-hall" x-model="hallFilter">
                        <option value="">كل الطلبة</option><option value="none">بلا قاعة</option>
                        <template x-for="h in data.halls" :key="h.id"><option :value="h.id" x-text="h.name"></option></template>
                    </select>
                </label>
                <label>بحث بالاسم أو رقم الجلوس <input type="search" id="students-search" x-model="search"></label>
                <div class="small" x-text="'العدد: ' + visibleStudents.length"></div>
            </div>
            <div class="wrap">
                <table id="control-students">
                    <thead><tr><th>رقم الجلوس</th><th>اسم الطالب</th><th>المرحلة</th><th class="num">المكان</th><th>القاعة</th></tr></thead>
                    <tbody>
                        <template x-for="s in visibleStudents.slice(0, shown)" :key="s.enrollment_id">
                            <tr>
                                <td x-text="s.seat_number || 'لا يوجد'"></td><td x-text="s.name"></td><td x-text="s.level_name"></td><td class="num" x-text="s.place || ''"></td>
                                <td>
                                    <select :disabled="busy || !s.seat_number" :aria-label="'قاعة ' + s.name" @change="move(s, $event.target)">
                                        <option value="" :selected="!s.hall_id">بلا قاعة</option>
                                        <template x-for="h in data.halls.filter(h => h.is_active || h.id === s.hall_id)" :key="h.id"><option :value="h.id" :selected="h.id === s.hall_id" x-text="h.name"></option></template>
                                    </select>
                                </td>
                            </tr>
                        </template>
                        <tr x-show="visibleStudents.length === 0"><td colspan="5" class="small">لا يوجد طلبة بهذه الاختيارات.</td></tr>
                    </tbody>
                </table>
            </div>
            <button type="button" class="btn sec" style="margin-top:10px" x-show="visibleStudents.length > shown" @click="shown += 50">عرض المزيد</button>
        </div>

        {{-- committees --}}
        <div x-show="tab === 'committees'" role="tabpanel" aria-labelledby="tab-committees" class="card">
            <div class="filters" style="margin-bottom:10px">
                <button type="button" class="btn" id="add-invigilation" @click="openCommittee('INVIGILATION')">إضافة لجنة مراقبة</button>
                <button type="button" class="btn sec" id="add-grading" @click="openCommittee('GRADING')">إضافة لجنة تصحيح</button>
            </div>
            <div class="wrap">
                <table id="control-committees">
                    <thead><tr><th>اللجنة</th><th>النوع</th><th>الرئيس</th><th class="num">الأعضاء</th><th>المقرر</th><th>الإجراء</th></tr></thead>
                    <tbody>
                        <template x-for="c in data.committees" :key="c.id">
                            <tr>
                                <td><span x-text="c.name"></span> <span class="small" x-show="!c.is_active">(ملغاة)</span></td>
                                <td x-text="kinds[c.kind]"></td>
                                <td x-text="(c.members.find(m => m.role === 'HEAD') || {}).name"></td>
                                <td class="num" x-text="c.members.length"></td>
                                <td x-text="c.kind === 'GRADING' ? subjectName(c.subject_id) : ''"></td>
                                <td><button type="button" class="btn sec" @click="openCommittee(c.kind, c)">تعديل</button></td>
                            </tr>
                        </template>
                        <tr x-show="data.committees.length === 0"><td colspan="6" class="small">لم تُشكّل لجان لهذا الامتحان.</td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        {{-- printing --}}
        <div x-show="tab === 'print'" role="tabpanel" aria-labelledby="tab-print" class="card">
            <form class="filters" @submit.prevent="printDoc()">
                <label>المطبوع
                    <select id="print-doc" x-model="print.doc">
                        @foreach ($docs as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label x-show="!['committees', 'minutes_handover'].includes(print.doc)">القاعة
                    <select id="print-hall" x-model="print.hall_id">
                        <option value="">كل القاعات</option>
                        <template x-for="h in data.halls" :key="h.id"><option :value="h.id" x-text="h.name"></option></template>
                    </select>
                </label>
                <label x-show="perSubject || print.doc === 'cards'">المرحلة
                    <select id="print-level" x-model="print.level_id" @change="print.subject_id = ''">
                        <option value="">كل المراحل</option>
                        <template x-for="l in data.levels" :key="l.level_id"><option :value="l.level_id" x-text="l.level_name"></option></template>
                    </select>
                </label>
                <label x-show="perSubject">المقرر
                    <select id="print-subject" x-model="print.subject_id">
                        <option value="">كل المقررات</option>
                        <template x-for="s in data.subjects.filter(s => !print.level_id || String(s.level_id) === String(print.level_id))" :key="s.id"><option :value="s.id" x-text="s.name + ' - ' + s.level_name"></option></template>
                    </select>
                </label>
                <label x-show="perSubject && print.subject_id">تاريخ الامتحان <input type="date" id="print-date" x-model="print.date"></label>
                <label x-show="perSubject && print.subject_id">وقته <input type="time" id="print-time" x-model="print.time"></label>
                <button type="submit" class="btn" id="print-go" :disabled="busy" x-text="busy ? 'جارٍ التجهيز...' : 'فتح للطباعة'"></button>
            </form>
            <p class="small" x-show="print.doc === 'cards'">ثماني بطاقات في الورقة. يفتح رمز البطاقة بكاميرا الهاتف صفحة تُظهر اسم الطالب وقاعته، دون تسجيل دخول.</p>
            <p class="small" x-show="perSubject">إذا طبعت كل المقررات معاً يبقى التاريخ والوقت فارغين ليُكتبا باليد.</p>
        </div>

        <dialog x-ref="clear" aria-labelledby="clear-title">
            <h2 id="clear-title">إلغاء التوزيع</h2>
            <p x-text="'يخرج من القاعات طلبة: ' + (run.level ? levelName(run.level) : 'كل المراحل') + '. البطاقات والكشوف المطبوعة لهم لا تبقى صالحة.'"></p>
            <div class="foot">
                <button type="button" class="btn" id="clear-confirm" :disabled="busy" @click="$refs.clear.close(); clearRun()">إلغاء التوزيع</button>
                <button type="button" class="btn sec" @click="$refs.clear.close()">رجوع</button>
            </div>
        </dialog>

        <dialog x-ref="committee" aria-labelledby="committee-title">
            <form @submit.prevent="saveCommittee()">
                <h2 id="committee-title" x-text="kinds[committee.kind]"></h2>
                <div class="msg err" role="alert" x-show="errorMessage" x-text="errorMessage"></div>
                <div class="filters">
                    <label>اسم اللجنة <input type="text" id="committee-name" x-model="committee.name" maxlength="80" required></label>
                    <label x-show="committee.kind === 'GRADING'">المقرر
                        <select id="committee-subject" x-model="committee.subject_id">
                            <option value="">كل المقررات</option>
                            <template x-for="s in data.subjects" :key="s.id"><option :value="s.id" :selected="String(s.id) === String(committee.subject_id)" x-text="s.name + ' - ' + s.level_name"></option></template>
                        </select>
                    </label>
                    <label class="check" x-show="committee.id"><input type="checkbox" x-model="committee.is_active"> اللجنة قائمة</label>
                </div>
                <div class="wrap" style="margin-top:12px">
                    <table>
                        <thead><tr><th>الاسم</th><th>الصفة</th><th x-show="committee.kind === 'INVIGILATION'">القاعة</th><th></th></tr></thead>
                        <tbody>
                            <template x-for="(m, i) in committee.members" :key="m.key">
                                <tr>
                                    <td><input type="text" x-model="m.name" maxlength="150" required :aria-label="'اسم العضو ' + (i + 1)"></td>
                                    <td><select x-model="m.role" :aria-label="'صفة العضو ' + (i + 1)">
                                        <template x-for="r in roles[committee.kind]" :key="r[0]"><option :value="r[0]" :selected="r[0] === m.role" x-text="r[1]"></option></template>
                                    </select></td>
                                    <td x-show="committee.kind === 'INVIGILATION'"><select x-model="m.hall_id" :aria-label="'قاعة العضو ' + (i + 1)">
                                        <option value="">بلا قاعة</option>
                                        <template x-for="h in data.halls" :key="h.id"><option :value="h.id" :selected="String(h.id) === String(m.hall_id)" x-text="h.name"></option></template>
                                    </select></td>
                                    <td><button type="button" class="btn sec" @click="committee.members.splice(i, 1)" :aria-label="'حذف السطر ' + (i + 1)">حذف</button></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
                <div class="foot">
                    <button type="submit" class="btn" id="committee-save" :disabled="busy">حفظ اللجنة</button>
                    <button type="button" class="btn sec" id="committee-add" @click="addMember()">إضافة عضو</button>
                    <button type="button" class="btn sec" @click="$refs.committee.close(); errorMessage = ''">رجوع</button>
                </div>
            </form>
        </dialog>
    </div>
    </template>
</div>

<script>
function controlPage() {
    const HEADERS = { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
    const IS_HQ = @json($isHq);
    const BASE = '/api/v1/marks/control';
    let memberKey = 0;

    return {
        year: @json($currentYearId ? (string) $currentYearId : ''),
        season: 'FIRST_TERM', branchId: '', tab: 'halls',
        tabs: [['halls', 'القاعات والتوزيع'], ['students', 'الطلبة'], ['committees', 'اللجان'], ['print', 'الطباعة']],
        kinds: @js(\App\Services\Marks\ExamControlService::KINDS),
        roles: @js(array_map(fn ($r) => array_map(null, array_keys($r), array_values($r)), \App\Services\Marks\ExamControlService::ROLES)),
        data: null, loading: false, busy: false, errorMessage: '', notice: '',
        chosen: [], hall: { id: null, name: '', capacity: 30, is_active: true }, run: { level: '', gender: '' },
        hallFilter: '', search: '', shown: 50,
        committee: { kind: 'INVIGILATION', members: [] },
        print: { doc: 'cards', hall_id: '', level_id: '', subject_id: '', date: '', time: '' },

        get ready() { return this.year && (!IS_HQ || this.branchId); },
        get perSubject() { return !['cards', 'hall_list', 'committees'].includes(this.print.doc); },
        get visibleStudents() {
            const q = this.search.trim();
            return this.data.students.filter(s => (!this.hallFilter || (this.hallFilter === 'none' ? !s.hall_id : String(s.hall_id) === this.hallFilter))
                && (!q || s.name.includes(q) || String(s.seat_number || '').includes(q)));
        },

        blankHall() { return { id: null, name: '', capacity: 30, is_active: true }; },
        levelName(id) { return (this.data.levels.find(l => String(l.level_id) === String(id)) || {}).level_name; },
        subjectName(id) { const s = this.data.subjects.find(x => x.id === id); return id ? (s ? s.name + ' - ' + s.level_name : '') : 'كل المقررات'; },

        restoreState() {
            const f = PageState.restore('marks.control', { year: this.year, season: this.season, branch: '', tab: this.tab });
            this.year = f.year; this.branchId = f.branch; this.season = f.season; this.tab = f.tab;
        },
        saveState() { PageState.save('marks.control', { year: this.year, season: this.season, branch: this.branchId, tab: this.tab }); },
        changed() {
            this.saveState(); this.data = null; this.notice = ''; this.hall = this.blankHall(); this.hallFilter = ''; this.run = { level: '', gender: '' };
            this.print = { doc: this.print.doc, hall_id: '', level_id: '', subject_id: '', date: '', time: '' };
            this.load();
        },

        scope() {
            const p = { year: Number(this.year), season: this.season };
            if (IS_HQ) { p.branch_id = Number(this.branchId); }
            return p;
        },
        explain(status, body) {
            if (status === 403) { return 'ليست لديك صلاحية على هذه العملية.'; }
            if (status === 404) { return 'السجل غير موجود. حدّث الصفحة.'; }
            const first = body.errors ? Object.values(body.errors)[0] : null;
            return (first && first[0]) || body.message || 'تعذّر تنفيذ العملية.';
        },

        async load() {
            if (!this.ready) { return; }
            const asked = JSON.stringify(this.scope());
            this.loading = true; this.errorMessage = '';
            try {
                const res = await fetch(BASE + '?' + new URLSearchParams(this.scope()), { headers: HEADERS, credentials: 'same-origin' });
                const body = await res.json().catch(() => ({}));
                if (asked !== JSON.stringify(this.scope())) { return; } // the filters changed while this was on its way
                if (!res.ok) { this.errorMessage = this.explain(res.status, body); return; }
                const first = this.data === null;
                this.data = body.data;
                if (first) { this.chosen = this.data.halls.filter(h => h.is_active).map(h => h.id); }
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. أعد المحاولة.';
            } finally {
                this.loading = false;
            }
        },

        async act(method, path, payload) {
            this.busy = true; this.errorMessage = ''; this.notice = '';
            try {
                const res = await fetch(BASE + path, { method, headers: HEADERS, credentials: 'same-origin', body: JSON.stringify({ ...this.scope(), ...payload }) });
                const body = await res.json().catch(() => ({}));
                if (!res.ok) { this.errorMessage = this.explain(res.status, body); return null; }
                await this.load();
                this.notice = body.message;
                return body.data || true;
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. لم تُنفَّذ العملية.';
                return null;
            } finally {
                this.busy = false;
            }
        },

        async saveHall() {
            const { id, ...fields } = this.hall;
            const saved = await this.act(id ? 'PUT' : 'POST', '/halls' + (id ? '/' + id : ''), fields);
            if (!saved) { return; }
            if (!id) { this.chosen.push(saved.id); } else if (!fields.is_active) { this.chosen = this.chosen.filter(x => x !== id); }
            this.hall = this.blankHall();
        },
        distribute() { return this.act('POST', '/distribute', { halls: this.chosen, level: this.run.level || null, gender: this.run.gender || null }); },
        clearRun() { return this.act('POST', '/clear', { level: this.run.level || null }); },
        async move(student, select) {
            const done = await this.act('PUT', '/seat', { enrollment_id: student.enrollment_id, hall_id: select.value ? Number(select.value) : null });
            if (!done) { select.value = student.hall_id || ''; } // refused: show the saved hall again
        },

        addMember(role) { this.committee.members.push({ key: ++memberKey, name: '', role: role || this.roles[this.committee.kind][this.committee.kind === 'GRADING' ? 1 : 2][0], hall_id: '' }); },
        openCommittee(kind, saved) {
            this.errorMessage = ''; this.notice = '';
            this.committee = saved
                ? { id: saved.id, kind, name: saved.name, subject_id: saved.subject_id || '', is_active: saved.is_active, members: saved.members.map(m => ({ ...m, key: ++memberKey, hall_id: m.hall_id || '' })) }
                : { id: null, kind, name: '', subject_id: '', is_active: true, members: [] };
            if (!saved) { this.addMember('HEAD'); this.addMember(); this.addMember(); }
            this.$refs.committee.showModal();
        },
        async saveCommittee() {
            const c = this.committee;
            const done = await this.act(c.id ? 'PUT' : 'POST', '/committees' + (c.id ? '/' + c.id : ''), {
                kind: c.kind, name: c.name, is_active: c.is_active, subject_id: c.subject_id || null,
                members: c.members.map(m => ({ name: m.name, role: m.role, hall_id: m.hall_id || null })),
            });
            if (done) { this.$refs.committee.close(); }
        },

        async printDoc() {
            const q = new URLSearchParams({ ...this.scope(), doc: this.print.doc });
            const fields = { hall_id: !['committees', 'minutes_handover'].includes(this.print.doc), level_id: this.perSubject || this.print.doc === 'cards',
                subject_id: this.perSubject, date: this.perSubject && this.print.subject_id, time: this.perSubject && this.print.subject_id };
            Object.keys(fields).forEach(k => { if (fields[k] && this.print[k]) { q.set(k, this.print[k]); } });
            const w = window.open('', '_blank'); // opened on the click itself, or the browser blocks it
            this.busy = true; this.errorMessage = ''; this.notice = '';
            try {
                const res = await fetch(BASE + '/print?' + q, { headers: { 'Accept': 'text/html,application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
                if (!res.ok) {
                    if (w) { w.close(); }
                    this.errorMessage = this.explain(res.status, await res.json().catch(() => ({})));
                    return;
                }
                const url = URL.createObjectURL(new Blob([await res.text()], { type: 'text/html;charset=UTF-8' }));
                if (w) { w.location = url; } else { window.open(url, '_blank'); }
            } catch (e) {
                if (w) { w.close(); }
                this.errorMessage = 'تعذّر الاتصال بالخادم. أعد المحاولة.';
            } finally {
                this.busy = false;
            }
        },
    };
}
</script>
<script defer src="{{ asset('js/alpine.min.js') }}" onerror="this.onerror=null;this.src='https://cdn.jsdelivr.net/npm/alpinejs@3.14.1/dist/cdn.min.js'"></script>
</body>
</html>
