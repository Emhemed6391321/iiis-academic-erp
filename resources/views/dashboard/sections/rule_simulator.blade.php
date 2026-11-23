{{-- 003 T100: rule simulator. Paste a student's marks, run them against any version (draft included) with nothing written, compare two versions
     side by side, and keep named cases (the golden case is undeletable). Logic: public/js/academic-structure.js.
     Simulation and reading cases need rules.view; saving / deleting a case needs rules.edit; the impact preview needs rules.impact_preview. --}}
@php($acUser = auth()->user())
@php($canEditRules = $acUser && $acUser->hasPermission('rules.edit'))
@php($canImpactPreview = $acUser && $acUser->hasPermission('rules.impact_preview'))
<div x-show="currentSection === 'ac_simulator'" x-cloak data-ac-screen="simulator" class="space-y-6">
    <div class="p-6 md:p-8 rounded-[20px] border space-y-5" :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 pb-5 border-b" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <div>
                <span class="px-2.5 py-0.5 rounded-[6px] text-[10px] font-black bg-[#14268d]/10 text-[#14268d] dark:bg-blue-950/60 dark:text-blue-300 border border-blue-200 dark:border-blue-800">الأعوام والقواعد</span>
                <h3 class="text-xl md:text-2xl font-black tracking-tight mt-1" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">محاكاة القواعد</h3>
                <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">جرّب درجات طالب على أي إصدار من القواعد (مسودة أو منشور) لمعرفة النتيجة. المحاكاة لا تحفظ شيئاً ولا تمسّ أي نتيجة حقيقية.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2.5">
                @include('dashboard.partials.academic_year_picker', ['model' => 'ac.ruleSetYearId', 'onChange' => 'acLoadRuleSets()'])
            </div>
        </div>

@include('partials.page-guide', ['key' => 'dash.rule_simulator', 'steps' => [
    'اختر الإصدار (مسودة أو منشور) والمستوى وصفة القيد والدور.',
    'الصق درجات الطالب بصيغة JSON: رمز المقرر ثم درجاته.',
    'اضغط «تشغيل المحاكاة» لترى النتيجة؛ لا يُحفظ شيء.',
    'لمقارنة إصدارين اختر الثاني في «مقارنة مع إصدار آخر» ثم شغّل المحاكاة.',
    'لحفظ الإدخال اكتب اسماً واضغط «حفظ كحالة»؛ ومن الحالات المحفوظة اضغط «تحميل في النموذج» أو «تشغيل على الإصدار المختار».',
], 'tips' => [
    '«فحص الصيغة وقراءة المستوى من النص» يتأكد من سلامة الصيغة قبل التشغيل.',
    'الحالة المرجعية لا تُحذف.',
]])

        @include('dashboard.partials.academic_notice', ['screen' => 'simulator'])

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
            {{-- input --}}
            <div class="space-y-3" data-ac-sim-form>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <label class="text-xs font-bold space-y-1"><span>الإصدار *</span>
                        <select x-model="ac.sim.versionId" data-ac-sim-version class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                            <option value="">— اختر —</option>
                            <template x-for="v in acVersions()" :key="v.id"><option :value="v.id" x-text="acVersionLabel(v)"></option></template>
                        </select></label>
                    <label class="text-xs font-bold space-y-1"><span>مقارنة مع إصدار آخر (اختياري)</span>
                        <select x-model="ac.sim.compareId" data-ac-sim-compare class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                            <option value="">— بلا مقارنة —</option>
                            <template x-for="v in acVersions()" :key="v.id"><option :value="v.id" x-text="acVersionLabel(v)"></option></template>
                        </select></label>
                    <label class="text-xs font-bold space-y-1"><span>المستوى *</span>
                        <select x-model="ac.sim.level" @change="acSaveSimFilter()" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                            <option value="">— اختر —</option>
                            <template x-for="sy in ac.studyYears" :key="sy.id"><option :value="String(sy.order)" x-text="sy.name"></option></template>
                        </select></label>
                    <label class="text-xs font-bold space-y-1"><span>صفة القيد</span>
                        <select x-model="ac.sim.type" @change="acSaveSimFilter()" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                            <option value="REGULAR">نظامي</option><option value="INTISAB">انتساب</option>
                        </select></label>
                    <label class="text-xs font-bold space-y-1"><span>الدور</span>
                        <select x-model="ac.sim.round" @change="acSaveSimFilter()" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                            <template x-for="r in acRounds()" :key="r.value"><option :value="r.value" x-text="r.label"></option></template>
                        </select></label>
                    <label class="flex items-center gap-2 text-xs font-bold pt-5"><input type="checkbox" x-model="ac.sim.medical" class="rounded"><span>للطالب تقرير طبي</span></label>
                </div>
                <label class="text-xs font-bold space-y-1 block"><span>درجات الطالب (الصق JSON) *</span>
                    <textarea x-model="ac.sim.marksText" data-ac-sim-marks rows="10" dir="ltr" spellcheck="false" placeholder='{ "3101": { "total_only": 48 }, "3102": 50 }'
                              class="w-full px-3 py-2 rounded-lg border text-xs font-mono" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></textarea></label>
                <p class="text-[11px] text-slate-500">المفتاح هو الرمز الرسمي للمقرر أو رقمه؛ القيمة كائن درجاته (مثل <span dir="ltr" class="font-mono">total_only</span> أو <span dir="ltr" class="font-mono">terms</span>) أو رقم واحد يُعدّ مجموعاً فقط. يمكن لصق ملف اختبار يحوي <span dir="ltr" class="font-mono">subjects</span>.</p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" data-ac-action="simulate" @click="acSimulate()" :disabled="ac.busy.simulator" class="px-4 py-2 rounded-xl bg-gradient-to-r from-[#14268d] to-[#2b78a5] text-white text-xs font-bold disabled:opacity-50">تشغيل المحاكاة</button>
                    <button type="button" @click="acApplyMarksMeta()" class="px-4 py-2 rounded-xl border text-xs font-bold">فحص الصيغة وقراءة المستوى من النص</button>
                </div>
            </div>

            {{-- saved cases --}}
            <div class="space-y-3" data-ac-sim-cases>
                <h4 class="text-sm font-black">الحالات المحفوظة</h4>
                @include('dashboard.partials.academic_notice', ['screen' => 'simcases'])
                @if($canEditRules)
                <div class="p-3 rounded-2xl border grid grid-cols-1 md:grid-cols-3 gap-3 items-end" data-ac-form="case-save" :class="darkMode ? 'border-slate-700 bg-slate-800/50' : 'border-slate-200 bg-slate-50'">
                    <label class="text-xs font-bold space-y-1 md:col-span-2"><span>اسم الحالة (من الإدخال الحالي)</span><input type="text" x-model="ac.sim.caseName" maxlength="150" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                    <button type="button" data-ac-write="case-save" @click="acSaveCase()" :disabled="ac.busy.simcases" class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold disabled:opacity-50">حفظ كحالة</button>
                    <label class="flex items-center gap-2 text-[11px] font-bold md:col-span-3"><input type="checkbox" x-model="ac.sim.saveExpected" class="rounded"><span>احفظ ناتج المحاكاة الأخيرة كنتيجة متوقعة لتُقارن بها عند إعادة التشغيل</span></label>
                </div>
                @endif
                <input type="search" x-model="ac.sim.caseQ" @input="acSaveSimFilter()" data-ac-case-search placeholder="بحث باسم الحالة" class="px-3 py-2 rounded-lg border text-xs w-full" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                <div class="space-y-2 max-h-[420px] overflow-y-auto">
                    <template x-for="c in acCasesShown()" :key="c.id">
                        <div class="p-3 rounded-xl border space-y-2" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'" data-ac-case-row>
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="text-xs">
                                    <span class="font-black" x-text="c.name"></span>
                                    <span x-show="c.is_golden" data-ac-golden class="mr-1 px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[10px] font-black">مرجعية، لا تُحذف</span>
                                    <div class="text-slate-500" x-text="'المستوى ' + c.level + ' · ' + acTypeLabel(c.enrollment_type) + ' · ' + acRoundLabel(c.round) + ' · ' + Object.keys(c.marks || {}).length + ' مقرر'"></div>
                                </div>
                                <div class="flex flex-wrap gap-1.5">
                                    <button type="button" @click="acLoadCaseIntoForm(c)" class="px-2.5 py-1 rounded-lg border text-[11px] font-bold">تحميل في النموذج</button>
                                    <button type="button" data-ac-action="run-case" @click="acRunCase(c)" :disabled="ac.busy.simcases" class="px-2.5 py-1 rounded-lg border text-[11px] font-bold disabled:opacity-50">تشغيل على الإصدار المختار</button>
                                    @if($canEditRules)
                                    <button type="button" data-ac-write="case-delete" x-show="!c.is_golden && ac.sim.deletingCase !== c.id" @click="acAskDeleteCase(c)" class="px-2.5 py-1 rounded-lg border border-rose-300 text-rose-700 text-[11px] font-bold">حذف</button>
                                    <span x-show="!c.is_golden && ac.sim.deletingCase === c.id" x-cloak class="flex gap-1.5">
                                        <button type="button" @click="acDeleteCase(c)" :disabled="ac.busy.simcases" class="px-2.5 py-1 rounded-lg bg-rose-600 text-white text-[11px] font-bold disabled:opacity-50">تأكيد الحذف</button>
                                        <button type="button" @click="ac.sim.deletingCase = null" class="px-2.5 py-1 rounded-lg border text-[11px] font-bold">تراجع</button>
                                    </span>
                                    @endif
                                </div>
                            </div>
                            <div x-show="ac.sim.caseRun && ac.sim.caseRun.id === c.id" x-cloak class="text-[11px] font-bold">
                                <template x-if="ac.sim.caseRun && ac.sim.caseRun.id === c.id">
                                    <span :class="ac.sim.caseRun.matches ? 'text-emerald-700' : 'text-rose-700'"
                                          x-text="!ac.sim.caseRun.hasExpected ? 'لا توجد نتيجة متوقعة محفوظة لهذه الحالة.' : (ac.sim.caseRun.matches ? 'النتيجة تطابق المتوقع.' : 'تخالف المتوقع في: ' + ac.sim.caseRun.mismatches.map(acSimDiffLabel).join('، '))"></span>
                                </template>
                            </div>
                        </div>
                    </template>
                    <p x-show="!ac.sim.cases.length && !ac.busy.simcases" class="text-center text-slate-400 font-bold text-xs py-5">لا توجد حالات محفوظة.</p>
                </div>
            </div>
        </div>

        {{-- result: single or side by side --}}
        <div x-show="ac.sim.result" x-cloak data-ac-sim-result class="space-y-4">
            <div class="grid gap-4" :class="ac.sim.compareResult ? 'grid-cols-1 md:grid-cols-2' : 'grid-cols-1'">
                <template x-for="side in [{ r: ac.sim.result, v: ac.sim.resultVersion, other: ac.sim.compareResult, tag: 'a' }, { r: ac.sim.compareResult, v: ac.sim.compareVersion, other: ac.sim.result, tag: 'b' }]" :key="side.tag">
                    <template x-if="side.r"><div class="p-4 rounded-2xl border space-y-1.5" :class="darkMode ? 'border-slate-700 bg-slate-800/40' : 'border-slate-200 bg-slate-50'" :data-ac-sim-side="side.tag">
                        <div class="text-xs font-black" x-text="side.v ? 'الإصدار ' + side.v.version_no + ' (' + acStatusLabel(side.v.status) + ')' : ''"></div>
                        <div class="grid grid-cols-2 gap-x-4 gap-y-1 text-xs">
                            <div>المجموع: <span class="font-black" :class="side.other && side.other.total_mark !== side.r.total_mark ? 'text-amber-700' : ''" x-text="acMark(side.r.total_mark) + ' / ' + acMark(side.r.total_max)"></span></div>
                            <div>النسبة: <span class="font-black" :class="side.other && side.other.percent_display !== side.r.percent_display ? 'text-amber-700' : ''" x-text="side.r.percent_display === null ? '—' : side.r.percent_display + '%'"></span></div>
                            <div>التقدير: <span class="font-black" x-text="side.r.grade_band ? (side.r.grade_band.label || side.r.grade_band.key) : '—'"></span></div>
                            <div>النتيجة: <span class="font-black" :class="side.other && side.other.outcome !== side.r.outcome ? 'text-amber-700' : ''" x-text="acOutcomeLabel(side.r.outcome)"></span></div>
                        </div>
                        <ul class="text-[11px] text-amber-800 list-disc pr-4" x-show="(side.r.warnings || []).length" data-ac-sim-warnings>
                            <template x-for="w in (side.r.warnings || [])" :key="w"><li><span x-text="acWarningKnown(w) ? acWarning(w) : 'تنبيه من محرك القواعد لا يوجد له شرح بعد.'"></span> <span class="text-[10px] text-slate-400 font-mono" dir="ltr" x-text="w"></span></li></template>
                        </ul>
                    </div></template>
                </template>
            </div>

            <div x-show="ac.sim.compareResult" x-cloak data-ac-sim-differences>
                <h4 class="text-sm font-black mb-2">الفروق بين الإصدارين <span class="text-slate-500 font-bold" x-text="'(' + ac.sim.differences.length + ')'"></span></h4>
                <p x-show="ac.sim.compareResult && !ac.sim.differences.length" class="text-xs font-bold text-emerald-700">النتيجتان متطابقتان في كل القيم.</p>
                <div x-show="ac.sim.differences.length" class="overflow-x-auto rounded-xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                    <table class="w-full text-xs text-right">
                        <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-white text-slate-600'"><tr><th class="px-3 py-2 font-black">البند</th><th class="px-3 py-2 font-black">الحقل</th><th class="px-3 py-2 font-black">الإصدار (أ)</th><th class="px-3 py-2 font-black">الإصدار (ب)</th></tr></thead>
                        <tbody>
                            <template x-for="(d, i) in ac.sim.differences" :key="i">
                                <tr class="border-t" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                                    <td class="px-3 py-2" x-text="d.name ? d.name + (d.official_code ? ' (' + d.official_code + ')' : '') : 'النتيجة العامة'"></td>
                                    <td class="px-3 py-2" x-text="acSimDiffLabel(d.field)"></td>
                                    <td class="px-3 py-2 font-mono" x-text="acShowValue(d.a, d.field)"></td>
                                    <td class="px-3 py-2 font-mono" x-text="acShowValue(d.b, d.field)"></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="overflow-x-auto rounded-xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                <table class="w-full text-xs text-right">
                    <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-white text-slate-600'">
                        <tr><th class="px-3 py-2 font-black">المقرر</th><th class="px-3 py-2 font-black">الدرجة</th><th class="px-3 py-2 font-black">الكبرى / الصغرى</th><th class="px-3 py-2 font-black">الحالة</th><th class="px-3 py-2 font-black" x-show="ac.sim.compareResult">الدرجة (ب)</th><th class="px-3 py-2 font-black" x-show="ac.sim.compareResult">الحالة (ب)</th></tr>
                    </thead>
                    <tbody>
                        <template x-for="row in acSimSubjects()" :key="row.key">
                            <tr class="border-t" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'" data-ac-sim-subject>
                                <td class="px-3 py-2 font-bold" x-text="(row.name || row.key) + (row.code ? ' (' + row.code + ')' : '')"></td>
                                <td class="px-3 py-2 font-mono" x-text="row.a ? acMark(row.a.mark) : '—'"></td>
                                <td class="px-3 py-2 font-mono" x-text="row.a ? acMark(row.a.max) + ' / ' + acMark(row.a.min) : '—'"></td>
                                <td class="px-3 py-2"><span :class="acSimChanged(row, 'status') ? 'text-amber-700 font-black' : ''" x-text="row.a ? acSubjectStatusLabel(row.a.status) : '—'"></span></td>
                                <td class="px-3 py-2 font-mono" x-show="ac.sim.compareResult" :class="acSimChanged(row, 'mark') ? 'text-amber-700 font-black' : ''" x-text="row.b ? acMark(row.b.mark) : '—'"></td>
                                <td class="px-3 py-2" x-show="ac.sim.compareResult"><span :class="acSimChanged(row, 'status') ? 'text-amber-700 font-black' : ''" x-text="row.b ? acSubjectStatusLabel(row.b.status) : '—'"></span></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
        </div>

        {{-- Hidden: no provider of stored marks is bound yet, so the endpoint always answers 501. Show it again when MarkSetProvider is bound. --}}
        @if(false && $canImpactPreview)
        <div class="p-4 rounded-2xl border space-y-3" data-ac-impact :class="darkMode ? 'border-slate-700 bg-slate-800/40' : 'border-slate-200 bg-slate-50'">
            <h4 class="text-sm font-black">معاينة الأثر على النتائج المخزنة</h4>
            <p class="text-[11px] text-slate-500">يقارن الإصدار المختار أعلاه (المقترح) بإصدار مرجعي على الدرجات المخزنة للعام نفسه.</p>
            <div class="flex flex-wrap items-end gap-3">
                <label class="text-xs font-bold space-y-1"><span>الإصدار المرجعي</span>
                    <select x-model="ac.sim.impact.against" class="px-3 py-2 rounded-lg border text-xs min-w-[200px]" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                        <option value="">— اختر —</option>
                        <template x-for="v in acVersions()" :key="v.id"><option :value="v.id" x-text="acVersionLabel(v)"></option></template>
                    </select></label>
                <button type="button" data-ac-action="impact-preview" @click="acImpactPreview()" :disabled="ac.busy.simulator" class="px-4 py-2 rounded-xl border text-xs font-bold disabled:opacity-50">معاينة الأثر</button>
            </div>
            <div x-show="ac.sim.impact.message" x-cloak data-ac-impact-unavailable class="px-4 py-3 rounded-xl text-xs font-bold border bg-sky-50 border-sky-200 text-sky-800" x-text="ac.sim.impact.message"></div>
            <div x-show="ac.sim.impact.result" x-cloak class="text-xs space-y-1">
                <div class="font-bold" x-text="ac.sim.impact.result ? 'قُيِّمت ' + ac.sim.impact.result.evaluated + ' مجموعة درجات، تأثر منها ' + ac.sim.impact.result.affected_count + '.' : ''"></div>
                <template x-for="(a, i) in (ac.sim.impact.result ? ac.sim.impact.result.affected : [])" :key="i">
                    <div class="p-2 rounded-lg border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'" x-text="'المرجع ' + a.reference + ' · المستوى ' + a.level + ' · النتيجة المخزنة ' + acOutcomeLabel(a.stored_outcome) + ' · ' + a.changes.length + ' تغيير'"></div>
                </template>
            </div>
        </div>
        @endif
    </div>
</div>
