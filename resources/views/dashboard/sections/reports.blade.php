{{-- 008 T022: التقارير والإحصائيات (للقراءة فقط). Rendered only while the reports_statistics module is open and for holders of a report permission.
     Numbers come from /api/v1/reports/* (the server decides what each user may see); this screen never computes a statistic.
     Logic: resources/views/dashboard/sections/reports_script.blade.php (self-contained Alpine component). --}}
@php
    $rpUser = auth()->user();
    $rpBoot = [
        'central' => (bool) ($rpUser && $rpUser->hasGlobalAccessScope()),
        'canPreliminary' => (bool) ($rpUser && $rpUser->hasPermission('reports.view_preliminary')),
        'canSubmit' => (bool) ($rpUser && ! $rpUser->hasGlobalAccessScope() && $rpUser->hasPermission('reports.stats.periodic.submit')),
        'canSettings' => (bool) ($rpUser && $rpUser->hasPermission('reports.settings.manage')),
        'years' => \App\Models\AcademicYear::query()->orderByDesc('start_date')->get(['id', 'name'])->map(fn ($y) => ['id' => $y->id, 'name' => $y->name])->values(),
        'levels' => \App\Models\StudyYear::query()->orderBy('level_order')->get(['id', 'name'])->map(fn ($l) => ['id' => $l->id, 'name' => $l->name])->values(),
        'subjects' => \App\Models\Subject::query()->orderBy('default_name')->get(['id', 'default_name'])->map(fn ($s) => ['id' => $s->id, 'name' => $s->default_name])->values(),
        'branches' => ($rpUser && $rpUser->hasGlobalAccessScope()) ? \App\Models\Branch::query()->orderBy('name')->get(['id', 'name'])->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->values() : [],
    ];
@endphp
<div x-show="currentSection === 'reports'" x-cloak data-reports-screen="reports" class="se space-y-6"
     x-data="reportsScreen(@js($rpBoot))" x-init="reportsInit()">
    <header class="se-head">
        <div>
            <h2>التقارير والإحصائيات</h2>
            <p>أرقام النجاح والرسوب من النتائج المعتمدة مركزياً فقط. هذه الشاشة للقراءة، ولا تغيّر أي بيانات</p>
        </div>
        <div class="se-head-actions">
            <button type="button" @click="currentSection = 'studies_hub'" class="se-btn">العودة إلى القسم</button>
        </div>
    </header>

@include('partials.page-guide', ['key' => 'dash.reports', 'steps' => [
    'اختر التقرير من القائمة الجانبية، أو اكتب جزءاً من اسمه في «بحث في التقارير».',
    'تظهر الفلاتر التي يستعملها ذلك التقرير فقط: العام الدراسي، ثم الفرع والمستوى والمقرر والدور وغيرها.',
    'اضغط «عرض التقرير»، وتنقّل بين صفحاته من أسفل الجدول.',
    'للحفظ أو الطباعة استعمل «تصدير Excel» أو «تصدير PDF» أو «نسخة للطباعة» حسب المتاح للتقرير.',
    'في «أرقام العام» بالأعلى اختر العام، واضغط «فتح» تحت أي رقم لعرض تقريره.',
], 'tips' => [
    'أرقام النجاح والرسوب من النتائج المعتمدة مركزياً فقط.',
    'تُحفظ اختياراتك لتجدها كما تركتها.',
    'كشوف الأسماء المطبوعة (الناجحون، الراسبون، الأوائل) تجدها أيضاً في «الوثائق والكشوف».',
]])

    {{-- the year at a glance: counts only, each linked to its report or screen --}}
    <section data-reports-overview class="se-panel">
        <div class="se-panel-head">
            <div>
                <h3>أرقام العام</h3>
                <p class="se-sub" x-show="ov.data" x-text="ov.data && ov.data.stage.label"></p>
            </div>
            <label class="se-field"><span>العام الدراسي</span>
                <select x-model="ov.year" @change="ovLoad()" class="se-input">
                    <option value="">العام الحالي</option>
                    <template x-for="y in years" :key="y.id"><option :value="y.id" x-text="y.name"></option></template>
                </select></label>
        </div>
        <p x-show="ov.busy" class="se-muted px-5 py-4">جارٍ التحميل…</p>
        <p x-show="ov.error" x-text="ov.error" class="se-note se-note--bad m-5"></p>
        <p x-show="ov.data && !ov.busy && !ov.error && !ov.data.widgets.length" class="se-muted px-5 py-4">لا توجد أرقام لعرضها الآن</p>
        <div class="rp-stats-clip" x-show="ov.data && ov.data.widgets.length">
            <div class="rp-stats">
                <template x-for="w in (ov.data ? ov.data.widgets : [])" :key="w.key">
                    <div class="rp-stat" :data-overview-widget="w.key">
                        <div class="rp-stat-label" x-text="w.title"></div>
                        <div class="rp-stat-value" x-text="w.value"></div>
                        <template x-for="l in w.lines" :key="l"><div class="se-muted" x-text="l"></div></template>
                        <div class="flex items-center gap-4 pt-2">
                            <button type="button" @click="ovOpen(w.link)" class="se-link">فتح</button>
                            <button type="button" x-show="w.branches && w.branches.length" @click="ov.open[w.key] = !ov.open[w.key]" class="se-link" x-text="ov.open[w.key] ? 'إخفاء الفروع' : 'عرض الفروع'"></button>
                        </div>
                        <table class="w-full mt-2 text-[0.8125rem]" x-show="ov.open[w.key]" x-cloak>
                            <tbody><template x-for="b in (w.branches || [])" :key="b.name"><tr><td class="py-1 border-t" style="border-color: var(--se-line)" x-text="b.name"></td><td class="py-1 border-t text-end se-num" style="border-color: var(--se-line)" x-text="b.text"></td></tr></template></tbody>
                        </table>
                    </div>
                </template>
            </div>
        </div>
    </section>

    <div class="rp-layout">
        {{-- every report the user may run, grouped; the server decides the list --}}
        <nav class="se-panel rp-list" aria-label="قائمة التقارير" data-reports-list>
            <input type="search" x-model.trim="q" placeholder="بحث في التقارير" aria-label="بحث في التقارير" class="se-input w-full">
            <template x-for="g in groups()" :key="g.title">
                <div>
                    <div class="rp-group-title" x-text="g.title"></div>
                    <template x-for="r in g.items" :key="r.code">
                        <button type="button" class="rp-item" :aria-current="code === r.code ? 'true' : 'false'" @click="code = r.code; reportsPick()" x-text="r.title"></button>
                    </template>
                </div>
            </template>
            <p x-show="catalog.length && !groups().length" class="se-muted px-2 pt-4">لا يوجد تقرير بهذا الاسم</p>
        </nav>

        <section class="se-panel rp-view">
            <div class="se-panel-head">
                <div>
                    <h3 x-text="entry() ? entry().title : 'اختر تقريراً'"></h3>
                    <p class="se-sub" x-text="code ? about() : 'القائمة فيها كل التقارير المتاحة لك، مجموعة حسب نوعها'"></p>
                </div>
                {{-- small screens: the side list is hidden, the same choice in one field --}}
                <label class="se-field rp-pick"><span>التقرير</span>
                    <select x-model="code" @change="reportsPick()" class="se-input">
                        <option value="">اختر تقريراً</option>
                        <template x-for="r in catalog" :key="r.code"><option :value="r.code" x-text="r.title"></option></template>
                    </select></label>
            </div>

            <div class="se-panel-body space-y-5" x-show="code">
                <div class="flex flex-wrap gap-3 items-end" data-reports-filters>
                    <label class="se-field" x-show="uses('year')"><span>العام الدراسي</span>
                        <select x-model="f.academic_year_id" class="se-input">
                            <option value="">اختر العام</option>
                            <template x-for="y in years" :key="y.id"><option :value="y.id" x-text="y.name"></option></template>
                        </select></label>
                    <label class="se-field" x-show="uses('range')"><span>من عام</span>
                        <select x-model="f.year_from" class="se-input">
                            <option value="">أقدم عام</option>
                            <template x-for="y in years" :key="y.id"><option :value="y.id" x-text="y.name"></option></template>
                        </select></label>
                    <label class="se-field" x-show="uses('range')"><span>إلى عام</span>
                        <select x-model="f.year_to" class="se-input">
                            <option value="">أحدث عام</option>
                            <template x-for="y in years" :key="y.id"><option :value="y.id" x-text="y.name"></option></template>
                        </select></label>
                    <label class="se-field" x-show="uses('branch') && branches.length"><span>الفرع</span>
                        <select x-model="f.branch_id" class="se-input">
                            <option value="">كل الفروع</option>
                            <template x-for="b in branches" :key="b.id"><option :value="b.id" x-text="b.name"></option></template>
                        </select></label>
                    <label class="se-field" x-show="uses('level')"><span>المستوى</span>
                        <select x-model="f.study_level_id" class="se-input">
                            <option value="">كل المستويات</option>
                            <template x-for="l in levels" :key="l.id"><option :value="l.id" x-text="l.name"></option></template>
                        </select></label>
                    <label class="se-field" x-show="uses('subject')"><span>المقرر</span>
                        <select x-model="f.subject_id" class="se-input">
                            <option value="">كل المقررات</option>
                            <template x-for="s in subjects" :key="s.id"><option :value="s.id" x-text="s.name"></option></template>
                        </select></label>
                    <label class="se-field" x-show="uses('type')"><span>صفة القيد</span>
                        <select x-model="f.enrollment_type" class="se-input">
                            <option value="">الكل</option><option value="REGULAR">نظامي</option><option value="INTISAB">منتسب</option>
                        </select></label>
                    <label class="se-field" x-show="uses('gender')"><span>الجنس</span>
                        <select x-model="f.gender" class="se-input">
                            <option value="ALL">الكل</option><option value="MALE">ذكور</option><option value="FEMALE">إناث</option>
                        </select></label>
                    <label class="se-field" x-show="uses('round')"><span>الدور</span>
                        <select x-model="f.round" class="se-input">
                            <option value="FIRST">الدور الأول</option><option value="SECOND">الدور الثاني</option><option value="SPECIAL">الامتحان الخاص</option><option value="SUPPLEMENTARY">امتحان الملحق</option>
                        </select></label>
                    <label class="se-field" x-show="uses('student')"><span>طالب معيّن (اختياري)</span>
                        <input type="text" x-model.trim="f.student" maxlength="100" placeholder="الرقم الأكاديمي أو جزء من الاسم" class="se-input"></label>
                    <label class="se-check" x-show="uses('prelim') && canPreliminary"><input type="checkbox" x-model="f.include_preliminary" class="rounded"><span>إظهار الأرقام الأولية</span></label>
                    <label class="se-check" x-show="uses('names')"><input type="checkbox" x-model="f.names" class="rounded"><span>عرض الأسماء</span></label>
                    <label class="se-check" x-show="uses('byBranch') && branches.length"><input type="checkbox" x-model="f.byBranch" class="rounded"><span>التفصيل حسب الفرع</span></label>
                    <button type="button" data-reports-action="run" @click="reportsRun(1)" :disabled="busy || !code" class="se-btn se-btn--primary">عرض التقرير</button>
                </div>

                <div x-show="code === 'periodic' && canSubmit" data-reports-periodic-form class="se-well space-y-3">
                    <h4>تسجيل التقرير الدوري لفرعي</h4>
                    <div class="flex flex-wrap gap-3 items-end">
                        <label class="se-field"><span>تاريخ بدء الدراسة الفعلي</span><input type="date" x-model="pf.actual_start_date" class="se-input"></label>
                        <label class="se-check"><input type="checkbox" x-model="pf.partial_held" class="rounded"><span>أُجريت امتحانات جزئية</span></label>
                        <label class="se-check"><input type="checkbox" x-model="pf.semester_held" class="rounded"><span>أُجريت امتحانات فصلية</span></label>
                        <label class="se-field"><span>المتقدمون للامتحان النهائي</span><input type="number" min="0" x-model="pf.final_exam_entrants" class="se-input w-32"></label>
                        <template x-for="l in levels" :key="l.id"><label class="se-field"><span x-text="'عدد فصول ' + l.name"></span><input type="number" min="0" x-model="pf.classes[l.id]" class="se-input w-28"></label></template>
                        <button type="button" @click="savePeriodic()" class="se-btn se-btn--primary">حفظ التقرير</button>
                    </div>
                    <p x-show="periodicMsg" x-text="periodicMsg" class="se-muted"></p>
                </div>

                <p x-show="error" x-text="error" data-reports-error class="se-note se-note--bad"></p>
                <p x-show="busy" class="se-muted">جارٍ التحميل…</p>

                <template x-if="result">
                    <div class="space-y-4" data-reports-result>
                        <div class="flex flex-wrap items-center justify-between gap-3 pt-4 border-t" style="border-color: var(--se-line)">
                            <div class="flex flex-wrap items-center gap-2">
                                <h4 x-text="result.title"></h4>
                                <span x-show="result.meta.data_as_of" class="se-muted" x-text="'آخر تحديث: ' + fmtDate(result.meta.data_as_of)"></span>
                                <span x-show="result.meta.is_partial" class="se-tag se-tag--warn">بيانات جزئية</span>
                                <span x-show="result.meta.includes_preliminary" class="se-tag se-tag--warn">تتضمن أرقاماً أولية غير داخلة في المجاميع الرسمية</span>
                            </div>
                            <div class="flex flex-wrap gap-2" data-reports-export x-show="formats().length > 1">
                                <button type="button" x-show="formats().indexOf('xlsx') !== -1" @click="reportsExport('xlsx')" class="se-btn se-btn--sm">تصدير Excel</button>
                                <button type="button" x-show="formats().indexOf('pdf') !== -1" @click="reportsExport('pdf')" class="se-btn se-btn--sm">تصدير PDF</button>
                                <button type="button" x-show="formats().indexOf('print') !== -1" @click="reportsExport('print')" class="se-btn se-btn--sm">نسخة للطباعة</button>
                            </div>
                        </div>
                        <div x-show="result.meta.approval && result.meta.approval.unapproved_branches > 0" data-reports-approval-banner class="se-note se-note--warn">
                            <span x-text="'نتائج ' + (result.meta.approval ? result.meta.approval.unapproved_branches : 0) + ' فرع/فروع لم تُعتمد مركزياً بعد ولا تدخل في هذه الأرقام: '"></span>
                            <span x-text="result.meta.approval ? result.meta.approval.unapproved_names.join('، ') : ''"></span>
                        </div>
                        <div x-show="result.meta.context" class="se-sub" x-text="contextLine()"></div>

                        <div class="se-table-wrap">
                            <table class="se-table" data-reports-table>
                                <thead>
                                    <tr><template x-for="c in result.columns" :key="c.key"><th x-text="c.label"></th></template><th x-show="hasState()">الحالة</th></tr>
                                </thead>
                                <tbody>
                                    <template x-for="(row, i) in result.rows" :key="i">
                                        <tr :class="row.state === 'PRELIMINARY' ? 'opacity-70' : ''">
                                            <template x-for="c in result.columns" :key="c.key"><td x-text="cell(row, c)"></td></template>
                                            <td x-show="hasState()"><span x-show="row.state === 'PRELIMINARY'" class="se-tag se-tag--warn">أولي</span><span x-show="row.state === 'APPROVED'" class="se-tag se-tag--ok">معتمد</span></td>
                                        </tr>
                                    </template>
                                    <tr x-show="!result.rows.length"><td class="text-center se-muted" style="padding-block: 24px" :colspan="result.columns.length + 1">لا توجد بيانات معتمدة مطابقة للمرشحات</td></tr>
                                </tbody>
                                <tfoot x-show="hasTotals()">
                                    <tr data-reports-totals>
                                        <template x-for="(c, i) in result.columns" :key="c.key"><td x-text="i === 0 ? 'المجموع' : totalCell(c)"></td></template><td x-show="hasState()"></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>

                        <div x-show="result.pagination" class="flex items-center gap-3" data-reports-pager>
                            <button type="button" class="se-btn se-btn--sm" :disabled="!result.pagination || result.pagination.page <= 1" @click="reportsRun(result.pagination.page - 1)">السابق</button>
                            <span class="se-muted se-num" style="direction: rtl" x-text="result.pagination ? ('صفحة ' + result.pagination.page + ' من ' + result.pagination.last_page + ' - ' + result.pagination.total + ' سجل') : ''"></span>
                            <button type="button" class="se-btn se-btn--sm" :disabled="!result.pagination || result.pagination.page >= result.pagination.last_page" @click="reportsRun(result.pagination.page + 1)">التالي</button>
                        </div>

                        {{-- one bar per row, filled from the start of the line; amber marks a figure that is still preliminary --}}
                        <div x-show="chartRows().length" data-reports-chart class="rp-chart">
                            <h4>نسبة النجاح</h4>
                            <template x-for="(r, i) in chartRows()" :key="i">
                                <div class="rp-bar-row">
                                    <span class="truncate" x-text="r.label"></span>
                                    <span class="rp-bar" aria-hidden="true"><span :class="r.preliminary ? 'is-prelim' : ''" :style="'width:' + r.value + '%'"></span></span>
                                    <span class="se-num text-end" x-text="r.value.toFixed(2) + '%'"></span>
                                </div>
                            </template>
                        </div>

                        <ul class="se-muted list-disc ps-5" x-show="result.meta.notes && result.meta.notes.length">
                            <template x-for="(n, i) in (result.meta.notes || [])" :key="i"><li x-text="n"></li></template>
                        </ul>
                    </div>
                </template>
            </div>
        </section>
    </div>

    <details x-show="canSettings" data-reports-settings class="se-panel rp-settings">
        <summary>إعدادات التقارير</summary>
        <div class="se-panel-body space-y-3" style="border-top: 1px solid var(--se-line)">
            <div class="flex flex-wrap gap-3 items-end">
                <label class="se-field"><span>حد الدرجات الشاذة (نقطة مئوية)</span><input type="number" min="1" x-model="settings.outlier_threshold" class="se-input w-28"></label>
                <label class="se-field"><span>سقف صفوف التصدير</span><input type="number" min="1" x-model="settings.export_row_cap" class="se-input w-32"></label>
                <label class="se-field"><span>مهلة التقرير الدوري (يوماً)</span><input type="number" min="1" x-model="settings.periodic_due_days" class="se-input w-28"></label>
                <button type="button" @click="saveSettings()" class="se-btn se-btn--primary">حفظ الإعدادات</button>
            </div>
            <p x-show="settingsMsg" x-text="settingsMsg" class="se-muted"></p>
        </div>
    </details>
</div>
<style>
    [data-reports-screen] .rp-stats-clip { overflow: hidden; border-radius: 0 0 12px 12px; }
    [data-reports-screen] .rp-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); margin: 0 0 -1px; margin-inline-end: -1px; }
    [data-reports-screen] .rp-stat { padding: 16px 20px; border-bottom: 1px solid var(--se-line); border-inline-end: 1px solid var(--se-line); }
    [data-reports-screen] .rp-stat-label { font-size: 13px; font-weight: 500; color: var(--se-ink2); }
    [data-reports-screen] .rp-stat-value { margin: 4px 0; font-size: 28px; font-weight: 500; line-height: 1.2; font-variant-numeric: tabular-nums; }
    [data-reports-screen] .rp-pick { display: none; }
    [data-reports-screen] .rp-layout { display: grid; grid-template-columns: 280px minmax(0, 1fr); gap: 24px; align-items: start; }
    [data-reports-screen] .rp-list { position: sticky; top: 0; max-height: calc(100vh - 140px); overflow-y: auto; padding: 12px; }
    [data-reports-screen] .rp-group-title { margin: 16px 8px 4px; font-size: 12px; font-weight: 500; color: var(--se-ink3); }
    [data-reports-screen] .rp-item { display: block; width: 100%; min-height: 34px; padding: 6px 8px; border: 0; border-inline-start: 2px solid transparent; border-radius: 6px; background: none;
        text-align: start; font-size: 14px; line-height: 1.5; color: var(--se-ink); cursor: pointer; transition: background-color .15s ease; }
    [data-reports-screen] .rp-item:hover { background: var(--se-raised); }
    [data-reports-screen] .rp-item:focus-visible { outline: 2px solid var(--se-accent); outline-offset: -2px; }
    [data-reports-screen] .rp-item[aria-current="true"] { background: var(--se-raised); border-inline-start-color: var(--se-accent); font-weight: 600; }
    [data-reports-screen] .rp-chart { display: grid; gap: 8px; padding-top: 16px; border-top: 1px solid var(--se-line); }
    [data-reports-screen] .rp-bar-row { display: grid; grid-template-columns: minmax(120px, 240px) 1fr 64px; align-items: center; gap: 12px; font-size: 13px; }
    [data-reports-screen] .rp-bar { display: block; height: 8px; border-radius: 4px; background: var(--se-raised); overflow: hidden; }
    [data-reports-screen] .rp-bar > span { display: block; height: 100%; border-radius: 4px; background: var(--se-accent); }
    [data-reports-screen] .rp-bar > span.is-prelim { background: #d97706; }
    [data-reports-screen] .rp-settings > summary { padding: 12px 20px; font-weight: 600; cursor: pointer; }
    @media (max-width: 1023px) {
        [data-reports-screen] .rp-layout { grid-template-columns: 1fr; }
        [data-reports-screen] .rp-list { display: none; }
        [data-reports-screen] .rp-pick { display: flex; }
    }
</style>
@include('dashboard.sections.reports_script')
