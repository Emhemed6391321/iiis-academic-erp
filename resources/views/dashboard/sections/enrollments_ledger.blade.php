{{-- 003 T114: yearly enrollment ledger, READ ONLY (enrollments.view). The ledger is written only by promotion, registration and the backfill; there is
     no write control on this screen. A branch user sees only their own branch (enforced by the server). Logic: public/js/academic-structure.js. --}}
<div x-show="currentSection === 'ac_enrollments'" x-cloak data-ac-screen="enrollments" class="space-y-6">
    <div class="p-6 md:p-8 rounded-xl border space-y-5" :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2]'">
        <div class="pb-4 border-b-[3px] border-double" :class="darkMode ? 'border-slate-700' : 'border-[#c9d1dc]'">
            <h3 class="text-xl md:text-2xl font-semibold mt-1" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">سجل القيد السنوي</h3>
            <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">قيد كل طالب في كل عام دراسي، للعرض فقط. لا يُعدَّل هذا السجل من هنا؛ يكتبه النظام عند التسجيل والترقية والتعبئة التاريخية.</p>
        </div>

@include('partials.page-guide', ['key' => 'dash.enrollments_ledger', 'steps' => [
    'اختر العام والمستوى وحالة القيد، وللمركز الفرع أيضاً؛ تُحفظ اختياراتك.',
    'ابحث باسم الطالب أو رقمه الأكاديمي في خانة البحث.',
    'لقيود طالب بعينه اكتب معرّفه الداخلي واضغط «عرض قيود الطالب»، ثم «العودة للقائمة العامة».',
    'القيود الملغاة تظهر بخانة «إظهار القيود الملغاة».',
    'تنقّل بين الصفحات بزري «السابق» و«التالي».',
], 'tips' => [
    'السجل للعرض فقط؛ يكتبه النظام عند التسجيل والترقية.',
]])

        @include('dashboard.partials.academic_notice', ['screen' => 'ledger'])

        <div class="flex flex-wrap gap-2.5 items-end" data-ac-ledger-filters>
            <label class="text-xs font-medium space-y-1"><span>بحث</span>
                <input type="search" x-model="ac.ledger.filters.q" @input.debounce.500ms="acLoadLedger(1)" data-ac-ledger-search placeholder="الاسم أو الرقم الأكاديمي" class="px-3 py-2 rounded-lg border text-xs w-56" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <label class="text-xs font-medium space-y-1" x-show="ac.ledger.years.length"><span>العام</span>
                <select x-model="ac.ledger.filters.year_id" @change="acLoadLedger(1)" class="px-3 py-2 rounded-lg border text-xs font-medium" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">كل الأعوام</option>
                    <template x-for="y in ac.ledger.years" :key="y.id"><option :value="y.id" x-text="y.name"></option></template>
                </select></label>
            <label class="text-xs font-medium space-y-1" x-show="ac.ledger.branches.length > 1"><span>الفرع</span>
                <select x-model="ac.ledger.filters.branch_id" @change="acLoadLedger(1)" class="px-3 py-2 rounded-lg border text-xs font-medium" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">كل الفروع</option>
                    <template x-for="b in ac.ledger.branches" :key="b.id"><option :value="b.id" x-text="b.name"></option></template>
                </select></label>
            <label class="text-xs font-medium space-y-1"><span>المستوى</span>
                <select x-model="ac.ledger.filters.level" @change="acLoadLedger(1)" class="px-3 py-2 rounded-lg border text-xs font-medium" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">كل المستويات</option>
                    <template x-for="sy in ac.studyYears" :key="sy.id"><option :value="String(sy.order)" x-text="sy.name"></option></template>
                </select></label>
            <label class="text-xs font-medium space-y-1"><span>حالة القيد</span>
                <select x-model="ac.ledger.filters.status" @change="acLoadLedger(1)" class="px-3 py-2 rounded-lg border text-xs font-medium" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">كل الحالات</option>
                    <template x-for="st in acEnrollStatuses()" :key="st.value"><option :value="st.value" x-text="st.label"></option></template>
                </select></label>
            <label class="flex items-center gap-2 text-xs font-medium pb-2"><input type="checkbox" x-model="ac.ledger.filters.include_voided" @change="acLoadLedger(1)" class="rounded"><span>إظهار القيود الملغاة</span></label>
        </div>

        <div class="flex flex-wrap gap-2.5 items-end" data-ac-ledger-student>
            <label class="text-xs font-medium space-y-1"><span>قيود طالب بعينه (معرّف الطالب الداخلي)</span>
                <input type="number" min="1" x-model="ac.ledger.studentId" @keydown.enter="acLoadStudentLedger()" class="px-3 py-2 rounded-lg border text-xs w-48" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <button type="button" data-ac-action="student-ledger" @click="acLoadStudentLedger()" :disabled="ac.busy.ledger" class="px-4 py-2 rounded-lg border text-xs font-medium disabled:opacity-50">عرض قيود الطالب</button>
            <button type="button" x-show="ac.ledger.studentRows !== null" @click="acLoadLedger(1)" class="px-4 py-2 rounded-lg border text-xs font-medium">العودة للقائمة العامة</button>
            @if(auth()->user() && auth()->user()->hasGlobalAccessScope())
            <button type="button" data-ac-action="ledger-review" @click="acLoadLedgerReview()" :disabled="ac.busy.ledger" class="px-4 py-2 rounded-lg border text-xs font-medium disabled:opacity-50 mr-auto">استثناءات التعبئة التاريخية (إدارة مركزية)</button>
            @endif
        </div>

        <div class="overflow-x-auto rounded-xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <table class="w-full text-xs text-right" data-ac-ledger-table>
                <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'">
                    <tr><th class="px-3 py-2.5 font-semibold">الطالب</th><th class="px-3 py-2.5 font-semibold">الرقم الأكاديمي</th><th class="px-3 py-2.5 font-semibold">العام</th><th class="px-3 py-2.5 font-semibold">المستوى</th><th class="px-3 py-2.5 font-semibold">صفة القيد</th><th class="px-3 py-2.5 font-semibold">حالة القيد</th><th class="px-3 py-2.5 font-semibold">رقم الجلوس</th><th class="px-3 py-2.5 font-semibold">المصدر</th><th class="px-3 py-2.5 font-semibold">ملاحظات</th></tr>
                </thead>
                <tbody>
                    <template x-for="r in (ac.ledger.studentRows !== null ? ac.ledger.studentRows : ac.ledger.rows)" :key="r.id">
                        <tr class="border-t" :class="[darkMode ? 'border-slate-800' : 'border-[#e8ebf2]', r.voided ? 'opacity-60' : '']" data-ac-ledger-row>
                            <td class="px-3 py-2.5 font-medium" x-text="acLedgerStudent(r)"></td>
                            <td class="px-3 py-2.5 font-mono" x-text="r.academic_number || '—'"></td>
                            <td class="px-3 py-2.5" x-text="r.academic_year || '—'"></td>
                            <td class="px-3 py-2.5" x-text="r.level || '—'"></td>
                            <td class="px-3 py-2.5" x-text="acTypeLabel(r.enrollment_type)"></td>
                            <td class="px-3 py-2.5"><span class="px-2 py-0.5 rounded-md text-xs font-semibold" :class="r.annual_status === 'ENROLLED' ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-700'" x-text="acEnrollStatusLabel(r.annual_status)"></span></td>
                            <td class="px-3 py-2.5 font-mono" x-text="r.seat_number || '—'"></td>
                            <td class="px-3 py-2.5" x-text="acEnrollSourceLabel(r.source)"></td>
                            <td class="px-3 py-2.5 text-xs">
                                <span x-show="r.voided" class="text-rose-700 font-medium" x-text="'ملغى' + (r.void_reason ? ': ' + r.void_reason : '')"></span>
                                <span x-show="r.is_exceptional_year" class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 font-semibold">عام استثنائي</span>
                            </td>
                        </tr>
                    </template>
                    <tr x-show="!(ac.ledger.studentRows !== null ? ac.ledger.studentRows : ac.ledger.rows).length && !ac.busy.ledger"><td colspan="9" class="px-3 py-8 text-center text-slate-400 font-medium">لا توجد قيود مطابقة.</td></tr>
                </tbody>
            </table>
        </div>

        <div class="flex items-center justify-between text-xs font-medium" x-show="ac.ledger.studentRows === null" data-ac-ledger-pager>
            <span x-text="'الإجمالي: ' + ac.ledger.meta.total + ' قيد · صفحة ' + ac.ledger.meta.current_page + ' من ' + ac.ledger.meta.last_page"></span>
            <div class="flex gap-2">
                <button type="button" @click="acLedgerPage(-1)" :disabled="ac.ledger.meta.current_page <= 1 || ac.busy.ledger" class="px-3 py-1.5 rounded-lg border disabled:opacity-40">السابق</button>
                <button type="button" @click="acLedgerPage(1)" :disabled="ac.ledger.meta.current_page >= ac.ledger.meta.last_page || ac.busy.ledger" class="px-3 py-1.5 rounded-lg border disabled:opacity-40">التالي</button>
            </div>
        </div>

        <div x-show="ac.ledger.review !== null" x-cloak data-ac-ledger-review class="space-y-2">
            <h4 class="text-sm font-semibold">استثناءات التعبئة التاريخية (طلاب تعذّر اشتقاق مستواهم أو فرعهم أو عامهم)</h4>
            <template x-for="item in (ac.ledger.review || [])" :key="item.id">
                <div class="p-3 rounded-lg border text-xs" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                    <div class="font-semibold" x-text="(item.entity_type || '') + ' #' + (item.entity_id || '')"></div>
                    <div class="text-slate-500" x-text="typeof item.detail === 'object' ? JSON.stringify(item.detail) : item.detail"></div>
                </div>
            </template>
            <p x-show="ac.ledger.review && !ac.ledger.review.length" class="text-center text-slate-400 font-medium text-xs py-4">لا توجد استثناءات مفتوحة.</p>
        </div>
    </div>
</div>
