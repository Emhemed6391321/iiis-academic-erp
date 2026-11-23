{{-- 003 T064: the ten assessment periods of a year and the per-branch extensions. Logic: public/js/academic-structure.js. --}}
@php($acUser = auth()->user())
@php($canManagePeriods = $acUser && $acUser->hasPermission('periods.manage'))
@php($canExtend = $acUser && $acUser->hasPermission('periods.manage|windows.grant_exception'))
<div x-show="currentSection === 'ac_periods'" x-cloak data-ac-screen="periods" class="space-y-6">
    <div class="p-6 md:p-8 rounded-[20px] border space-y-5" :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 pb-5 border-b" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <div>
                <span class="px-2.5 py-0.5 rounded-[6px] text-[10px] font-black bg-[#14268d]/10 text-[#14268d] dark:bg-blue-950/60 dark:text-blue-300 border border-blue-200 dark:border-blue-800">الأعوام والقواعد</span>
                <h3 class="text-xl md:text-2xl font-black tracking-tight mt-1" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">فترات التقييم</h3>
                <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">تواريخ فتح وإغلاق كل فترة لكل عام، والمستويات التي تسري عليها. لا تُفعَّل فترة غير التسجيل قبل وجود إصدار قواعد منشور للعام.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2.5">
                @include('dashboard.partials.academic_year_picker', ['model' => 'ac.periodsYearId', 'onChange' => 'acLoadPeriods()'])
            </div>
        </div>

@include('partials.page-guide', ['key' => 'dash.assessment_periods', 'steps' => [
    'اختر العام الدراسي من أعلى الصفحة؛ يبقى اختيارك محفوظاً.',
    'في صف كل فترة عدّل تاريخ الفتح والإغلاق والمستويات وخانة «مفعّلة»، ثم اضغط «حفظ الفترة».',
    'لفرع تأخر موعده اضغط «تمديد لفرع» بعد حفظ الفترة، واختر الفرع والتاريخ واكتب السبب؛ و«سحب التمديد» يلغيه.',
    'لعام جديد اختر العام المصدر في «نسخ التواريخ من عام» ثم «نسخ (دون تفعيل أي فترة)».',
    'للتأكد من إتاحة فترة اختر الفترة والفرع والمستوى والوقت ثم «فحص».',
], 'tips' => [
    'لا تُفعَّل فترة غير التسجيل قبل وجود إصدار قواعد منشور للعام.',
    'العام المغلق للعرض فقط.',
]])

        @include('dashboard.partials.academic_notice', ['screen' => 'periods'])

        <div class="flex flex-wrap gap-2.5 items-center" data-ac-period-filters>
            <input type="search" x-model="ac.periodFilter.q" @input="acSavePeriodFilter()" placeholder="بحث باسم الفترة" class="px-3 py-2 rounded-lg border text-xs w-56" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
            <select x-model="ac.periodFilter.active" @change="acSavePeriodFilter()" class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                <option value="">كل الفترات</option><option value="on">المفعّلة فقط</option><option value="off">غير المفعّلة فقط</option>
            </select>
        </div>

        <div class="overflow-x-auto rounded-2xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <table class="w-full text-xs text-right">
                <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'">
                    <tr><th class="px-3 py-2.5 font-black">الفترة</th><th class="px-3 py-2.5 font-black">الفتح</th><th class="px-3 py-2.5 font-black">الإغلاق</th><th class="px-3 py-2.5 font-black">المستويات</th><th class="px-3 py-2.5 font-black">مفعّلة</th><th class="px-3 py-2.5 font-black">التمديدات</th><th class="px-3 py-2.5 font-black">إجراءات</th></tr>
                </thead>
                <tbody>
                    <template x-for="p in acPeriodsShown()" :key="p.period_key">
                        <tr class="border-t align-top" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'" data-ac-period-row>
                            <td class="px-3 py-2.5 font-bold"><span x-text="acPeriodLabel(p.period_key)"></span><div class="text-[9px] font-mono font-normal text-slate-300 dark:text-slate-600" dir="ltr" data-ac-period-key x-text="p.period_key"></div></td>
                            <template x-if="ac.periodDraft[p.period_key]">
                                <td class="px-3 py-2.5">
                                    @if($canManagePeriods)
                                    <input type="datetime-local" :disabled="acYearClosed(ac.periodsYearId)" x-model="ac.periodDraft[p.period_key].start_at" class="px-2 py-1 rounded border text-[11px]" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                                    @else
                                    <span x-text="ac.periodDraft[p.period_key].start_at ? ac.periodDraft[p.period_key].start_at.replace('T', ' ') : '—'"></span>
                                    @endif
                                </td>
                            </template>
                            <template x-if="ac.periodDraft[p.period_key]">
                                <td class="px-3 py-2.5">
                                    @if($canManagePeriods)
                                    <input type="datetime-local" :disabled="acYearClosed(ac.periodsYearId)" x-model="ac.periodDraft[p.period_key].end_at" class="px-2 py-1 rounded border text-[11px]" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                                    @else
                                    <span x-text="ac.periodDraft[p.period_key].end_at ? ac.periodDraft[p.period_key].end_at.replace('T', ' ') : '—'"></span>
                                    @endif
                                </td>
                            </template>
                            <template x-if="ac.periodDraft[p.period_key]">
                                <td class="px-3 py-2.5">
                                    @if($canManagePeriods)
                                    <select :disabled="acYearClosed(ac.periodsYearId)" x-model="ac.periodDraft[p.period_key].level_scope" class="px-2 py-1 rounded border text-[11px]" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                                        <template x-for="s in acLevelScopes()" :key="s.value"><option :value="s.value" x-text="s.label"></option></template>
                                    </select>
                                    @else
                                    <span x-text="acScopeLabel(p.level_scope)"></span>
                                    @endif
                                </td>
                            </template>
                            <template x-if="ac.periodDraft[p.period_key]">
                                <td class="px-3 py-2.5">
                                    @if($canManagePeriods)
                                    <input type="checkbox" :disabled="acYearClosed(ac.periodsYearId)" x-model="ac.periodDraft[p.period_key].is_active" class="rounded">
                                    @else
                                    <span x-text="p.is_active ? 'نعم' : 'لا'"></span>
                                    @endif
                                </td>
                            </template>
                            <td class="px-3 py-2.5 space-y-1.5 min-w-[220px]">
                                <template x-for="e in p.extensions" :key="e.id">
                                    <div class="p-2 rounded-lg border text-[11px]" :class="darkMode ? 'border-slate-700' : 'border-slate-200'" data-ac-extension-row>
                                        <div class="font-bold" x-text="acBranchName(e.branch_id) + ' — حتى ' + String(e.extended_until).slice(0, 16).replace('T', ' ')"></div>
                                        <div class="text-slate-500" x-text="e.reason"></div>
                                        @if($canExtend)
                                        <button type="button" data-ac-write="extension-revoke" x-show="!acYearClosed(ac.periodsYearId)" @click="acStartRevoke(e)" class="mt-1 px-2 py-0.5 rounded border text-[10px] font-bold text-rose-700">سحب التمديد</button>
                                        @endif
                                    </div>
                                </template>
                                <span x-show="!p.extensions.length" class="text-slate-400">لا تمديدات</span>
                            </td>
                            <td class="px-3 py-2.5">
                                <div class="flex flex-col gap-1.5">
                                    @if($canManagePeriods)
                                    <button type="button" data-ac-write="period-save" x-show="!acYearClosed(ac.periodsYearId)" @click="acSavePeriod(p)" :disabled="ac.busy.periods" class="px-2.5 py-1 rounded-lg bg-emerald-600 text-white text-[11px] font-bold disabled:opacity-50">حفظ الفترة</button>
                                    @endif
                                    @if($canExtend)
                                    <button type="button" data-ac-write="extension-create" x-show="!acYearClosed(ac.periodsYearId)" @click="acStartExtension(p)" :disabled="!p.id" :title="p.id ? '' : 'احفظ الفترة أولاً'" class="px-2.5 py-1 rounded-lg border text-[11px] font-bold disabled:opacity-40">تمديد لفرع</button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    </template>
                    <tr x-show="!ac.periods.length && !ac.busy.periods"><td colspan="7" class="px-3 py-6 text-center text-slate-400 font-bold">اختر عاماً لعرض فتراته.</td></tr>
                </tbody>
            </table>
        </div>

        @if($canExtend)
        <div x-show="ac.extForm.windowId" x-cloak data-ac-form="extension-create" class="p-4 rounded-2xl border grid grid-cols-1 md:grid-cols-4 gap-3" :class="darkMode ? 'border-slate-700 bg-slate-800/50' : 'border-slate-200 bg-slate-50'">
            <label class="text-xs font-bold space-y-1"><span>الفرع *</span>
                <select x-model="ac.extForm.branch_id" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">— اختر الفرع —</option>
                    <template x-for="b in ac.branches" :key="b.id"><option :value="b.id" x-text="b.name"></option></template>
                </select></label>
            <label class="text-xs font-bold space-y-1"><span>التمديد حتى *</span><input type="datetime-local" x-model="ac.extForm.extended_until" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <label class="text-xs font-bold space-y-1 md:col-span-2"><span>السبب * (5 أحرف على الأقل)</span><input type="text" x-model="ac.extForm.reason" maxlength="500" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <p x-show="!ac.branches.length" class="md:col-span-4 text-[11px] text-amber-700 font-bold">تعذر تحميل قائمة الفروع (تتطلب صلاحية عرض الفروع)؛ لا يمكن اختيار فرع.</p>
            <div class="md:col-span-4 flex gap-2">
                <button type="button" @click="acSaveExtension()" :disabled="ac.busy.periods" class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold disabled:opacity-50">حفظ التمديد</button>
                <button type="button" @click="ac.extForm.windowId = null" class="px-4 py-2 rounded-xl border text-xs font-bold">إلغاء</button>
            </div>
        </div>
        <div x-show="ac.revokeForm.id" x-cloak data-ac-form="extension-revoke" class="p-4 rounded-2xl border border-rose-300 bg-rose-50 dark:bg-rose-950/30 space-y-3">
            <label class="text-xs font-bold space-y-1 block"><span>سبب سحب التمديد * (5 أحرف على الأقل)</span><input type="text" x-model="ac.revokeForm.reason" maxlength="500" class="w-full px-3 py-2 rounded-lg border text-xs bg-white"></label>
            <div class="flex gap-2">
                <button type="button" @click="acConfirmRevoke()" :disabled="ac.busy.periods" class="px-4 py-2 rounded-xl bg-rose-600 text-white text-xs font-bold disabled:opacity-50">سحب التمديد</button>
                <button type="button" @click="ac.revokeForm = { id: null, reason: '' }" class="px-4 py-2 rounded-xl border text-xs font-bold">إلغاء</button>
            </div>
        </div>
        @endif

        @if($canManagePeriods)
        <div data-ac-form="periods-copy" x-show="!acYearClosed(ac.periodsYearId)" class="p-4 rounded-2xl border grid grid-cols-1 md:grid-cols-4 gap-3 items-end" :class="darkMode ? 'border-slate-700 bg-slate-800/50' : 'border-slate-200 bg-slate-50'">
            <label class="text-xs font-bold space-y-1"><span>نسخ التواريخ من عام</span>
                <select x-model="ac.copyForm.source_year_id" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">— اختر —</option>
                    <template x-for="y in ac.years.filter(x => String(x.id) !== String(ac.periodsYearId))" :key="y.id"><option :value="y.id" x-text="y.name"></option></template>
                </select></label>
            <label class="text-xs font-bold space-y-1"><span>إزاحة بالسنوات</span><input type="number" x-model="ac.copyForm.shift_years" min="-10" max="10" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <button type="button" data-ac-write="periods-copy" @click="acCopyPeriods()" :disabled="ac.busy.periods || !ac.periodsYearId" class="px-4 py-2 rounded-xl border text-xs font-bold disabled:opacity-50">نسخ (دون تفعيل أي فترة)</button>
        </div>
        @endif

        @include('dashboard.partials.deadline_alerts_form')

        <div data-ac-form="availability" class="p-4 rounded-2xl border grid grid-cols-1 md:grid-cols-5 gap-3 items-end" :class="darkMode ? 'border-slate-700 bg-slate-800/50' : 'border-slate-200 bg-slate-50'">
            <label class="text-xs font-bold space-y-1"><span>فحص إتاحة فترة</span>
                <select x-model="ac.availability.period_key" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">— اختر —</option>
                    <template x-for="k in acPeriodKeys()" :key="k"><option :value="k" x-text="acPeriodLabel(k)"></option></template>
                </select></label>
            <label class="text-xs font-bold space-y-1"><span>الفرع</span>
                <select x-model="ac.availability.branch_id" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">— الفرع الحالي / المركز —</option>
                    <template x-for="b in ac.branches" :key="b.id"><option :value="b.id" x-text="b.name"></option></template>
                </select></label>
            <label class="text-xs font-bold space-y-1"><span>المستوى</span><input type="number" min="1" max="{{ max(1, (int) \App\Models\StudyYear::max('level_order')) }}" x-model="ac.availability.level" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <label class="text-xs font-bold space-y-1"><span>في وقت</span><input type="datetime-local" x-model="ac.availability.at" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <button type="button" @click="acCheckAvailability()" :disabled="ac.busy.periods || !ac.periodsYearId" class="px-4 py-2 rounded-xl border text-xs font-bold disabled:opacity-50">فحص</button>
            <p x-show="ac.availability.result" class="md:col-span-5 text-xs font-bold" :class="ac.availability.result && ac.availability.result.open ? 'text-emerald-700' : 'text-rose-700'"
               x-text="ac.availability.result ? (ac.availability.result.open ? 'الفترة مفتوحة' : 'الفترة مغلقة') + (ac.availability.result.reason_code ? ' — السبب: ' + acReasonLabel(ac.availability.result.reason_code) : '') : ''"></p>
        </div>
    </div>
</div>
