{{-- 003 T089 + T093 + T093a: rule editor grid (subject x field, per level and enrollment type, Arabic per-cell errors from the batch
     endpoint) and the year policy form (bands with computed "to", absence / exemption / appeals / repeat / supplementary / age,
     appeals.day_counting selector). Logic: public/js/academic-structure.js.
     Editing needs rules.edit AND a DRAFT version; a published or frozen version is read-only whatever the permission. --}}
@php($acUser = auth()->user())
@php($canEditRules = $acUser && $acUser->hasPermission('rules.edit'))
<div x-show="currentSection === 'ac_editor'" x-cloak data-ac-screen="editor" class="space-y-6">
    <div class="p-6 md:p-8 rounded-xl border space-y-5" :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2]'">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 pb-4 border-b-[3px] border-double" :class="darkMode ? 'border-slate-700' : 'border-[#c9d1dc]'">
            <div>
                <h3 class="text-xl md:text-2xl font-semibold mt-1" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">تعديل القواعد</h3>
                <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">قيم كل عام تُعدَّل هنا. إن وُجد خطأ لا يُحفظ شيء وتُعلَّم الخلايا.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2.5">
                @include('dashboard.partials.academic_year_picker', ['model' => 'ac.ruleSetYearId', 'onChange' => 'acEditorYearChanged()'])
                <select :value="ac.ed.versionId || ''" x-effect="acVersions(); ac.ed.versionId; $nextTick(() => { $el.value = ac.ed.versionId || ''; })" @change="acLoadEditor($event.target.value)" data-ac-version-select class="px-3 py-2 rounded-lg border text-xs font-medium" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">— اختر الإصدار —</option>
                    <template x-for="v in acVersions()" :key="v.id"><option :value="v.id" :selected="v.id === ac.ed.versionId" x-text="acVersionLabel(v)"></option></template>
                </select>
                <a x-show="ac.ed.versionId" :href="acPrintUrl(ac.ed.versionId)" target="_blank" rel="noopener" data-ac-action="print" class="px-3 py-2 rounded-lg border text-xs font-medium">طباعة شاملة للمستوى</a>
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

        <div x-show="!ac.ed.versionId" class="text-center text-slate-400 font-medium text-xs py-8">اختر عاماً وإصداراً لعرض قواعده.</div>

        <div x-show="ac.ed.versionId" x-cloak class="space-y-4">
            <div class="flex flex-wrap items-center gap-2">
                <span class="px-2.5 py-1 rounded-md text-xs font-semibold" :class="ac.ed.summary && ac.ed.summary.status === 'DRAFT' ? 'bg-amber-100 text-amber-800' : 'bg-sky-100 text-sky-800'" x-text="ac.ed.summary ? acYearLabel(ac.ed.summary.academic_year_id || ac.ruleSetYearId) + ' — الإصدار ' + ac.ed.summary.version_no + ' — ' + acStatusLabel(ac.ed.summary.status) : ''"></span>
                <span x-show="!acEditable()" data-ac-readonly class="px-2.5 py-1 rounded-md text-xs font-semibold bg-slate-200 text-slate-700"
                      x-text="ac.ed.summary && ac.ed.summary.status !== 'DRAFT' ? 'للعرض فقط: الإصدار غير مسودة' : 'للعرض فقط: لا تملك صلاحية التحرير'"></span>
                <div class="flex gap-2 mr-auto">
                    <button type="button" data-ac-tab="rules" @click="ac.ed.tab = 'rules'" class="px-4 py-2 rounded-lg text-xs font-semibold" :class="ac.ed.tab === 'rules' ? 'bg-primary-dark text-white' : 'border'">قواعد المقررات</button>
                    <button type="button" data-ac-tab="policy" @click="ac.ed.tab = 'policy'" class="px-4 py-2 rounded-lg text-xs font-semibold" :class="ac.ed.tab === 'policy' ? 'bg-primary-dark text-white' : 'border'">سياسة العام</button>
                    <button type="button" data-ac-action="validate" @click="acRefreshValidation()" class="px-4 py-2 rounded-lg border text-xs font-semibold">تشغيل التحقق</button>
                </div>
            </div>

            {{-- live validator output --}}
            <div x-show="ac.ed.validation.errors.length || ac.ed.validation.warnings.length" x-cloak data-ac-live-validation class="p-3 rounded-lg border text-xs space-y-1" :class="darkMode ? 'border-slate-700' : 'border-slate-200'">
                <template x-for="e in ac.ed.validation.errors" :key="e.path + e.code"><div class="text-rose-700 dark:text-rose-300"><span class="font-semibold">خطأ:</span> <span x-text="acArabicize(e.message)"></span> <span class="text-xs text-slate-400" x-text="acPathLabel(e.path)"></span></div></template>
                <template x-for="w in ac.ed.validation.warnings" :key="w.path + w.code"><div class="text-amber-700 dark:text-amber-300"><span class="font-semibold">تنبيه:</span> <span x-text="acArabicize(w.message)"></span> <span class="text-xs text-slate-400" x-text="acPathLabel(w.path)"></span></div></template>
            </div>

            {{-- ============ RULES GRID ============ --}}
            <div x-show="ac.ed.tab === 'rules'" class="space-y-4" data-ac-grid>
                <div class="flex flex-wrap items-center gap-3">
                    <div class="flex gap-1.5" role="tablist" aria-label="المستوى">
                        <template x-for="lv in acLevelKeys()" :key="lv"><button type="button" role="tab" @click="ac.ed.level = lv; acSaveEditorFilter()" class="px-3 py-1.5 rounded-lg text-xs font-semibold" :class="Number(ac.ed.level) === lv ? 'bg-primary text-white' : 'border'" ><span x-text="'المستوى ' + lv"></span><span x-show="acLevelEmpty(lv)" data-ac-level-empty class="mr-1.5 px-1.5 py-0.5 rounded-md bg-slate-200 text-slate-600 text-xs font-medium">لم تُدخل قواعد</span></button></template>
                    </div>
                    <div class="flex gap-1.5" role="tablist" aria-label="صفة القيد">
                        <button type="button" role="tab" @click="ac.ed.type = 'REGULAR'; acSaveEditorFilter()" data-ac-type="REGULAR" class="px-3 py-1.5 rounded-lg text-xs font-semibold" :class="ac.ed.type === 'REGULAR' ? 'bg-primary-dark text-white' : 'border'">نظامي</button>
                        <button type="button" role="tab" @click="ac.ed.type = 'INTISAB'; acSaveEditorFilter()" data-ac-type="INTISAB" class="px-3 py-1.5 rounded-lg text-xs font-semibold" :class="ac.ed.type === 'INTISAB' ? 'bg-primary-dark text-white' : 'border'">انتساب</button>
                    </div>
                    <input type="search" x-model="ac.ed.search" @input="acSaveEditorFilter()" data-ac-rule-search placeholder="بحث باسم المقرر أو رمزه" class="px-3 py-2 rounded-lg border text-xs w-56" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <span class="text-xs text-slate-500" x-text="acDirtyCount() ? ('تغييرات غير محفوظة: ' + acDirtyCount() + ' قاعدة') : ''"></span>
                    @if($canEditRules)
                    <button type="button" data-ac-write="rules-save" x-show="acEditable()" @click="acSaveRules()" :disabled="ac.busy.editor || !acDirtyCount()" class="px-4 py-2 rounded-lg bg-emerald-600 text-white text-xs font-medium disabled:opacity-50 mr-auto">حفظ القواعد المعدلة</button>
                    @endif
                </div>

                @if($canEditRules)
                <div x-show="acEditable()" x-cloak data-ac-import class="p-4 rounded-xl border space-y-3" :class="darkMode ? 'border-slate-700 bg-slate-800/40' : 'border-slate-200 bg-slate-50'">
                    <div class="flex flex-wrap items-center gap-3">
                        <a :href="acImportTemplateUrl(ac.ed.versionId)" data-ac-action="import-template" class="px-4 py-2 rounded-lg border text-xs font-medium">تنزيل نموذج المقررات</a>
                        <input type="file" accept=".xlsx" data-ac-import-file @change="ac.ed.importFile = $event.target.files[0] || null" class="text-xs">
                        <button type="button" data-ac-write="rules-import" @click="acUploadRulesForm()" :disabled="ac.busy.editor || !ac.ed.importFile" class="px-4 py-2 rounded-lg bg-primary-dark text-white text-xs font-medium disabled:opacity-50">رفع النموذج</button>
                    </div>
                    <p class="text-xs text-slate-500 font-medium">نزّل النموذج واملأه ثم ارفعه. تُضاف مقررات العام الناقصة وتُكتب القواعد في هذه المسودة، ولا يُنشر شيء تلقائياً.</p>
                    <div x-show="ac.ed.importErrors.length" x-cloak data-ac-import-errors class="overflow-x-auto rounded-lg border border-rose-200 bg-rose-50">
                        <table class="text-xs text-right min-w-full">
                            <thead class="text-rose-900"><tr><th class="px-3 py-2 w-24">رقم الصف</th><th class="px-3 py-2">الخطأ</th></tr></thead>
                            <tbody><template x-for="(e, i) in ac.ed.importErrors" :key="i"><tr class="border-t border-rose-200 text-rose-800"><td class="px-3 py-1.5 font-mono" x-text="e.row || '—'"></td><td class="px-3 py-1.5" x-text="e.message"></td></tr></template></tbody>
                        </table>
                    </div>
                </div>
                @endif

                <div x-show="ac.ed.generalErrors.length" x-cloak class="p-3 rounded-lg border border-rose-200 bg-rose-50 text-rose-800 text-xs space-y-1" data-ac-general-errors>
                    <template x-for="m in ac.ed.generalErrors" :key="m"><div x-text="m"></div></template>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-2" data-ac-advanced-bar>
                    <span></span>
                    <button type="button" data-ac-advanced-toggle @click="acToggleAdvanced()" class="px-3 py-1.5 rounded-lg border text-xs font-semibold whitespace-nowrap"
                            :class="ac.ed.showAdvanced ? 'border-sky-500 text-sky-700 bg-sky-50' : (darkMode ? 'border-slate-700 text-slate-300' : 'border-slate-300 text-slate-600')"
                            x-text="ac.ed.showAdvanced ? 'إخفاء الحقول المتقدمة' : ('عرض الحقول المتقدمة' + (acHiddenColumnCount() ? ' (' + acHiddenColumnCount() + ')' : ''))"></button>
                </div>
                {{-- what the three second-round columns do; shown only while those (advanced) columns are visible --}}
                <details x-show="ac.ed.showAdvanced" x-cloak data-ac-second-round-help class="rounded-lg border text-sm leading-7" :class="darkMode ? 'border-slate-700 text-slate-300' : 'border-slate-300 text-slate-700'">
                    <summary class="px-3 py-2 cursor-pointer font-semibold">شرح خانات الدور الثاني</summary>
                    <div class="px-4 pb-4 space-y-3">
                        <p>تخص هذه الخانات الطالب الذي رسب في المادة وأعاد امتحانها في الدور الثاني. درجته = أعمال السنة + امتحان الدور الثاني، ولا يُحسب امتحان الدور الأول. والخانات اختيارية: إذا تُركت فارغة تُطبَّق قواعد الدور الأول.</p>
                        <ul class="list-disc pr-5 space-y-1">
                            <li><b>سقف امتحان الدور الثاني:</b> أعلى درجة يمكن رصدها في امتحان الدور الثاني. إذا كُتب 40 فلا يقبل الكشف أكثر من 40. فارغة: كبرى الامتحان.</li>
                            <li><b>درجة النجاح في الدور الثاني:</b> أقل مجموع ينجح به الطالب في المادة. فارغة: الدرجة الصغرى للمادة.</li>
                            <li><b>الحد الأدنى لامتحان الدور الثاني:</b> أقل درجة مطلوبة في الامتحان وحده، حتى لو كان المجموع كافياً. فارغة: حد الامتحان المعتاد للمادة. ولا أثر لها في النتيجة إلا إذا كان «اشتراط حد الامتحان» مفعّلاً.</li>
                        </ul>
                        <div class="overflow-x-auto">
                            <table class="text-right">
                                <caption class="text-right font-semibold pb-1">مثال: مادة من 80 (أعمال 24 وامتحان 56) ونجاحها من 40. أعمال الطالب 15، وامتحانه في الدور الثاني 40.</caption>
                                <thead><tr><th scope="col" class="pl-6 py-1 font-semibold">ما كُتب في الخانات</th><th scope="col" class="py-1 font-semibold">النتيجة</th></tr></thead>
                                <tbody>
                                    <tr><td class="pl-6 py-1">الخانات فارغة</td><td class="py-1">15 + 40 = 55، ناجح</td></tr>
                                    <tr><td class="pl-6 py-1">السقف 28</td><td class="py-1">لا يُرصد له أكثر من 28، وأعلى مجموع ممكن 43</td></tr>
                                    <tr><td class="pl-6 py-1">درجة النجاح 60</td><td class="py-1">55 أقل من 60، راسب</td></tr>
                                    <tr><td class="pl-6 py-1">الحد الأدنى للامتحان 45</td><td class="py-1">40 أقل من 45، راسب مع أن مجموعه 55</td></tr>
                                </tbody>
                            </table>
                        </div>
                        <p class="font-semibold">قبل التعديل</p>
                        <ul class="list-disc pr-5 space-y-1">
                            <li>إذا وضعت سقفاً فاكتب معه الحد الأدنى للامتحان. حد الامتحان المعتاد لا ينخفض مع السقف، وإذا كان السقف أقل منه فقد لا ينجح أحد، ولا ينبّه التحقق إلى ذلك.</li>
                            <li>السقف المنخفض قد يمنع نجاح من كانت أعماله قليلة، لأن مجموعه لا يبلغ درجة النجاح.</li>
                            <li>الناجح في الدور الثاني ينال درجته الفعلية، ولا تُنزَّل إلى درجة النجاح.</li>
                            <li>الغائب بعذر لا تنطبق عليه هذه الخانات، ويُحاسَب كأنه في الدور الأول.</li>
                            <li>اضبط الخانات وانشر الإصدار قبل فتح كشوف الدور الثاني. الكشف المفتوح يبقى على السقف القديم.</li>
                            <li>اضبط النظامي والانتساب كلاً على حدة.</li>
                        </ul>
                    </div>
                </details>
                <div class="overflow-x-auto rounded-xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                    <table class="text-xs text-right min-w-full">
                        <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'">
                            <tr>
                                <th class="px-2 py-2.5 font-semibold sticky right-0 z-10" :class="darkMode ? 'bg-slate-800' : 'bg-slate-50'">المقرر</th>
                                <template x-for="c in acRuleColumns()" :key="c.key"><th class="px-2 py-2.5 font-semibold whitespace-nowrap" x-text="c.label"></th></template>
                                <th class="px-2 py-2.5 font-semibold">الفترات</th>
                                <th class="px-2 py-2.5 font-semibold"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="row in acRowsView()" :key="row.key">
                                <tr class="border-t align-top" :class="[darkMode ? 'border-slate-800' : 'border-[#e8ebf2]', acRowHasErrors(row) ? 'bg-rose-50/60 dark:bg-rose-950/20' : '']" data-ac-rule-row>
                                    <td class="px-2 py-2 font-medium sticky right-0 z-10 min-w-[180px]" :class="darkMode ? 'bg-slate-900' : 'bg-white'">
                                        <div x-text="row.name"></div>
                                        <div class="text-xs font-mono text-slate-400" x-text="row.official_code || ''"></div>
                                        <span x-show="acRowDirty(row)" class="text-xs px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 font-semibold" x-text="row.isNew ? 'جديدة' : 'معدّلة'"></span>
                                        <template x-for="e in acLiveErrorsFor(row)" :key="e.path + e.code"><div class="text-xs text-rose-700 font-medium mt-1" x-text="acArabicize(e.message)"></div></template>
                                    </td>
                                    <template x-for="c in acRuleColumns()" :key="c.key">
                                        <td class="px-2 py-2 min-w-[110px]" :data-ac-cell="c.key">
                                            <template x-if="c.pct">
                                                <span class="inline-flex items-center gap-1" dir="ltr">
                                                    <input type="text" inputmode="decimal" :value="acPctOf(row, c.key)" @input="acSetPct(row, c.key, $event.target.value)" :disabled="!acEditable()"
                                                           class="w-16 px-2 py-1 rounded border text-xs font-mono disabled:opacity-70"
                                                           :class="[acCellError(row, c.key) ? 'border-rose-500 ring-1 ring-rose-400' : (darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300')]"
                                                           :aria-invalid="acCellError(row, c.key) ? 'true' : 'false'"><span class="text-slate-400">%</span>
                                                </span>
                                            </template>
                                            <template x-if="(c.type === 'num' || c.type === 'int') && !c.pct">
                                                <input type="text" inputmode="decimal" x-model="row.values[c.key]" :disabled="!acEditable()" dir="ltr"
                                                       class="w-24 px-2 py-1 rounded border text-xs font-mono disabled:opacity-70"
                                                       :class="[acCellError(row, c.key) ? 'border-rose-500 ring-1 ring-rose-400' : (darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300')]"
                                                       :aria-invalid="acCellError(row, c.key) ? 'true' : 'false'">
                                            </template>
                                            <template x-if="c.type === 'term'">
                                                <span>
                                                    <input type="text" inputmode="decimal" dir="ltr" x-show="acHasTerm(row, c)" :value="acTermCap(row, c)" @input="acSetTermCap(row, c, $event.target.value)" :disabled="!acEditable() || !acHasTerm(row, c)"
                                                           class="w-24 px-2 py-1 rounded border text-xs font-mono disabled:opacity-70"
                                                           :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                                                    <span x-show="!acHasTerm(row, c)" class="text-slate-400">—</span>
                                                </span>
                                            </template>
                                            <template x-if="c.type === 'bool'">
                                                <input type="checkbox" x-model="row.values[c.key]" :disabled="!acEditable()" class="rounded" :class="acCellError(row, c.key) ? 'ring-2 ring-rose-500' : ''">
                                            </template>
                                            <template x-if="c.type === 'enum'">
                                                <select x-model="row.values[c.key]" @change="acSchemeChanged(row, c)" :disabled="!acEditable()" class="px-1 py-1 rounded border text-xs disabled:opacity-70"
                                                        :class="[acCellError(row, c.key) ? 'border-rose-500 ring-1 ring-rose-400' : (darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300')]">
                                                    <option value="" x-show="c.nullable">—</option>
                                                    <template x-for="o in c.options" :key="o[0]"><option :value="o[0]" x-text="o[1]"></option></template>
                                                </select>
                                            </template>
                                            <div x-show="acCellError(row, c.key)" data-ac-cell-error class="text-xs text-rose-700 font-medium mt-1 max-w-[150px]" x-text="acCellError(row, c.key)"></div>
                                        </td>
                                    </template>
                                    <td class="px-2 py-2">
                                        <button type="button" @click="acToggleTerms(row)" class="px-2 py-1 rounded border text-xs font-medium whitespace-nowrap" :class="acTermsError(row).length ? 'border-rose-500 text-rose-700' : ''"
                                                x-text="(row.values.terms || []).length + ' فترة ' + (ac.ed.expanded === row.key ? '▲' : '▼')"></button>
                                    </td>
                                    <td class="px-2 py-2">
                                        <button type="button" x-show="acRowDirty(row)" @click="acRevertRow(row)" class="px-2 py-1 rounded border text-xs font-medium" x-text="row.isNew ? 'إزالة' : 'تراجع'"></button>
                                        @if($canEditRules)
                                        <button type="button" data-ac-write="rule-delete" x-show="acEditable() && !row.isNew && row.id && ac.ed.confirmDelete !== row.key" @click="acAskDeleteRule(row)" class="px-2 py-1 rounded border border-rose-300 text-rose-700 text-xs font-medium">حذف القاعدة</button>
                                        <span x-show="acEditable() && ac.ed.confirmDelete === row.key" x-cloak class="flex gap-1" data-ac-confirm="rule-delete">
                                            <button type="button" @click="acDeleteRule(row)" :disabled="ac.busy.editor" class="px-2 py-1 rounded bg-rose-600 text-white text-xs font-medium disabled:opacity-50">تأكيد حذف القاعدة</button>
                                            <button type="button" @click="acCancelDeleteRule()" class="px-2 py-1 rounded border text-xs font-medium">تراجع</button>
                                        </span>
                                        @endif
                                    </td>
                                </tr>
                            </template>
                            <tr x-show="!acRowsView().length"><td :colspan="acRuleColumns().length + 3" class="px-3 py-6 text-center text-slate-400 font-medium">لا توجد قواعد لهذا المستوى وصفة القيد في هذا الإصدار.</td></tr>
                        </tbody>
                    </table>
                </div>

                {{-- terms editor of the expanded row --}}
                <template x-for="row in acRowsView().filter(r => r.key === ac.ed.expanded)" :key="row.key">
                    <div class="p-4 rounded-xl border space-y-3" :class="darkMode ? 'border-slate-700 bg-slate-800/40' : 'border-slate-200 bg-slate-50'" data-ac-terms>
                        <h4 class="text-sm font-semibold" x-text="'فترات مقرر ' + row.name + ' (' + acTypeLabel(row.enrollment_type) + ')'"></h4>
                        <template x-for="m in acTermsError(row)" :key="m"><div class="text-xs text-rose-700 font-medium" x-text="m"></div></template>
                        <div class="overflow-x-auto">
                            <table class="text-xs text-right min-w-full">
                                <thead><tr><template x-for="f in acTermFields()" :key="f.key"><th class="px-2 py-1.5 font-semibold" x-text="f.label"></th></template><th></th></tr></thead>
                                <tbody>
                                    <template x-for="(t, i) in row.values.terms" :key="i">
                                        <tr>
                                            <template x-for="f in acTermFields()" :key="f.key">
                                                <td class="px-2 py-1">
                                                    <template x-if="f.type === 'enum'"><select x-model="t[f.key]" :disabled="!acEditable()" class="px-1 py-1 rounded border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"><template x-for="o in f.options" :key="o[0]"><option :value="o[0]" x-text="o[1]"></option></template></select></template>
                                                    <template x-if="f.type !== 'enum'"><input type="text" x-model="t[f.key]" :disabled="!acEditable()" dir="ltr" class="w-24 px-2 py-1 rounded border text-xs font-mono" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></template>
                                                </td>
                                            </template>
                                            <td class="px-2 py-1"><button type="button" x-show="acEditable()" @click="acRemoveTerm(row, i)" class="px-2 py-1 rounded border text-xs font-medium text-rose-700">حذف</button></td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                        <button type="button" x-show="acEditable()" @click="acAddTerm(row)" class="px-3 py-1.5 rounded-lg border text-xs font-medium">إضافة فترة</button>
                    </div>
                </template>

                @if($canEditRules)
                <div x-show="acEditable()" class="p-4 rounded-xl border flex flex-wrap items-end gap-3" :class="darkMode ? 'border-slate-700 bg-slate-800/40' : 'border-slate-200 bg-slate-50'" data-ac-add-rule>
                    <label class="text-xs font-medium space-y-1"><span>إضافة قاعدة لمقرر في المستوى المختار وصفة القيد المختارة</span>
                        <select x-model="ac.ed.newSubjectId" class="block px-3 py-2 rounded-lg border text-xs min-w-[240px]" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                            <option value="">— اختر المقرر —</option>
                            <template x-for="s in acAvailableSubjects()" :key="s.id"><option :value="s.id" x-text="s.name + (s.official_code ? ' (' + s.official_code + ')' : '')"></option></template>
                        </select></label>
                    <button type="button" data-ac-write="rule-add" @click="acAddRow()" class="px-4 py-2 rounded-lg border text-xs font-medium">إضافة صف</button>                </div>
                @endif
            </div>

            {{-- ============ POLICY FORM ============ --}}
            <div x-show="ac.ed.tab === 'policy'" x-cloak class="space-y-4" data-ac-policy>
                @include('dashboard.partials.academic_notice', ['screen' => 'policy'])
                <div x-show="ac.ed.policyErrors.length" x-cloak class="p-3 rounded-lg border border-rose-200 bg-rose-50 text-rose-800 text-xs space-y-1" data-ac-policy-errors>
                    <template x-for="m in ac.ed.policyErrors" :key="m"><div x-text="m"></div></template>
                </div>
                <div x-show="acPolicyTabErrors().length" x-cloak class="p-3 rounded-lg border border-amber-200 bg-amber-50 text-amber-900 text-xs space-y-1">
                    <template x-for="e in acPolicyTabErrors()" :key="e.path + e.code"><div><span x-text="acArabicize(e.message)"></span> <span class="text-xs text-slate-500" x-text="acPathLabel(e.path)"></span></div></template>
                </div>

                <fieldset :disabled="!acEditable()" class="space-y-5">
                    {{-- grade bands: only the lower bound is stored; "to" is computed from the next band --}}
                    <div class="p-4 rounded-xl border space-y-3" :class="darkMode ? 'border-slate-700' : 'border-slate-200'" data-ac-bands>
                        <h4 class="text-sm font-semibold">فئات التقدير (حدود دنيا بنقاط الأساس؛ 10000 = 100%)</h4>
                        <table class="text-xs text-right w-full">
                            <thead><tr><th class="px-2 py-1.5 font-semibold">المفتاح</th><th class="px-2 py-1.5 font-semibold">العنوان</th><th class="px-2 py-1.5 font-semibold">من (نقاط أساس)</th><th class="px-2 py-1.5 font-semibold">من %</th><th class="px-2 py-1.5 font-semibold">إلى (محسوب)</th><th></th></tr></thead>
                            <tbody>
                                <template x-for="b in acBands()" :key="b.index">
                                    <tr data-ac-band-row>
                                        <td class="px-2 py-1"><input type="text" x-model="b.band.key" dir="ltr" class="w-28 px-2 py-1 rounded border text-xs font-mono" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></td>
                                        <td class="px-2 py-1"><input type="text" x-model="b.band.label" maxlength="40" class="w-36 px-2 py-1 rounded border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></td>
                                        <td class="px-2 py-1"><input type="number" x-model.number="b.band.from_bp" min="0" max="10000" dir="ltr" class="w-24 px-2 py-1 rounded border text-xs font-mono" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></td>
                                        <td class="px-2 py-1 font-mono" x-text="acBp(b.band.from_bp)"></td>
                                        <td class="px-2 py-1 font-mono" data-ac-band-to x-text="b.to_bp === null ? '—' : (b.to_bp + ' (' + acBp(b.to_bp) + ')')"></td>
                                        <td class="px-2 py-1"><button type="button" x-show="acEditable()" @click="acRemoveBand(b.index)" class="px-2 py-1 rounded border text-xs font-medium text-rose-700">حذف</button></td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                        <button type="button" x-show="acEditable()" @click="acAddBand()" class="px-3 py-1.5 rounded-lg border text-xs font-medium">إضافة فئة</button>
                    </div>

                    {{-- expected totals per level (absence = no check) --}}
                    <div class="p-4 rounded-xl border space-y-3" :class="darkMode ? 'border-slate-700' : 'border-slate-200'" data-ac-expected-totals>
                        <h4 class="text-sm font-semibold">الإجمالي المتوقع لكبريات كل مستوى (اتركه فارغاً لعدم الفحص)</h4>
                        <div class="flex flex-wrap gap-3">
                            <template x-for="lv in @json(\App\Models\StudyYear::orderBy('level_order')->pluck('level_order')->values())" :key="lv"><label class="text-xs font-medium space-y-1"><span x-text="'المستوى ' + lv"></span>
                                <input type="number" min="1" :value="acExpectedTotal(lv)" @input="acSetExpectedTotal(lv, $event.target.value)" dir="ltr" class="block w-28 px-2 py-1 rounded border text-xs font-mono" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label></template>
                        </div>
                    </div>

                    {{-- appeals incl. the day-counting method (client decision C-3: chosen by the office, no default enforced in code) --}}
                    <div class="p-4 rounded-xl border space-y-3" :class="darkMode ? 'border-slate-700' : 'border-slate-200'" data-ac-appeals>
                        <h4 class="text-sm font-semibold">التظلمات</h4>
                        <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
                            <label class="text-xs font-medium space-y-1"><span>أقصى عدد مقررات للتظلم</span><input type="number" min="0" :value="acP('appeals.max_subjects')" @input="acSetP('appeals.max_subjects', $event.target.value, 'int')" dir="ltr" class="w-full px-2 py-1.5 rounded border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                            <label class="text-xs font-medium space-y-1"><span>مهلة التظلم (أيام)</span><input type="number" min="0" :value="acP('appeals.deadline_days')" @input="acSetP('appeals.deadline_days', $event.target.value, 'int')" dir="ltr" class="w-full px-2 py-1.5 rounded border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                            <label class="flex items-center gap-2 text-xs font-medium pt-5"><input type="checkbox" :checked="acP('appeals.failed_only') === true" @change="acSetP('appeals.failed_only', $event.target.checked, 'bool')" class="rounded"><span>للمقررات الراسبة فقط</span></label>
                            <label class="text-xs font-medium space-y-1"><span>طريقة احتساب أيام المهلة</span>
                                <select data-ac-day-counting :value="acP('appeals.day_counting')" @change="acSetP('appeals.day_counting', $event.target.value, 'enum')" class="w-full px-2 py-1.5 rounded border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                                    <option value="">— لم تُحدَّد بعد —</option>
                                    <option value="ANNOUNCEMENT_IS_DAY_1" :selected="acP('appeals.day_counting') === 'ANNOUNCEMENT_IS_DAY_1'">يوم الإعلان هو اليوم الأول</option>
                                    <option value="NEXT_DAY" :selected="acP('appeals.day_counting') === 'NEXT_DAY'">يبدأ العدّ من اليوم التالي للإعلان</option>
                                    <option value="WORKING_DAYS" :selected="acP('appeals.day_counting') === 'WORKING_DAYS'">أيام العمل فقط</option>
                                </select></label>
                        </div>
                        <p class="text-xs text-slate-500">اختيار طريقة العدّ قرار مكتب الدراسة والامتحانات لكل عام؛ لا يفرض النظام قيمة افتراضية.</p>
                    </div>

                    {{-- generic sections --}}
                    <template x-for="sec in acPolicySections()" :key="sec.title">
                        <div class="p-4 rounded-xl border space-y-3" :class="darkMode ? 'border-slate-700' : 'border-slate-200'" :data-ac-policy-section="sec.title">
                            <h4 class="text-sm font-semibold" x-text="sec.title"></h4>
                            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                                <template x-for="f in sec.fields" :key="f.path">
                                    <div class="text-xs font-medium space-y-1">
                                        <template x-if="f.type === 'bool'"><label class="flex items-center gap-2 pt-5"><input type="checkbox" :checked="acP(f.path) === true" @change="acSetP(f.path, $event.target.checked, 'bool')" class="rounded"><span x-text="f.label"></span></label></template>
                                        <template x-if="f.type === 'enum'"><label class="block space-y-1"><span x-text="f.label"></span>
                                            <select :value="acP(f.path)" @change="acSetP(f.path, $event.target.value, 'enum')" class="w-full px-2 py-1.5 rounded border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                                                <option value="">— لم تُحدَّد —</option>
                                                <template x-for="o in f.options" :key="o[0]"><option :value="o[0]" :selected="acP(f.path) === o[0]" x-text="o[1]"></option></template>
                                            </select></label></template>
                                        <template x-if="f.type === 'int' || f.type === 'intnull' || f.type === 'num'"><label class="block space-y-1"><span x-text="f.label"></span>
                                            <input type="number" min="0" step="any" :value="acP(f.path)" @input="acSetP(f.path, $event.target.value, f.type)" dir="ltr" class="w-full px-2 py-1.5 rounded border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                                            <span x-show="f.type === 'intnull'" class="text-xs text-slate-400 font-medium">فارغ = بلا حد</span></label></template>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </template>

                    {{-- central approval: which periods require it --}}
                    <div class="p-4 rounded-xl border space-y-3" :class="darkMode ? 'border-slate-700' : 'border-slate-200'" data-ac-central>
                        <h4 class="text-sm font-semibold">الفترات التي تتطلب اعتماداً مركزياً</h4>
                        <div class="flex flex-wrap gap-x-5 gap-y-2">
                            <template x-for="k in acPeriodKeys()" :key="k"><label class="flex items-center gap-2 text-xs font-medium"><input type="checkbox" :checked="acCentralHas(k)" @change="acCentralToggle(k, $event.target.checked)" class="rounded"><span x-text="acPeriodLabel(k)"></span></label></template>
                        </div>
                    </div>
                </fieldset>

                @if($canEditRules)
                <div x-show="acEditable()" class="p-4 rounded-xl border flex flex-wrap items-end gap-3" :class="darkMode ? 'border-slate-700 bg-slate-800/40' : 'border-slate-200 bg-slate-50'">
                    <label class="text-xs font-medium space-y-1 flex-1 min-w-[260px]"><span>سبب التعديل (اختياري، يُسجَّل في التدقيق)</span><input type="text" x-model="ac.ed.policyReason" maxlength="500" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                    <button type="button" data-ac-write="policy-save" @click="acSavePolicy()" :disabled="ac.busy.policy || !acPolicyDirty()" class="px-4 py-2 rounded-lg bg-emerald-600 text-white text-xs font-medium disabled:opacity-50">حفظ سياسة العام</button>
                </div>
                @endif
            </div>
        </div>
    </div>
</div>
