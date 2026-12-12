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
<div x-show="currentSection === 'reports'" x-cloak data-reports-screen="reports" class="space-y-6"
     x-data="reportsScreen(@js($rpBoot))" x-init="reportsInit()">
    <div data-reports-overview class="p-6 md:p-8 rounded-[20px] border space-y-4" :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h3 class="text-lg font-black" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">نظرة عامة</h3>
                <p class="text-xs font-bold text-slate-500 dark:text-slate-400 mt-0.5" x-show="ov.data" x-text="ov.data && ov.data.stage.label"></p>
            </div>
            <label class="text-xs font-bold space-y-1"><span>العام الدراسي</span>
                <select x-model="ov.year" @change="ovLoad()" class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">العام الحالي</option>
                    <template x-for="y in years" :key="y.id"><option :value="y.id" x-text="y.name"></option></template>
                </select></label>
        </div>
        <p x-show="ov.busy" class="text-xs font-bold text-slate-500">جارٍ التحميل...</p>
        <p x-show="ov.error" x-text="ov.error" class="text-xs font-bold text-red-600"></p>
        <p x-show="ov.data && !ov.busy && !ov.error && !ov.data.widgets.length" class="text-xs font-bold text-slate-500">لا توجد أرقام لعرضها الآن.</p>
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3" x-show="ov.data">
            <template x-for="w in (ov.data ? ov.data.widgets : [])" :key="w.key">
                <div class="p-4 rounded-xl border space-y-2" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-slate-50 border-slate-200'" :data-overview-widget="w.key">
                    <div class="text-xs font-bold text-slate-500 dark:text-slate-400" x-text="w.title"></div>
                    <div class="text-2xl font-black" :class="darkMode ? 'text-slate-100' : 'text-slate-900'" x-text="w.value"></div>
                    <template x-for="l in w.lines" :key="l"><div class="text-xs font-medium text-slate-600 dark:text-slate-300" x-text="l"></div></template>
                    <div class="flex items-center justify-between gap-2 pt-1">
                        <button type="button" @click="ovOpen(w.link)" class="text-xs font-black text-[#14268d] dark:text-blue-300">فتح</button>
                        <button type="button" x-show="w.branches && w.branches.length" @click="ov.open[w.key] = !ov.open[w.key]" class="text-xs font-bold text-slate-500" x-text="ov.open[w.key] ? 'إخفاء الفروع' : 'عرض الفروع'"></button>
                    </div>
                    <table class="w-full text-xs" x-show="ov.open[w.key]" x-cloak>
                        <tbody><template x-for="b in (w.branches || [])" :key="b.name"><tr class="border-t" :class="darkMode ? 'border-slate-800' : 'border-slate-200'"><td class="py-1 font-bold" x-text="b.name"></td><td class="py-1 text-left" x-text="b.text"></td></tr></template></tbody>
                    </table>
                </div>
            </template>
        </div>
    </div>

    <div class="p-6 md:p-8 rounded-[20px] border space-y-5" :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="pb-5 border-b" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <span class="px-2.5 py-0.5 rounded-[6px] text-[10px] font-black bg-[#14268d]/10 text-[#14268d] dark:bg-blue-950/60 dark:text-blue-300 border border-blue-200 dark:border-blue-800">التقارير والإحصائيات</span>
            <h3 class="text-xl md:text-2xl font-black tracking-tight mt-1" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">التقارير والإحصائيات</h3>
            <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">أرقام النجاح والرسوب من النتائج المعتمدة مركزياً فقط. هذه الشاشة للقراءة، ولا تغيّر أي بيانات.</p>
        </div>

@include('partials.page-guide', ['key' => 'dash.reports', 'steps' => [
    'اختر التقرير من قائمة «التقرير»؛ تظهر بعدها الفلاتر التي يستعملها ذلك التقرير فقط.',
    'اختر العام الدراسي، ثم الفرع والمستوى والمقرر والدور وغيرها إن ظهرت.',
    'اضغط «عرض التقرير»، وتنقّل بين صفحاته من أسفل الجدول.',
    'للحفظ أو الطباعة استعمل «تصدير Excel» أو «تصدير PDF» أو «نسخة للطباعة» حسب المتاح للتقرير.',
    'في «نظرة عامة» بالأعلى اختر العام، واضغط «فتح» على أي بطاقة لعرض تقريرها.',
], 'tips' => [
    'أرقام النجاح والرسوب من النتائج المعتمدة مركزياً فقط.',
    'تُحفظ اختياراتك لتجدها كما تركتها.',
]])

        <div class="flex flex-wrap gap-2.5 items-end" data-reports-filters>
            <label class="text-xs font-bold space-y-1"><span>التقرير</span>
                <select x-model="code" @change="reportsPick()" class="px-3 py-2 rounded-lg border text-xs font-bold min-w-[14rem]" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">اختر تقريراً</option>
                    <template x-for="r in catalog" :key="r.code"><option :value="r.code" x-text="r.title"></option></template>
                </select></label>
            <label class="text-xs font-bold space-y-1" x-show="uses('year')"><span>العام الدراسي</span>
                <select x-model="f.academic_year_id" class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">اختر العام</option>
                    <template x-for="y in years" :key="y.id"><option :value="y.id" x-text="y.name"></option></template>
                </select></label>
            <label class="text-xs font-bold space-y-1" x-show="uses('range')"><span>من عام</span>
                <select x-model="f.year_from" class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">أقدم عام</option>
                    <template x-for="y in years" :key="y.id"><option :value="y.id" x-text="y.name"></option></template>
                </select></label>
            <label class="text-xs font-bold space-y-1" x-show="uses('range')"><span>إلى عام</span>
                <select x-model="f.year_to" class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">أحدث عام</option>
                    <template x-for="y in years" :key="y.id"><option :value="y.id" x-text="y.name"></option></template>
                </select></label>
            <label class="text-xs font-bold space-y-1" x-show="uses('branch') && branches.length"><span>الفرع</span>
                <select x-model="f.branch_id" class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">كل الفروع</option>
                    <template x-for="b in branches" :key="b.id"><option :value="b.id" x-text="b.name"></option></template>
                </select></label>
            <label class="text-xs font-bold space-y-1" x-show="uses('level')"><span>المستوى</span>
                <select x-model="f.study_level_id" class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">كل المستويات</option>
                    <template x-for="l in levels" :key="l.id"><option :value="l.id" x-text="l.name"></option></template>
                </select></label>
            <label class="text-xs font-bold space-y-1" x-show="uses('subject')"><span>المقرر</span>
                <select x-model="f.subject_id" class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">كل المقررات</option>
                    <template x-for="s in subjects" :key="s.id"><option :value="s.id" x-text="s.name"></option></template>
                </select></label>
            <label class="text-xs font-bold space-y-1" x-show="uses('type')"><span>صفة القيد</span>
                <select x-model="f.enrollment_type" class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">الكل</option><option value="REGULAR">نظامي</option><option value="INTISAB">منتسب</option>
                </select></label>
            <label class="text-xs font-bold space-y-1" x-show="uses('gender')"><span>الجنس</span>
                <select x-model="f.gender" class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="ALL">الكل</option><option value="MALE">ذكور</option><option value="FEMALE">إناث</option>
                </select></label>
            <label class="text-xs font-bold space-y-1" x-show="uses('round')"><span>الدور</span>
                <select x-model="f.round" class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="FIRST">الدور الأول</option><option value="SECOND">الدور الثاني</option><option value="SPECIAL">الامتحان الخاص</option><option value="SUPPLEMENTARY">امتحان الملحق</option>
                </select></label>
            <label class="text-xs font-bold space-y-1" x-show="uses('student')"><span>طالب معيّن (اختياري)</span>
                <input type="text" x-model.trim="f.student" maxlength="100" placeholder="الرقم الأكاديمي أو جزء من الاسم" class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <label class="flex items-center gap-2 text-xs font-bold pb-2" x-show="uses('prelim') && canPreliminary"><input type="checkbox" x-model="f.include_preliminary" class="rounded"><span>إظهار الأرقام الأولية</span></label>
            <label class="flex items-center gap-2 text-xs font-bold pb-2" x-show="uses('names')"><input type="checkbox" x-model="f.names" class="rounded"><span>عرض الأسماء</span></label>
            <label class="flex items-center gap-2 text-xs font-bold pb-2" x-show="uses('byBranch') && branches.length"><input type="checkbox" x-model="f.byBranch" class="rounded"><span>التفصيل حسب الفرع</span></label>
            <button type="button" data-reports-action="run" @click="reportsRun(1)" :disabled="busy || !code" class="px-4 py-2 rounded-xl bg-[#14268d] text-white text-xs font-bold disabled:opacity-50">عرض التقرير</button>
        </div>

        <div x-show="code === 'periodic' && canSubmit" data-reports-periodic-form class="p-4 rounded-xl border space-y-2 text-xs font-bold">
            <h5 class="font-black">تسجيل التقرير الدوري لفرعي</h5>
            <div class="flex flex-wrap gap-3 items-end">
                <label class="space-y-1"><span>تاريخ بدء الدراسة الفعلي</span><input type="date" x-model="pf.actual_start_date" class="px-3 py-2 rounded-lg border"></label>
                <label class="flex items-center gap-2"><input type="checkbox" x-model="pf.partial_held"><span>أُجريت امتحانات جزئية</span></label>
                <label class="flex items-center gap-2"><input type="checkbox" x-model="pf.semester_held"><span>أُجريت امتحانات فصلية</span></label>
                <label class="space-y-1"><span>المتقدمون للامتحان النهائي</span><input type="number" min="0" x-model="pf.final_exam_entrants" class="px-3 py-2 rounded-lg border w-32"></label>
                <template x-for="l in levels" :key="l.id"><label class="space-y-1"><span x-text="'عدد فصول ' + l.name"></span><input type="number" min="0" x-model="pf.classes[l.id]" class="px-3 py-2 rounded-lg border w-28"></label></template>
                <button type="button" @click="savePeriodic()" class="px-4 py-2 rounded-xl bg-[#14268d] text-white">حفظ التقرير</button>
            </div>
            <p x-show="periodicMsg" x-text="periodicMsg"></p>
        </div>
        <div x-show="canSettings" data-reports-settings class="p-4 rounded-xl border space-y-2 text-xs font-bold">
            <h5 class="font-black">إعدادات التقارير</h5>
            <div class="flex flex-wrap gap-3 items-end">
                <label class="space-y-1"><span>حد الدرجات الشاذة (نقطة مئوية)</span><input type="number" min="1" x-model="settings.outlier_threshold" class="px-3 py-2 rounded-lg border w-28"></label>
                <label class="space-y-1"><span>سقف صفوف التصدير</span><input type="number" min="1" x-model="settings.export_row_cap" class="px-3 py-2 rounded-lg border w-32"></label>
                <label class="space-y-1"><span>مهلة التقرير الدوري (يوماً)</span><input type="number" min="1" x-model="settings.periodic_due_days" class="px-3 py-2 rounded-lg border w-28"></label>
                <button type="button" @click="saveSettings()" class="px-4 py-2 rounded-xl bg-[#14268d] text-white">حفظ الإعدادات</button>
            </div>
            <p x-show="settingsMsg" x-text="settingsMsg"></p>
        </div>
        <p x-show="error" x-text="error" data-reports-error class="text-xs font-bold text-rose-600"></p>
        <p x-show="busy" class="text-xs font-bold text-slate-500">جارٍ التحميل...</p>

        <template x-if="result">
            <div class="space-y-4" data-reports-result>
                <div class="flex flex-wrap items-center gap-3 text-xs font-bold">
                    <h4 class="text-base font-black" x-text="result.title"></h4>
                    <span x-show="result.meta.data_as_of" class="text-slate-500" x-text="'آخر تحديث: ' + fmtDate(result.meta.data_as_of)"></span>
                    <span x-show="result.meta.is_partial" class="px-2 py-0.5 rounded bg-amber-100 text-amber-800 border border-amber-300">بيانات جزئية</span>
                    <span x-show="result.meta.includes_preliminary" class="px-2 py-0.5 rounded bg-amber-100 text-amber-800 border border-amber-300">تتضمن أرقاماً أولية غير داخلة في المجاميع الرسمية</span>
                </div>

                <div class="flex flex-wrap gap-2" data-reports-export x-show="formats().length > 1">
                    <button type="button" x-show="formats().indexOf('xlsx') !== -1" @click="reportsExport('xlsx')" class="px-3 py-1.5 rounded-lg border text-xs font-bold">تصدير Excel</button>
                    <button type="button" x-show="formats().indexOf('pdf') !== -1" @click="reportsExport('pdf')" class="px-3 py-1.5 rounded-lg border text-xs font-bold">تصدير PDF</button>
                    <button type="button" x-show="formats().indexOf('print') !== -1" @click="reportsExport('print')" class="px-3 py-1.5 rounded-lg border text-xs font-bold">نسخة للطباعة</button>
                </div>
                <div x-show="result.meta.approval && result.meta.approval.unapproved_branches > 0" data-reports-approval-banner class="p-3 rounded-xl border border-amber-300 bg-amber-50 text-amber-900 text-xs font-bold">
                    <span x-text="'نتائج ' + (result.meta.approval ? result.meta.approval.unapproved_branches : 0) + ' فرع/فروع لم تُعتمد مركزياً بعد ولا تدخل في هذه الأرقام: '"></span>
                    <span x-text="result.meta.approval ? result.meta.approval.unapproved_names.join('، ') : ''"></span>
                </div>
                <div x-show="result.meta.context" class="text-xs font-bold text-slate-600 dark:text-slate-300" x-text="contextLine()"></div>

                <div class="overflow-x-auto rounded-xl border" :class="darkMode ? 'border-slate-700' : 'border-slate-200'">
                    <table class="w-full text-xs" data-reports-table>
                        <thead :class="darkMode ? 'bg-slate-800' : 'bg-slate-50'">
                            <tr><template x-for="c in result.columns" :key="c.key"><th class="px-3 py-2 text-right font-black" x-text="c.label"></th></template><th class="px-3 py-2 text-right font-black" x-show="hasState()">الحالة</th></tr>
                        </thead>
                        <tbody>
                            <template x-for="(row, i) in result.rows" :key="i">
                                <tr class="border-t" :class="[darkMode ? 'border-slate-800' : 'border-slate-100', row.state === 'PRELIMINARY' ? 'opacity-70' : '']">
                                    <template x-for="c in result.columns" :key="c.key"><td class="px-3 py-2" x-text="cell(row, c)"></td></template>
                                    <td class="px-3 py-2" x-show="hasState()"><span x-show="row.state === 'PRELIMINARY'" class="px-2 py-0.5 rounded bg-amber-100 text-amber-800 border border-amber-300 font-black">أولي</span><span x-show="row.state === 'APPROVED'" class="text-emerald-700 font-black">معتمد</span></td>
                                </tr>
                            </template>
                            <tr x-show="!result.rows.length"><td class="px-3 py-6 text-center text-slate-500 font-bold" :colspan="result.columns.length + 1">لا توجد بيانات معتمدة مطابقة للمرشحات.</td></tr>
                        </tbody>
                        <tfoot x-show="hasTotals()" :class="darkMode ? 'bg-slate-800' : 'bg-slate-50'">
                            <tr class="border-t font-black" data-reports-totals>
                                <template x-for="(c, i) in result.columns" :key="c.key"><td class="px-3 py-2" x-text="i === 0 ? 'المجموع' : totalCell(c)"></td></template><td x-show="hasState()"></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <div x-show="result.pagination" class="flex items-center gap-3 text-xs font-bold" data-reports-pager>
                    <button type="button" class="px-3 py-1.5 rounded-lg border disabled:opacity-40" :disabled="!result.pagination || result.pagination.page <= 1" @click="reportsRun(result.pagination.page - 1)">السابق</button>
                    <span x-text="result.pagination ? ('صفحة ' + result.pagination.page + ' من ' + result.pagination.last_page + ' - ' + result.pagination.total + ' سجل') : ''"></span>
                    <button type="button" class="px-3 py-1.5 rounded-lg border disabled:opacity-40" :disabled="!result.pagination || result.pagination.page >= result.pagination.last_page" @click="reportsRun(result.pagination.page + 1)">التالي</button>
                </div>

                <div x-show="chartRows().length" data-reports-chart class="space-y-1.5">
                    <h5 class="text-xs font-black text-slate-500">نسبة النجاح</h5>
                    <template x-for="(r, i) in chartRows()" :key="i">
                        <div class="flex items-center gap-2 text-[11px] font-bold">
                            <span class="w-40 truncate" x-text="r.label"></span>
                            <svg class="flex-1 h-4" viewBox="0 0 100 4" preserveAspectRatio="none" aria-hidden="true"><rect x="0" y="0" width="100" height="4" :fill="darkMode ? '#1e293b' : '#e2e8f0'"></rect><rect x="0" y="0" :width="r.value" height="4" :fill="r.preliminary ? '#d97706' : '#14268d'"></rect></svg>
                            <span class="w-14 text-left" x-text="r.value.toFixed(2) + '%'"></span>
                        </div>
                    </template>
                </div>

                <ul class="text-[11px] text-slate-500 dark:text-slate-400 font-medium list-disc pr-5" x-show="result.meta.notes && result.meta.notes.length">
                    <template x-for="(n, i) in (result.meta.notes || [])" :key="i"><li x-text="n"></li></template>
                </ul>
            </div>
        </template>
    </div>
</div>
@include('dashboard.sections.reports_script')
