{{-- 003 T081: rule sets of a year, their versions and statuses, create / validate / publish / withdraw, compare, print. Logic: public/js/academic-structure.js.
     Publish and withdraw need rules.publish; creating a draft needs rules.edit; everything else is read-only (rules.view). --}}
@php($acUser = auth()->user())
@php($canEditRules = $acUser && $acUser->hasPermission('rules.edit'))
@php($canPublishRules = $acUser && $acUser->hasPermission('rules.publish'))
<div x-show="currentSection === 'ac_rulesets'" x-cloak data-ac-screen="rulesets" class="space-y-6">
    <div class="p-6 md:p-8 rounded-[20px] border space-y-5" :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 pb-5 border-b" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <div>
                <span class="px-2.5 py-0.5 rounded-[6px] text-[10px] font-black bg-[#14268d]/10 text-[#14268d] dark:bg-blue-950/60 dark:text-blue-300 border border-blue-200 dark:border-blue-800">الأعوام والقواعد</span>
                <h3 class="text-xl md:text-2xl font-black tracking-tight mt-1" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">قواعد الأعوام</h3>
                <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">كل عام له حزمة قواعد بإصدارات: المسودة تُحرَّر، المنشور لا يُعدَّل مباشرة، والمجمّد لا يتغير أبداً بعد الاعتماد المركزي.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2.5">
                @include('dashboard.partials.academic_year_picker', ['model' => 'ac.ruleSetYearId', 'onChange' => 'acLoadRuleSets()'])
                @if($canEditRules)
                <button type="button" data-ac-write="version-create" @click="ac.newVersion.open = !ac.newVersion.open" :disabled="!ac.ruleSetYearId"
                        class="px-4 py-2.5 rounded-[12px] bg-gradient-to-r from-[#14268d] to-[#2b78a5] text-white text-xs font-bold disabled:opacity-50">إنشاء إصدار جديد</button>
                @endif
            </div>
        </div>

@include('partials.page-guide', ['key' => 'dash.rule_sets', 'steps' => [
    'اختر العام الدراسي من أعلى الصفحة. إن لم توجد قواعد له اضغط «تنزيل القواعد الافتراضية»؛ تنزل مسودة قابلة للتعديل.',
    'لإصدار آخر اضغط «إنشاء إصدار جديد» (فارغ أو نسخ من إصدار موجود) واكتب السبب.',
    'اضغط «فتح للتحرير» لتعديل المسودة في «تعديل القواعد»؛ المقررات تُضاف من «المقررات والشُّعب».',
    'اضغط «تشغيل التحقق»؛ أي خطأ يمنع النشر.',
    'قبل «نشر» أكمل في «سياسة العام» طريقة احتساب أيام مهلة التظلم ومهلة التظلم ومعالجة الغياب بعذر وأدنى سن للانتساب.',
], 'tips' => [
    '«سحب إلى مسودة» يعيد المنشور للتعديل، ويُرفض للإصدار المجمّد أو المستعمل.',
    '«طباعة شاملة» تطبع قواعد الإصدار كلها.',
]])

        @include('dashboard.partials.academic_notice', ['screen' => 'rulesets'])

        @if($canEditRules)
        <div x-show="ac.newVersion.open" x-cloak data-ac-form="version-create" class="p-4 rounded-2xl border grid grid-cols-1 md:grid-cols-3 gap-3" :class="darkMode ? 'border-slate-700 bg-slate-800/50' : 'border-slate-200 bg-slate-50'">
            <label class="text-xs font-bold space-y-1"><span>طريقة الإنشاء</span>
                <select x-model="ac.newVersion.mode" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="blank">إصدار فارغ</option><option value="copy">نسخ من إصدار موجود</option>
                </select></label>
            <label class="text-xs font-bold space-y-1" x-show="ac.newVersion.mode === 'copy'"><span>الإصدار المنسوخ منه *</span>
                <select x-model="ac.newVersion.source_version_id" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">— اختر —</option>
                    <template x-for="v in acVersions()" :key="v.id"><option :value="v.id" x-text="acVersionLabel(v)"></option></template>
                </select></label>
            <label class="text-xs font-bold space-y-1"><span>سبب الإصدار <span x-show="acVersions().length">* (إلزامي بعد الإصدار الأول)</span></span><input type="text" x-model="ac.newVersion.reason" maxlength="500" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <div class="md:col-span-3 flex gap-2">
                <button type="button" @click="acCreateVersion()" :disabled="ac.busy.rulesets" class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold disabled:opacity-50">إنشاء المسودة</button>
                <button type="button" @click="ac.newVersion.open = false" class="px-4 py-2 rounded-xl border text-xs font-bold">إلغاء</button>
            </div>
        </div>
        @endif

        <div class="flex flex-wrap gap-2.5 items-center" data-ac-version-filters>
            <select x-model="ac.versionFilter.status" @change="acSaveVersionFilter()" class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                <option value="">كل الحالات</option><option value="DRAFT">مسودة</option><option value="PUBLISHED">منشور</option>
            </select>
        </div>

        <div class="overflow-x-auto rounded-2xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <table class="w-full text-xs text-right">
                <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'">
                    <tr><th class="px-3 py-2.5 font-black">الإصدار</th><th class="px-3 py-2.5 font-black">الحالة</th><th class="px-3 py-2.5 font-black">سبب الإصدار</th><th class="px-3 py-2.5 font-black">تاريخ النشر</th><th class="px-3 py-2.5 font-black">بصمة المحتوى</th><th class="px-3 py-2.5 font-black">إجراءات</th></tr>
                </thead>
                <tbody>
                    <template x-for="v in acVersionsShown()" :key="v.id">
                        <tr class="border-t" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'" data-ac-version-row>
                            <td class="px-3 py-2.5 font-black" x-text="'الإصدار ' + v.version_no"></td>
                            <td class="px-3 py-2.5"><span class="px-2 py-0.5 rounded-full text-[10px] font-black"
                                :class="v.status === 'PUBLISHED' ? 'bg-emerald-100 text-emerald-800' : (v.status === 'DRAFT' ? 'bg-amber-100 text-amber-800' : 'bg-sky-100 text-sky-800')" x-text="acStatusLabel(v.status)"></span></td>
                            <td class="px-3 py-2.5" x-text="v.change_reason || '—'"></td>
                            <td class="px-3 py-2.5 font-mono" x-text="v.published_at ? String(v.published_at).slice(0, 16).replace('T', ' ') : '—'"></td>
                            <td class="px-3 py-2.5 font-mono text-[10px]" x-text="v.content_hash ? String(v.content_hash).slice(0, 12) : '—'"></td>
                            <td class="px-3 py-2.5">
                                <div class="flex flex-wrap gap-1.5">
                                    <button type="button" @click="acOpenInEditor(v.id)" data-ac-action="open-editor" class="px-2.5 py-1 rounded-lg border text-[11px] font-bold" x-text="v.status === 'DRAFT' && hasPermission('rules.edit') ? 'فتح للتحرير' : 'فتح للعرض'"></button>
                                    <button type="button" @click="acValidateVersion(v.id)" data-ac-action="validate" class="px-2.5 py-1 rounded-lg border text-[11px] font-bold">تشغيل التحقق</button>
                                    <a :href="acPrintUrl(v.id)" target="_blank" rel="noopener" data-ac-action="print" class="px-2.5 py-1 rounded-lg border text-[11px] font-bold">طباعة شاملة</a>
                                    @if($canPublishRules)
                                    <button type="button" data-ac-write="version-publish" x-show="v.status === 'DRAFT'" @click="ac.publishing.id = v.id" class="px-2.5 py-1 rounded-lg bg-emerald-600 text-white text-[11px] font-bold">نشر</button>
                                    <button type="button" data-ac-write="version-withdraw" x-show="v.status === 'PUBLISHED'" @click="ac.withdrawForm = { id: v.id, reason: '' }" class="px-2.5 py-1 rounded-lg bg-amber-600 text-white text-[11px] font-bold">سحب إلى مسودة</button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    </template>
                    <tr x-show="acVersions().length && !acVersionsShown().length"><td colspan="6" class="px-3 py-6 text-center text-slate-400 font-bold">لا توجد إصدارات بهذه الحالة.</td></tr>
                    <tr x-show="!acVersions().length && !ac.busy.rulesets"><td colspan="6" class="px-3 py-6 text-center text-slate-400 font-bold">
                        <div>لا توجد قواعد لهذا العام بعد.</div>
                        <button type="button" data-ac-write="default-rules" x-show="ac.ruleSetYearId && hasPermission('rules.edit') && !acYearClosed(ac.ruleSetYearId)" @click="acInstallDefaultRules()" :disabled="ac.busy.rulesets"
                            class="mt-3 px-4 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold disabled:opacity-50">تنزيل القواعد الافتراضية</button>
                        <div class="mt-2 text-[11px] font-normal" x-show="ac.ruleSetYearId && hasPermission('rules.edit')">تُنزَّل كمسودة يمكن تعديلها قبل النشر.</div>
                    </td></tr>
                </tbody>
            </table>
        </div>

        @if($canPublishRules)
        <div x-show="ac.publishing.id" x-cloak data-ac-form="version-publish" class="p-4 rounded-2xl border border-emerald-300 bg-emerald-50 dark:bg-emerald-950/30 space-y-3">
            <p class="text-xs font-bold text-emerald-900 dark:text-emerald-200">سيُنشر الإصدار بعد التحقق منه؛ أي خطأ يمنع النشر ويُعرض أدناه. بعد النشر لا يُعدَّل الإصدار مباشرة. هل تريد المتابعة؟</p>
            <div class="flex gap-2">
                <button type="button" @click="acConfirmPublish()" :disabled="ac.busy.rulesets" class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold disabled:opacity-50">نعم، انشر الإصدار</button>
                <button type="button" @click="ac.publishing.id = null" class="px-4 py-2 rounded-xl border text-xs font-bold">إلغاء</button>
            </div>
        </div>
        <div x-show="ac.withdrawForm.id" x-cloak data-ac-form="version-withdraw" class="p-4 rounded-2xl border border-amber-300 bg-amber-50 dark:bg-amber-950/30 space-y-3">
            <label class="text-xs font-bold space-y-1 block"><span>سبب السحب * (5 أحرف على الأقل، يُسجَّل في التدقيق). يُرفض السحب للإصدار المجمّد أو المستعمل.</span><input type="text" x-model="ac.withdrawForm.reason" maxlength="500" class="w-full px-3 py-2 rounded-lg border text-xs bg-white"></label>
            <div class="flex gap-2">
                <button type="button" @click="acConfirmWithdraw()" :disabled="ac.busy.rulesets" class="px-4 py-2 rounded-xl bg-amber-600 text-white text-xs font-bold disabled:opacity-50">سحب الإصدار</button>
                <button type="button" @click="ac.withdrawForm = { id: null, reason: '' }" class="px-4 py-2 rounded-xl border text-xs font-bold">إلغاء</button>
            </div>
        </div>
        @endif

        {{-- validation findings (live validator output; ERROR blocks publishing) --}}
        <div x-show="ac.validation.versionId" x-cloak data-ac-validation class="p-4 rounded-2xl border space-y-2" :class="darkMode ? 'border-slate-700' : 'border-slate-200'">
            <h4 class="text-sm font-black">نتيجة التحقق من الإصدار</h4>
            <ul class="text-xs space-y-1">
                <template x-for="e in ac.validation.errors" :key="e.path + e.code"><li class="text-rose-700 dark:text-rose-300"><span class="font-black">خطأ:</span> <span x-text="acArabicize(e.message)"></span> <span class="text-[10px] text-slate-400" x-text="acPathLabel(e.path)"></span></li></template>
                <template x-for="w in ac.validation.warnings" :key="w.path + w.code"><li class="text-amber-700 dark:text-amber-300"><span class="font-black">تنبيه:</span> <span x-text="acArabicize(w.message)"></span> <span class="text-[10px] text-slate-400" x-text="acPathLabel(w.path)"></span></li></template>
            </ul>
        </div>

        @include('dashboard.sections.rule_compare')
    </div>
</div>
