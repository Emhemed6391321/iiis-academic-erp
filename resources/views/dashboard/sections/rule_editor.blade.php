{{-- 003 T089 + T093 + T093a: rule editor grid (subject x field, per level and enrollment type, Arabic per-cell errors from the batch
     endpoint) and the year policy form (bands with computed "to", absence / exemption / appeals / repeat / supplementary / age,
     appeals.day_counting selector). Logic: public/js/academic-structure.js.
     Editing needs rules.edit AND a DRAFT version; a published or frozen version is read-only whatever the permission. --}}
@php($acUser = auth()->user())
@php($canEditRules = $acUser && $acUser->hasPermission('rules.edit'))
<div x-show="currentSection === 'ac_editor'" x-cloak data-ac-screen="editor" class="space-y-6">
    <div class="p-6 md:p-8 rounded-[20px] border space-y-5" :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 pb-5 border-b" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <div>
                <span class="px-2.5 py-0.5 rounded-[6px] text-[10px] font-black bg-[#14268d]/10 text-[#14268d] dark:bg-blue-950/60 dark:text-blue-300 border border-blue-200 dark:border-blue-800">الأعوام والقواعد</span>
                <h3 class="text-xl md:text-2xl font-black tracking-tight mt-1" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">تعديل القواعد</h3>
                <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">قيم كل عام تُعدَّل هنا. إن وُجد خطأ لا يُحفظ شيء وتُعلَّم الخلايا.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2.5">
                @include('dashboard.partials.academic_year_picker', ['model' => 'ac.ruleSetYearId', 'onChange' => 'acEditorYearChanged()'])
                <select :value="ac.ed.versionId || ''" x-effect="acVersions(); ac.ed.versionId; $nextTick(() => { $el.value = ac.ed.versionId || ''; })" @change="acLoadEditor($event.target.value)" data-ac-version-select class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">— اختر الإصدار —</option>
                    <template x-for="v in acVersions()" :key="v.id"><option :value="v.id" :selected="v.id === ac.ed.versionId" x-text="acVersionLabel(v)"></option></template>
                </select>
                <a x-show="ac.ed.versionId" :href="acPrintUrl(ac.ed.versionId)" target="_blank" rel="noopener" data-ac-action="print" class="px-3 py-2 rounded-xl border text-xs font-bold">طباعة شاملة للمستوى</a>
            </div>
        </div>

@include('partials.page-guide', ['key' => 'dash.rule_editor', 'steps' => [
    'اختر العام ثم الإصدار من أعلى الصفحة؛ لا يُعدَّل إلا الإصدار المسودة.',
    'في «قواعد المقررات» اختر المستوى وصفة القيد (نظامي أو انتساب)، واستعمل البحث إن كثرت المقررات.',
    'عدّل الخلايا ثم اضغط «حفظ القواعد المعدلة»؛ تظهر الأخطاء بالعربية تحت الخلية المعنية.',
    'لكل مقرر اكتب درجة الأعمال ودرجة الامتحان للفصل الأول أو الفترة الأولى في أعمدتها.',
    'لرفع قواعد من ملف اضغط «تنزيل نموذج المقررات» وعبّئه ثم «رفع النموذج».',
    'في «سياسة العام» حدّد طريقة احتساب أيام المهلة ومهلة التظلم ومعالجة الغياب بعذر وأدنى سن للانتساب، ثم «حفظ سياسة العام».',
    'اضغط «تشغيل التحقق» قبل النشر من «قواعد الأعوام».',
], 'tips' => [
    'القواعد تُكتب لمقررات موجودة في «المقررات والشُّعب»؛ أضف المقرر هناك أولاً.',
    'تظهر «تغييرات غير محفوظة» بجانب الأزرار حتى تحفظ.',
]])

        @include('dashboard.partials.academic_notice', ['screen' => 'editor'])

        <div x-show="!ac.ed.versionId" class="text-center text-slate-400 font-bold text-xs py-8">اختر عاماً وإصداراً لعرض قواعده.</div>

        <div x-show="ac.ed.versionId" x-cloak class="space-y-4">
            <div class="flex flex-wrap items-center gap-2">
                <span class="px-2.5 py-1 rounded-full text-[10px] font-black" :class="ac.ed.summary && ac.ed.summary.status === 'DRAFT' ? 'bg-amber-100 text-amber-800' : 'bg-sky-100 text-sky-800'" x-text="ac.ed.summary ? acYearLabel(ac.ed.summary.academic_year_id || ac.ruleSetYearId) + ' — الإصدار ' + ac.ed.summary.version_no + ' — ' + acStatusLabel(ac.ed.summary.status) : ''"></span>
                <span x-show="!acEditable()" data-ac-readonly class="px-2.5 py-1 rounded-full text-[10px] font-black bg-slate-200 text-slate-700"
                      x-text="ac.ed.summary && ac.ed.summary.status !== 'DRAFT' ? 'للعرض فقط: الإصدار غير مسودة' : 'للعرض فقط: لا تملك صلاحية التحرير'"></span>
                <div class="flex gap-2 mr-auto">
                    <button type="button" data-ac-tab="rules" @click="ac.ed.tab = 'rules'" class="px-4 py-2 rounded-xl text-xs font-black" :class="ac.ed.tab === 'rules' ? 'bg-[#14268d] text-white' : 'border'">قواعد المقررات</button>
                    <button type="button" data-ac-tab="policy" @click="ac.ed.tab = 'policy'" class="px-4 py-2 rounded-xl text-xs font-black" :class="ac.ed.tab === 'policy' ? 'bg-[#14268d] text-white' : 'border'">سياسة العام</button>
                    <button type="button" data-ac-action="validate" @click="acRefreshValidation()" class="px-4 py-2 rounded-xl border text-xs font-black">تشغيل التحقق</button>
                </div>
            </div>

            {{-- live validator output --}}
            <div x-show="ac.ed.validation.errors.length || ac.ed.validation.warnings.length" x-cloak data-ac-live-validation class="p-3 rounded-xl border text-xs space-y-1" :class="darkMode ? 'border-slate-700' : 'border-slate-200'">
                <template x-for="e in ac.ed.validation.errors" :key="e.path + e.code"><div class="text-rose-700 dark:text-rose-300"><span class="font-black">خطأ:</span> <span x-text="acArabicize(e.message)"></span> <span class="text-[10px] text-slate-400" x-text="acPathLabel(e.path)"></span></div></template>
                <template x-for="w in ac.ed.validation.warnings" :key="w.path + w.code"><div class="text-amber-700 dark:text-amber-300"><span class="font-black">تنبيه:</span> <span x-text="acArabicize(w.message)"></span> <span class="text-[10px] text-slate-400" x-text="acPathLabel(w.path)"></span></div></template>
            </div>

            {{-- ============ RULES GRID ============ --}}
            <div x-show="ac.ed.tab === 'rules'" class="space-y-4" data-ac-grid>
                <div class="flex flex-wrap items-center gap-3">
                    <div class="flex gap-1.5" role="tablist" aria-label="المستوى">
                        <template x-for="lv in acLevelKeys()" :key="lv"><button type="button" role="tab" @click="ac.ed.level = lv; acSaveEditorFilter()" class="px-3 py-1.5 rounded-xl text-xs font-black" :class="Number(ac.ed.level) === lv ? 'bg-[#2b78a5] text-white' : 'border'" ><span x-text="'المستوى ' + lv"></span><span x-show="acLevelEmpty(lv)" data-ac-level-empty class="mr-1.5 px-1.5 py-0.5 rounded-md bg-slate-200 text-slate-600 text-[10px] font-bold">لم تُدخل قواعد</span></button></template>
                    </div>
                    <div class="flex gap-1.5" role="tablist" aria-label="صفة القيد">
                        <button type="button" role="tab" @click="ac.ed.type = 'REGULAR'; acSaveEditorFilter()" data-ac-type="REGULAR" class="px-3 py-1.5 rounded-xl text-xs font-black" :class="ac.ed.type === 'REGULAR' ? 'bg-[#14268d] text-white' : 'border'">نظامي</button>
                        <button type="button" role="tab" @click="ac.ed.type = 'INTISAB'; acSaveEditorFilter()" data-ac-type="INTISAB" class="px-3 py-1.5 rounded-xl text-xs font-black" :class="ac.ed.type === 'INTISAB' ? 'bg-[#14268d] text-white' : 'border'">انتساب</button>
                    </div>
                    <input type="search" x-model="ac.ed.search" @input="acSaveEditorFilter()" data-ac-rule-search placeholder="بحث باسم المقرر أو رمزه" class="px-3 py-2 rounded-lg border text-xs w-56" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <span class="text-[11px] text-slate-500" x-text="acDirtyCount() ? ('تغييرات غير محفوظة: ' + acDirtyCount() + ' قاعدة') : ''"></span>
                    @if($canEditRules)
                    <button type="button" data-ac-write="rules-save" x-show="acEditable()" @click="acSaveRules()" :disabled="ac.busy.editor || !acDirtyCount()" class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold disabled:opacity-50 mr-auto">حفظ القواعد المعدلة</button>
                    @endif
                </div>

                @if($canEditRules)
                <div x-show="acEditable()" x-cloak data-ac-import class="p-4 rounded-2xl border space-y-3" :class="darkMode ? 'border-slate-700 bg-slate-800/40' : 'border-slate-200 bg-slate-50'">
                    <div class="flex flex-wrap items-center gap-3">
                        <a :href="acImportTemplateUrl(ac.ed.versionId)" data-ac-action="import-template" class="px-4 py-2 rounded-xl border text-xs font-bold">تنزيل نموذج المقررات</a>
                        <input type="file" accept=".xlsx" data-ac-import-file @change="ac.ed.importFile = $event.target.files[0] || null" class="text-xs">
                        <button type="button" data-ac-write="rules-import" @click="acUploadRulesForm()" :disabled="ac.busy.editor || !ac.ed.importFile" class="px-4 py-2 rounded-xl bg-[#14268d] text-white text-xs font-bold disabled:opacity-50">رفع النموذج</button>
                    </div>
                    <p class="text-[11px] text-slate-500 font-bold">نزّل النموذج واملأه ثم ارفعه. تُضاف مقررات العام الناقصة وتُكتب القواعد في هذه المسودة، ولا يُنشر شيء تلقائياً.</p>
                    <div x-show="ac.ed.importErrors.length" x-cloak data-ac-import-errors class="overflow-x-auto rounded-xl border border-rose-200 bg-rose-50">
                        <table class="text-xs text-right min-w-full">
                            <thead class="text-rose-900"><tr><th class="px-3 py-2 w-24">رقم الصف</th><th class="px-3 py-2">الخطأ</th></tr></thead>
                            <tbody><template x-for="(e, i) in ac.ed.importErrors" :key="i"><tr class="border-t border-rose-200 text-rose-800"><td class="px-3 py-1.5 font-mono" x-text="e.row || '—'"></td><td class="px-3 py-1.5" x-text="e.message"></td></tr></template></tbody>
                        </table>
                    </div>
                </div>
                @endif

                <div x-show="ac.ed.generalErrors.length" x-cloak class="p-3 rounded-xl border border-rose-200 bg-rose-50 text-rose-800 text-xs space-y-1" data-ac-general-errors>
                    <template x-for="m in ac.ed.generalErrors" :key="m"><div x-text="m"></div></template>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-2" data-ac-advanced-bar>
                    <span></span>
                    <button type="button" data-ac-advanced-toggle @click="acToggleAdvanced()" class="px-3 py-1.5 rounded-xl border text-[11px] font-black whitespace-nowrap"
                            :class="ac.ed.showAdvanced ? 'border-sky-500 text-sky-700 bg-sky-50' : (darkMode ? 'border-slate-700 text-slate-300' : 'border-slate-300 text-slate-600')"
                            x-text="ac.ed.showAdvanced ? 'إخفاء الحقول المتقدمة' : ('عرض الحقول المتقدمة' + (acHiddenColumnCount() ? ' (' + acHiddenColumnCount() + ')' : ''))"></button>
                </div>
                <div class="overflow-x-auto rounded-2xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                    <table class="text-xs text-right min-w-full">
                        <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'">
                            <tr>
                                <th class="px-2 py-2.5 font-black sticky right-0 z-10" :class="darkMode ? 'bg-slate-800' : 'bg-slate-50'">المقرر</th>
                                <template x-for="c in acRuleColumns()" :key="c.key"><th class="px-2 py-2.5 font-black whitespace-nowrap" x-text="c.label"></th></template>
                                <th class="px-2 py-2.5 font-black">الفترات</th>
                                <th class="px-2 py-2.5 font-black"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="row in acRowsView()" :key="row.key">
                                <tr class="border-t align-top" :class="[darkMode ? 'border-slate-800' : 'border-[#e8ebf2]', acRowHasErrors(row) ? 'bg-rose-50/60 dark:bg-rose-950/20' : '']" data-ac-rule-row>
                                    <td class="px-2 py-2 font-bold sticky right-0 z-10 min-w-[180px]" :class="darkMode ? 'bg-slate-900' : 'bg-white'">
                                        <div x-text="row.name"></div>
                                        <div class="text-[10px] font-mono text-slate-400" x-text="row.official_code || ''"></div>
                                        <span x-show="acRowDirty(row)" class="text-[9px] px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 font-black" x-text="row.isNew ? 'جديدة' : 'معدّلة'"></span>
                                        <template x-for="e in acLiveErrorsFor(row)" :key="e.path + e.code"><div class="text-[10px] text-rose-700 font-bold mt-1" x-text="acArabicize(e.message)"></div></template>
                                    </td>
                                    <template x-for="c in acRuleColumns()" :key="c.key">
                                        <td class="px-2 py-2 min-w-[110px]" :data-ac-cell="c.key">
                                            <template x-if="c.pct">
                                                <span class="inline-flex items-center gap-1" dir="ltr">
                                                    <input type="text" inputmode="decimal" :value="acPctOf(row, c.key)" @input="acSetPct(row, c.key, $event.target.value)" :disabled="!acEditable()"
                                                           class="w-16 px-2 py-1 rounded border text-[11px] font-mono disabled:opacity-70"
                                                           :class="[acCellError(row, c.key) ? 'border-rose-500 ring-1 ring-rose-400' : (darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300')]"
                                                           :aria-invalid="acCellError(row, c.key) ? 'true' : 'false'"><span class="text-slate-400">%</span>
                                                </span>
                                            </template>
                                            <template x-if="(c.type === 'num' || c.type === 'int') && !c.pct">
                                                <input type="text" inputmode="decimal" x-model="row.values[c.key]" :disabled="!acEditable()" dir="ltr"
                                                       class="w-24 px-2 py-1 rounded border text-[11px] font-mono disabled:opacity-70"
                                                       :class="[acCellError(row, c.key) ? 'border-rose-500 ring-1 ring-rose-400' : (darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300')]"
                                                       :aria-invalid="acCellError(row, c.key) ? 'true' : 'false'">
                                            </template>
                                            <template x-if="c.type === 'term'">
                                                <span>
                                                    <input type="text" inputmode="decimal" dir="ltr" x-show="acHasTerm(row, c)" :value="acTermCap(row, c)" @input="acSetTermCap(row, c, $event.target.value)" :disabled="!acEditable() || !acHasTerm(row, c)"
                                                           class="w-24 px-2 py-1 rounded border text-[11px] font-mono disabled:opacity-70"
                                                           :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                                                    <span x-show="!acHasTerm(row, c)" class="text-slate-400">—</span>
                                                </span>
                                            </template>
                                            <template x-if="c.type === 'bool'">
                                                <input type="checkbox" x-model="row.values[c.key]" :disabled="!acEditable()" class="rounded" :class="acCellError(row, c.key) ? 'ring-2 ring-rose-500' : ''">
                                            </template>
                                            <template x-if="c.type === 'enum'">
                                                <select x-model="row.values[c.key]" @change="acSchemeChanged(row, c)" :disabled="!acEditable()" class="px-1 py-1 rounded border text-[11px] disabled:opacity-70"
                                                        :class="[acCellError(row, c.key) ? 'border-rose-500 ring-1 ring-rose-400' : (darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300')]">
                                                    <option value="" x-show="c.nullable">—</option>
                                                    <template x-for="o in c.options" :key="o[0]"><option :value="o[0]" x-text="o[1]"></option></template>
                                                </select>
                                            </template>
                                            <div x-show="acCellError(row, c.key)" data-ac-cell-error class="text-[10px] text-rose-700 font-bold mt-1 max-w-[150px]" x-text="acCellError(row, c.key)"></div>
                                        </td>
                                    </template>
                                    <td class="px-2 py-2">
                                        <button type="button" @click="acToggleTerms(row)" class="px-2 py-1 rounded border text-[11px] font-bold whitespace-nowrap" :class="acTermsError(row).length ? 'border-rose-500 text-rose-700' : ''"
                                                x-text="(row.values.terms || []).length + ' فترة ' + (ac.ed.expanded === row.key ? '▲' : '▼')"></button>
                                    </td>
                                    <td class="px-2 py-2">
                                        <button type="button" x-show="acRowDirty(row)" @click="acRevertRow(row)" class="px-2 py-1 rounded border text-[11px] font-bold" x-text="row.isNew ? 'إزالة' : 'تراجع'"></button>
                                        @if($canEditRules)
                                        <button type="button" data-ac-write="rule-delete" x-show="acEditable() && !row.isNew && row.id && ac.ed.confirmDelete !== row.key" @click="acAskDeleteRule(row)" class="px-2 py-1 rounded border border-rose-300 text-rose-700 text-[11px] font-bold">حذف القاعدة</button>
                                        <span x-show="acEditable() && ac.ed.confirmDelete === row.key" x-cloak class="flex gap-1" data-ac-confirm="rule-delete">
                                            <button type="button" @click="acDeleteRule(row)" :disabled="ac.busy.editor" class="px-2 py-1 rounded bg-rose-600 text-white text-[11px] font-bold disabled:opacity-50">تأكيد حذف القاعدة</button>
                                            <button type="button" @click="acCancelDeleteRule()" class="px-2 py-1 rounded border text-[11px] font-bold">تراجع</button>
                                        </span>
                                        @endif
                                    </td>
                                </tr>
                            </template>
                            <tr x-show="!acRowsView().length"><td :colspan="acRuleColumns().length + 3" class="px-3 py-6 text-center text-slate-400 font-bold">لا توجد قواعد لهذا المستوى وصفة القيد في هذا الإصدار.</td></tr>
                        </tbody>
                    </table>
                </div>

                {{-- terms editor of the expanded row --}}
                <template x-for="row in acRowsView().filter(r => r.key === ac.ed.expanded)" :key="row.key">
                    <div class="p-4 rounded-2xl border space-y-3" :class="darkMode ? 'border-slate-700 bg-slate-800/40' : 'border-slate-200 bg-slate-50'" data-ac-terms>
                        <h4 class="text-sm font-black" x-text="'فترات مقرر ' + row.name + ' (' + acTypeLabel(row.enrollment_type) + ')'"></h4>
                        <template x-for="m in acTermsError(row)" :key="m"><div class="text-[11px] text-rose-700 font-bold" x-text="m"></div></template>
                        <div class="overflow-x-auto">
                            <table class="text-xs text-right min-w-full">
                                <thead><tr><template x-for="f in acTermFields()" :key="f.key"><th class="px-2 py-1.5 font-black" x-text="f.label"></th></template><th></th></tr></thead>
                                <tbody>
                                    <template x-for="(t, i) in row.values.terms" :key="i">
                                        <tr>
                                            <template x-for="f in acTermFields()" :key="f.key">
                                                <td class="px-2 py-1">
                                                    <template x-if="f.type === 'enum'"><select x-model="t[f.key]" :disabled="!acEditable()" class="px-1 py-1 rounded border text-[11px]" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"><template x-for="o in f.options" :key="o[0]"><option :value="o[0]" x-text="o[1]"></option></template></select></template>
                                                    <template x-if="f.type !== 'enum'"><input type="text" x-model="t[f.key]" :disabled="!acEditable()" dir="ltr" class="w-24 px-2 py-1 rounded border text-[11px] font-mono" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></template>
                                                </td>
                                            </template>
                                            <td class="px-2 py-1"><button type="button" x-show="acEditable()" @click="acRemoveTerm(row, i)" class="px-2 py-1 rounded border text-[11px] font-bold text-rose-700">حذف</button></td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                        <button type="button" x-show="acEditable()" @click="acAddTerm(row)" class="px-3 py-1.5 rounded-lg border text-[11px] font-bold">إضافة فترة</button>
                    </div>
                </template>

                @if($canEditRules)
                <div x-show="acEditable()" class="p-4 rounded-2xl border flex flex-wrap items-end gap-3" :class="darkMode ? 'border-slate-700 bg-slate-800/40' : 'border-slate-200 bg-slate-50'" data-ac-add-rule>
                    <label class="text-xs font-bold space-y-1"><span>إضافة قاعدة لمقرر في المستوى المختار وصفة القيد المختارة</span>
                        <select x-model="ac.ed.newSubjectId" class="block px-3 py-2 rounded-lg border text-xs min-w-[240px]" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                            <option value="">— اختر المقرر —</option>
                            <template x-for="s in acAvailableSubjects()" :key="s.id"><option :value="s.id" x-text="s.name + (s.official_code ? ' (' + s.official_code + ')' : '')"></option></template>
                        </select></label>
                    <button type="button" data-ac-write="rule-add" @click="acAddRow()" class="px-4 py-2 rounded-xl border text-xs font-bold">إضافة صف</button>                </div>
                @endif
            </div>

            {{-- ============ POLICY FORM ============ --}}
            <div x-show="ac.ed.tab === 'policy'" x-cloak class="space-y-4" data-ac-policy>
                @include('dashboard.partials.academic_notice', ['screen' => 'policy'])
                <div x-show="ac.ed.policyErrors.length" x-cloak class="p-3 rounded-xl border border-rose-200 bg-rose-50 text-rose-800 text-xs space-y-1" data-ac-policy-errors>
                    <template x-for="m in ac.ed.policyErrors" :key="m"><div x-text="m"></div></template>
                </div>
                <div x-show="acPolicyTabErrors().length" x-cloak class="p-3 rounded-xl border border-amber-200 bg-amber-50 text-amber-900 text-xs space-y-1">
                    <template x-for="e in acPolicyTabErrors()" :key="e.path + e.code"><div><span x-text="acArabicize(e.message)"></span> <span class="text-[10px] text-slate-500" x-text="acPathLabel(e.path)"></span></div></template>
                </div>

                <fieldset :disabled="!acEditable()" class="space-y-5">
                    {{-- grade bands: only the lower bound is stored; "to" is computed from the next band --}}
                    <div class="p-4 rounded-2xl border space-y-3" :class="darkMode ? 'border-slate-700' : 'border-slate-200'" data-ac-bands>
                        <h4 class="text-sm font-black">فئات التقدير (حدود دنيا بنقاط الأساس؛ 10000 = 100%)</h4>
                        <table class="text-xs text-right w-full">
                            <thead><tr><th class="px-2 py-1.5 font-black">المفتاح</th><th class="px-2 py-1.5 font-black">العنوان</th><th class="px-2 py-1.5 font-black">من (نقاط أساس)</th><th class="px-2 py-1.5 font-black">من %</th><th class="px-2 py-1.5 font-black">إلى (محسوب)</th><th></th></tr></thead>
                            <tbody>
                                <template x-for="b in acBands()" :key="b.index">
                                    <tr data-ac-band-row>
                                        <td class="px-2 py-1"><input type="text" x-model="b.band.key" dir="ltr" class="w-28 px-2 py-1 rounded border text-[11px] font-mono" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></td>
                                        <td class="px-2 py-1"><input type="text" x-model="b.band.label" maxlength="40" class="w-36 px-2 py-1 rounded border text-[11px]" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></td>
                                        <td class="px-2 py-1"><input type="number" x-model.number="b.band.from_bp" min="0" max="10000" dir="ltr" class="w-24 px-2 py-1 rounded border text-[11px] font-mono" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></td>
                                        <td class="px-2 py-1 font-mono" x-text="acBp(b.band.from_bp)"></td>
                                        <td class="px-2 py-1 font-mono" data-ac-band-to x-text="b.to_bp === null ? '—' : (b.to_bp + ' (' + acBp(b.to_bp) + ')')"></td>
                                        <td class="px-2 py-1"><button type="button" x-show="acEditable()" @click="acRemoveBand(b.index)" class="px-2 py-1 rounded border text-[11px] font-bold text-rose-700">حذف</button></td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                        <button type="button" x-show="acEditable()" @click="acAddBand()" class="px-3 py-1.5 rounded-lg border text-[11px] font-bold">إضافة فئة</button>
                    </div>

                    {{-- expected totals per level (absence = no check) --}}
                    <div class="p-4 rounded-2xl border space-y-3" :class="darkMode ? 'border-slate-700' : 'border-slate-200'" data-ac-expected-totals>
                        <h4 class="text-sm font-black">الإجمالي المتوقع لكبريات كل مستوى (اتركه فارغاً لعدم الفحص)</h4>
                        <div class="flex flex-wrap gap-3">
                            <template x-for="lv in @json(\App\Models\StudyYear::orderBy('level_order')->pluck('level_order')->values())" :key="lv"><label class="text-xs font-bold space-y-1"><span x-text="'المستوى ' + lv"></span>
                                <input type="number" min="1" :value="acExpectedTotal(lv)" @input="acSetExpectedTotal(lv, $event.target.value)" dir="ltr" class="block w-28 px-2 py-1 rounded border text-[11px] font-mono" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label></template>
                        </div>
                    </div>

                    {{-- appeals incl. the day-counting method (client decision C-3: chosen by the office, no default enforced in code) --}}
                    <div class="p-4 rounded-2xl border space-y-3" :class="darkMode ? 'border-slate-700' : 'border-slate-200'" data-ac-appeals>
                        <h4 class="text-sm font-black">التظلمات</h4>
                        <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
                            <label class="text-xs font-bold space-y-1"><span>أقصى عدد مقررات للتظلم</span><input type="number" min="0" :value="acP('appeals.max_subjects')" @input="acSetP('appeals.max_subjects', $event.target.value, 'int')" dir="ltr" class="w-full px-2 py-1.5 rounded border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                            <label class="text-xs font-bold space-y-1"><span>مهلة التظلم (أيام)</span><input type="number" min="0" :value="acP('appeals.deadline_days')" @input="acSetP('appeals.deadline_days', $event.target.value, 'int')" dir="ltr" class="w-full px-2 py-1.5 rounded border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                            <label class="flex items-center gap-2 text-xs font-bold pt-5"><input type="checkbox" :checked="acP('appeals.failed_only') === true" @change="acSetP('appeals.failed_only', $event.target.checked, 'bool')" class="rounded"><span>للمقررات الراسبة فقط</span></label>
                            <label class="text-xs font-bold space-y-1"><span>طريقة احتساب أيام المهلة</span>
                                <select data-ac-day-counting :value="acP('appeals.day_counting')" @change="acSetP('appeals.day_counting', $event.target.value, 'enum')" class="w-full px-2 py-1.5 rounded border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                                    <option value="">— لم تُحدَّد بعد —</option>
                                    <option value="ANNOUNCEMENT_IS_DAY_1" :selected="acP('appeals.day_counting') === 'ANNOUNCEMENT_IS_DAY_1'">يوم الإعلان هو اليوم الأول</option>
                                    <option value="NEXT_DAY" :selected="acP('appeals.day_counting') === 'NEXT_DAY'">يبدأ العدّ من اليوم التالي للإعلان</option>
                                    <option value="WORKING_DAYS" :selected="acP('appeals.day_counting') === 'WORKING_DAYS'">أيام العمل فقط</option>
                                </select></label>
                        </div>
                        <p class="text-[11px] text-slate-500">اختيار طريقة العدّ قرار مكتب الدراسة والامتحانات لكل عام؛ لا يفرض النظام قيمة افتراضية.</p>
                    </div>

                    {{-- generic sections --}}
                    <template x-for="sec in acPolicySections()" :key="sec.title">
                        <div class="p-4 rounded-2xl border space-y-3" :class="darkMode ? 'border-slate-700' : 'border-slate-200'" :data-ac-policy-section="sec.title">
                            <h4 class="text-sm font-black" x-text="sec.title"></h4>
                            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                                <template x-for="f in sec.fields" :key="f.path">
                                    <div class="text-xs font-bold space-y-1">
                                        <template x-if="f.type === 'bool'"><label class="flex items-center gap-2 pt-5"><input type="checkbox" :checked="acP(f.path) === true" @change="acSetP(f.path, $event.target.checked, 'bool')" class="rounded"><span x-text="f.label"></span></label></template>
                                        <template x-if="f.type === 'enum'"><label class="block space-y-1"><span x-text="f.label"></span>
                                            <select :value="acP(f.path)" @change="acSetP(f.path, $event.target.value, 'enum')" class="w-full px-2 py-1.5 rounded border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                                                <option value="">— لم تُحدَّد —</option>
                                                <template x-for="o in f.options" :key="o[0]"><option :value="o[0]" :selected="acP(f.path) === o[0]" x-text="o[1]"></option></template>
                                            </select></label></template>
                                        <template x-if="f.type === 'int' || f.type === 'intnull' || f.type === 'num'"><label class="block space-y-1"><span x-text="f.label"></span>
                                            <input type="number" min="0" step="any" :value="acP(f.path)" @input="acSetP(f.path, $event.target.value, f.type)" dir="ltr" class="w-full px-2 py-1.5 rounded border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                                            <span x-show="f.type === 'intnull'" class="text-[10px] text-slate-400 font-medium">فارغ = بلا حد</span></label></template>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </template>

                    {{-- central approval: which periods require it --}}
                    <div class="p-4 rounded-2xl border space-y-3" :class="darkMode ? 'border-slate-700' : 'border-slate-200'" data-ac-central>
                        <h4 class="text-sm font-black">الفترات التي تتطلب اعتماداً مركزياً</h4>
                        <div class="flex flex-wrap gap-x-5 gap-y-2">
                            <template x-for="k in acPeriodKeys()" :key="k"><label class="flex items-center gap-2 text-xs font-bold"><input type="checkbox" :checked="acCentralHas(k)" @change="acCentralToggle(k, $event.target.checked)" class="rounded"><span x-text="acPeriodLabel(k)"></span></label></template>
                        </div>
                    </div>
                </fieldset>

                @if($canEditRules)
                <div x-show="acEditable()" class="p-4 rounded-2xl border flex flex-wrap items-end gap-3" :class="darkMode ? 'border-slate-700 bg-slate-800/40' : 'border-slate-200 bg-slate-50'">
                    <label class="text-xs font-bold space-y-1 flex-1 min-w-[260px]"><span>سبب التعديل (اختياري، يُسجَّل في التدقيق)</span><input type="text" x-model="ac.ed.policyReason" maxlength="500" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                    <button type="button" data-ac-write="policy-save" @click="acSavePolicy()" :disabled="ac.busy.policy || !acPolicyDirty()" class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold disabled:opacity-50">حفظ سياسة العام</button>
                </div>
                @endif
            </div>
        </div>
    </div>
</div>
