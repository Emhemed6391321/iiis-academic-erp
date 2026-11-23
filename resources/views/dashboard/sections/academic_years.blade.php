{{-- 003 T045: academic years (lifecycle, editable Hijri/Gregorian labels, activate with confirm, close with reason). Logic: public/js/academic-structure.js. --}}
@php($acUser = auth()->user())
@php($canManageYears = $acUser && $acUser->hasPermission('academic_years.manage'))
<div x-show="currentSection === 'ac_years'" x-cloak data-ac-screen="years" class="space-y-6">
    <div class="p-6 md:p-8 rounded-[20px] border space-y-5" :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 pb-5 border-b" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <div>
                <span class="px-2.5 py-0.5 rounded-[6px] text-[10px] font-black bg-[#14268d]/10 text-[#14268d] dark:bg-blue-950/60 dark:text-blue-300 border border-blue-200 dark:border-blue-800">الأعوام والقواعد</span>
                <h3 class="text-xl md:text-2xl font-black tracking-tight mt-1" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">الأعوام الدراسية</h3>
                <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">دورة حياة العام (مسودة ← نشط ← مغلق) وتسميتاه الميلادية والهجرية. التسمية الهجرية المقترحة تُعرض بعلامة «مقترح» حتى يعتمدها مكتب الدراسة والامتحانات.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2.5">
                <label class="flex items-center gap-2 text-xs font-bold text-slate-600 dark:text-slate-300">
                    <input type="checkbox" x-model="ac.includeHistorical" @change="acSaveYearFilter()" class="rounded">
                    <span>عرض الأعوام التاريخية</span>
                </label>
                <button type="button" @click="acLoadYears()" class="px-3 py-2 rounded-xl border text-xs font-bold" :class="darkMode ? 'border-slate-700 bg-slate-800 text-slate-300' : 'border-[#e8ebf2] bg-[#f6f7fb] text-slate-600'">تحديث</button>
                @if($canManageYears)
                <button type="button" data-ac-write="year-create" @click="ac.newYear.open = !ac.newYear.open"
                        class="px-4 py-2.5 rounded-[12px] bg-gradient-to-r from-[#14268d] to-[#2b78a5] text-white text-xs font-bold hover:brightness-110">إضافة عام (مسودة)</button>
                @endif
            </div>
        </div>

@include('partials.page-guide', ['key' => 'dash.academic_years', 'steps' => [
    'اضغط «إضافة عام (مسودة)» وأدخل الرمز والاسم وتاريخي البداية والنهاية، ثم «حفظ العام كمسودة».',
    'للتصحيح: «تعديل البيانات» يغيّر الرمز والاسم والتواريخ، و«تعديل التسميات» يغيّر التسميتين الميلادية والهجرية؛ وكلاهما يطلب سبباً.',
    'حين يحين العام اضغط «تفعيل» وأكّد؛ يصير العام نشطاً ويُقفل العام النشط السابق.',
    'عند انتهاء العام اضغط «إغلاق» واكتب السبب (10 أحرف على الأقل).',
    '«حذف» يُرفض إن كان للعام قيود أو فترات أو قواعد.',
], 'tips' => [
    'الأعوام السابقة تظهر بخانة «عرض الأعوام التاريخية».',
    'استعمل البحث وفلتر الحالة لتضييق الجدول؛ يُحفظان لزيارتك القادمة.',
]])

        @include('dashboard.partials.academic_notice', ['screen' => 'years'])

        @if($canManageYears)
        <div x-show="ac.newYear.open" x-cloak data-ac-form="year-create" class="p-4 rounded-2xl border grid grid-cols-1 md:grid-cols-3 gap-3" :class="darkMode ? 'border-slate-700 bg-slate-800/50' : 'border-slate-200 bg-slate-50'">
            <label class="text-xs font-bold space-y-1"><span>الرمز *</span><input type="text" x-model="ac.newYear.code" maxlength="20" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <label class="text-xs font-bold space-y-1"><span>الاسم *</span><input type="text" x-model="ac.newYear.name" maxlength="100" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <label class="text-xs font-bold space-y-1"><span>ملاحظات</span><input type="text" x-model="ac.newYear.notes" maxlength="500" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <label class="text-xs font-bold space-y-1"><span>تاريخ البداية *</span><input type="date" x-model="ac.newYear.start_date" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <label class="text-xs font-bold space-y-1"><span>تاريخ النهاية *</span><input type="date" x-model="ac.newYear.end_date" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <div class="grid grid-cols-2 gap-3">
                <label class="text-xs font-bold space-y-1"><span>التسمية الميلادية</span><input type="text" x-model="ac.newYear.label_gregorian" maxlength="9" placeholder="مثال: 2026-2027" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <label class="text-xs font-bold space-y-1"><span>التسمية الهجرية</span><input type="text" x-model="ac.newYear.label_hijri" maxlength="9" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            </div>
            <div class="md:col-span-3 flex gap-2">
                <button type="button" @click="acCreateYear()" :disabled="ac.busy.years" class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold disabled:opacity-50">حفظ العام كمسودة</button>
                <button type="button" @click="ac.newYear.open = false" class="px-4 py-2 rounded-xl border text-xs font-bold">إلغاء</button>
            </div>
        </div>
        @endif

        {{-- overview: the active year first, then how many years are in each state --}}
        <div class="grid grid-cols-1 md:grid-cols-4 gap-3" data-ac-years-overview>
            <div class="md:col-span-2 p-4 rounded-2xl text-white bg-gradient-to-l from-[#2b78a5] to-[#14268d]">
                <div class="text-[11px] font-bold opacity-80">العام الدراسي الفعال</div>
                <template x-if="acActiveYear()">
                    <div>
                        <div class="text-xl font-black mt-1" x-text="acYearTitle(acActiveYear())"></div>
                        <div class="text-[11px] opacity-90 mt-1" x-text="'الرمز ' + acActiveYear().code + (acActiveYear().label_hijri ? ' · هجري ' + acActiveYear().label_hijri : '') + ' · من ' + (acActiveYear().start_date || '—') + ' إلى ' + (acActiveYear().end_date || '—')"></div>
                    </div>
                </template>
                <div x-show="!acActiveYear()" class="text-sm font-bold mt-1">لا يوجد عام فعال.</div>
            </div>
            <div class="p-4 rounded-2xl border text-center" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                <div class="text-2xl font-black text-amber-600" x-text="acYearCount('DRAFT')"></div>
                <div class="text-[11px] font-bold text-slate-500">مسودات</div>
            </div>
            <div class="p-4 rounded-2xl border text-center" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                <div class="text-2xl font-black text-slate-500" x-text="acYearCount('CLOSED')"></div>
                <div class="text-[11px] font-bold text-slate-500">أعوام مغلقة</div>
            </div>
        </div>

        <div class="flex flex-wrap gap-2.5 items-center" data-ac-year-filters>
            <input type="search" x-model="ac.yearFilter.q" @input="acSaveYearFilter()" placeholder="بحث بالاسم أو الرمز أو التسمية" class="px-3 py-2 rounded-lg border text-xs w-64" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
            <select x-model="ac.yearFilter.lifecycle" @change="acSaveYearFilter()" class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                <option value="">كل الحالات</option><option value="DRAFT">مسودة</option><option value="ACTIVE">نشط</option><option value="CLOSED">مغلق</option>
            </select>
        </div>

        <div class="overflow-x-auto rounded-2xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <table class="w-full text-xs text-right">
                <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'">
                    <tr>
                        <th class="px-3 py-2.5 font-black">العام</th>
                        <th class="px-3 py-2.5 font-black">الفترة</th>
                        <th class="px-3 py-2.5 font-black">الحالة</th>
                        <th class="px-3 py-2.5 font-black">التسمية الميلادية</th>
                        <th class="px-3 py-2.5 font-black">التسمية الهجرية</th>
                        <th class="px-3 py-2.5 font-black">إجراءات</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="y in acYearsShown()" :key="y.id">
                        <tr class="border-t" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'" data-ac-year-row>
                            <td class="px-3 py-2.5 font-bold"><span class="text-sm font-black" x-text="acYearTitle(y)"></span>
                                <span class="block text-[10px] text-slate-400 font-medium" x-text="'الاسم: ' + y.name + ' · الرمز: ' + y.code"></span>
                                <span x-show="y.is_historical" class="ml-1 px-1.5 py-0.5 rounded bg-slate-200 text-slate-700 text-[9px] font-black">تاريخي</span></td>
                            <td class="px-3 py-2.5" x-text="(y.start_date || '—') + ' ← ' + (y.end_date || '—')"></td>
                            <td class="px-3 py-2.5"><span class="px-2 py-0.5 rounded-full text-[10px] font-black"
                                :class="y.lifecycle === 'ACTIVE' ? 'bg-emerald-100 text-emerald-800' : (y.lifecycle === 'DRAFT' ? 'bg-amber-100 text-amber-800' : 'bg-slate-200 text-slate-700')" x-text="acLifecycleLabel(y.lifecycle)"></span></td>
                            <td class="px-3 py-2.5 font-mono" x-text="y.label_gregorian || '—'"></td>
                            <td class="px-3 py-2.5 font-mono"><span x-text="y.label_hijri || '—'"></span>
                                <span x-show="y.label_hijri && y.label_hijri_is_proposed" data-ac-proposed class="ml-1 px-1.5 py-0.5 rounded bg-sky-100 text-sky-800 text-[9px] font-black font-sans">مقترح</span></td>
                            <td class="px-3 py-2.5">
                                @if($canManageYears)
                                <div class="flex flex-wrap gap-1.5">
                                    <button type="button" data-ac-write="year-edit" x-show="!y.is_locked" @click="acStartEditYear(y)" class="px-2.5 py-1 rounded-lg bg-[#2b78a5] text-white text-[11px] font-bold">تعديل البيانات</button>
                                    <button type="button" data-ac-write="year-relabel" @click="ac.editYear.id = null; acStartRelabel(y)" class="px-2.5 py-1 rounded-lg border text-[11px] font-bold">تعديل التسميات</button>
                                    <button type="button" data-ac-write="year-activate" x-show="y.lifecycle === 'DRAFT'" @click="ac.activating.id = y.id" class="px-2.5 py-1 rounded-lg bg-emerald-600 text-white text-[11px] font-bold">تفعيل</button>
                                    <button type="button" data-ac-write="year-close" x-show="y.lifecycle !== 'CLOSED'" @click="ac.closing = { id: y.id, reason: '' }" class="px-2.5 py-1 rounded-lg bg-amber-600 text-white text-[11px] font-bold">إغلاق</button>
                                    <button type="button" data-ac-write="year-delete" @click="ac.deleting = { id: y.id, blockers: [] }" class="px-2.5 py-1 rounded-lg bg-rose-600 text-white text-[11px] font-bold">حذف</button>
                                </div>
                                @else
                                <span class="text-[11px] text-slate-400">عرض فقط</span>
                                @endif
                            </td>
                        </tr>
                    </template>
                    <tr x-show="!acYearsShown().length && !ac.busy.years"><td colspan="6" class="px-3 py-6 text-center text-slate-400 font-bold">لا توجد أعوام لعرضها.</td></tr>
                </tbody>
            </table>
        </div>

        @if($canManageYears)
        {{-- edit code, name, dates and notes (reason mandatory, recorded in the audit with both values) --}}
        <div x-show="ac.editYear.id" x-cloak data-ac-form="year-edit" class="p-4 rounded-2xl border space-y-3" :class="darkMode ? 'border-slate-700 bg-slate-800/50' : 'border-slate-200 bg-slate-50'">
            <h4 class="text-sm font-black">تعديل بيانات العام</h4>
            <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
                <label class="text-xs font-bold space-y-1"><span>الرمز *</span><input type="text" x-model="ac.editYear.code" maxlength="20" dir="ltr" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <label class="text-xs font-bold space-y-1"><span>الاسم *</span><input type="text" x-model="ac.editYear.name" maxlength="100" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <label class="text-xs font-bold space-y-1"><span>تاريخ البداية *</span><input type="date" x-model="ac.editYear.start_date" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <label class="text-xs font-bold space-y-1"><span>تاريخ النهاية *</span><input type="date" x-model="ac.editYear.end_date" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            </div>
            <div x-show="ac.editYear.is_current && acNumberDigits(ac.editYear.code) !== acNumberDigits(ac.editYear.original_code)" data-ac-number-warning class="p-3 rounded-xl text-xs font-bold bg-amber-100 text-amber-900 border border-amber-300">
                <span x-text="'تنبيه: رموز أرقام القيد الجديدة تُؤخذ من رمز العام الفعال. بعد هذا التعديل ستبدأ أرقام الطلاب الجدد بالخانتين ' + acNumberDigits(ac.editYear.code) + ' بدلاً من ' + acNumberDigits(ac.editYear.original_code) + '، ولن تتغير الأرقام الصادرة سابقاً.'"></span>
            </div>
            <label class="text-xs font-bold space-y-1 block"><span>ملاحظات</span><input type="text" x-model="ac.editYear.notes" maxlength="500" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <label class="text-xs font-bold space-y-1 block"><span>سبب التعديل * (يُسجَّل في سجل التدقيق)</span><input type="text" x-model="ac.editYear.reason" maxlength="500" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <div class="flex gap-2">
                <button type="button" @click="acSaveEditYear()" :disabled="ac.busy.years" class="px-4 py-2 rounded-xl bg-[#2b78a5] text-white text-xs font-bold">حفظ التعديل</button>
                <button type="button" @click="ac.editYear.id = null" class="px-4 py-2 rounded-xl border text-xs font-bold">إلغاء</button>
            </div>
        </div>

        {{-- relabel (reason mandatory, recorded in the audit with both values) --}}
        <div x-show="ac.relabel.id" x-cloak data-ac-form="year-relabel" class="p-4 rounded-2xl border space-y-3" :class="darkMode ? 'border-slate-700 bg-slate-800/50' : 'border-slate-200 bg-slate-50'">
            <h4 class="text-sm font-black">تعديل التسميتين الميلادية والهجرية</h4>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                <label class="text-xs font-bold space-y-1"><span>الميلادية</span><input type="text" x-model="ac.relabel.label_gregorian" maxlength="9" class="w-full px-3 py-2 rounded-lg border text-xs font-mono" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <label class="text-xs font-bold space-y-1"><span>الهجرية</span><input type="text" x-model="ac.relabel.label_hijri" maxlength="9" class="w-full px-3 py-2 rounded-lg border text-xs font-mono" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <label class="flex items-center gap-2 text-xs font-bold pt-5"><input type="checkbox" x-model="ac.relabel.label_hijri_is_proposed" class="rounded"><span>التسمية الهجرية مقترحة (غير معتمدة بعد)</span></label>
            </div>
            <label class="text-xs font-bold space-y-1 block"><span>سبب التعديل * (يُسجَّل في سجل التدقيق)</span><input type="text" x-model="ac.relabel.reason" maxlength="500" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <div class="flex gap-2">
                <button type="button" @click="acSaveRelabel()" :disabled="ac.busy.years" class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold disabled:opacity-50">حفظ التسميات</button>
                <button type="button" @click="ac.relabel.id = null" class="px-4 py-2 rounded-xl border text-xs font-bold">إلغاء</button>
            </div>
        </div>

        {{-- activate with explicit confirmation --}}
        <div x-show="ac.activating.id" x-cloak data-ac-form="year-activate" class="p-4 rounded-2xl border border-amber-300 bg-amber-50 dark:bg-amber-950/30 space-y-3">
            <h4 class="text-sm font-black text-amber-900 dark:text-amber-200">تأكيد تفعيل العام</h4>
            <p class="text-xs font-bold text-amber-900 dark:text-amber-200">سيصبح العام «<span x-text="acYearName(ac.activating.id)"></span>» هو العام النشط، ويُقفل العام النشط الحالي في عملية واحدة. هل تريد المتابعة؟</p>
            <div class="flex gap-2">
                <button type="button" @click="acConfirmActivate()" :disabled="ac.busy.years" class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold disabled:opacity-50">نعم، فعّل العام</button>
                <button type="button" @click="ac.activating.id = null" class="px-4 py-2 rounded-xl border text-xs font-bold">إلغاء</button>
            </div>
        </div>

        {{-- close with reason --}}
        <div x-show="ac.closing.id" x-cloak data-ac-form="year-close" class="p-4 rounded-2xl border space-y-3" :class="darkMode ? 'border-slate-700 bg-slate-800/50' : 'border-slate-200 bg-slate-50'">
            <h4 class="text-sm font-black">إغلاق العام «<span x-text="acYearName(ac.closing.id)"></span>»</h4>
            <label class="text-xs font-bold space-y-1 block"><span>سبب الإغلاق * (10 أحرف على الأقل)</span><input type="text" x-model="ac.closing.reason" maxlength="500" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <div class="flex gap-2">
                <button type="button" @click="acConfirmClose()" :disabled="ac.busy.years" class="px-4 py-2 rounded-xl bg-amber-600 text-white text-xs font-bold disabled:opacity-50">إغلاق العام</button>
                <button type="button" @click="ac.closing.id = null" class="px-4 py-2 rounded-xl border text-xs font-bold">إلغاء</button>
            </div>
        </div>

        {{-- delete: refused by the server whenever anything refers to the year; the blockers are listed --}}
        <div x-show="ac.deleting.id" x-cloak data-ac-form="year-delete" class="p-4 rounded-2xl border border-rose-300 bg-rose-50 dark:bg-rose-950/30 space-y-3">
            <h4 class="text-sm font-black text-rose-900 dark:text-rose-200">حذف العام «<span x-text="acYearName(ac.deleting.id)"></span>»</h4>
            <p class="text-xs font-bold text-rose-900 dark:text-rose-200">يُرفض الحذف دائماً إن وُجدت مراجع للعام (قيود، فترات، إصدارات قواعد...).</p>
            <ul x-show="ac.deleting.blockers.length" class="text-xs list-disc pr-5">
                <template x-for="b in ac.deleting.blockers" :key="b.key || b.table"><li x-text="(b.label || b.table) + ' — ' + b.count"></li></template>
            </ul>
            <div class="flex gap-2">
                <button type="button" @click="acConfirmDeleteYear()" :disabled="ac.busy.years" class="px-4 py-2 rounded-xl bg-rose-600 text-white text-xs font-bold disabled:opacity-50">تأكيد الحذف</button>
                <button type="button" @click="ac.deleting = { id: null, blockers: [] }" class="px-4 py-2 rounded-xl border text-xs font-bold">إلغاء</button>
            </div>
        </div>
        @endif
    </div>
</div>
