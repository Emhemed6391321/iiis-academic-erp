{{-- 006 T037: issue an official document (pass forms first). Rendered only for a user holding a documents.issue_* permission while the module is open.
     Self-contained Alpine scope: logic lives in official_documents_script.blade.php (officialDocumentsScreen). --}}
<div x-show="currentSection === 'official_documents'" x-cloak data-od-screen="issue" class="space-y-6" x-data="officialDocumentsScreen()">
    <div class="p-6 md:p-8 rounded-[20px] border space-y-5" :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="pb-5 border-b" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <span class="px-2.5 py-0.5 rounded-[6px] text-[10px] font-black bg-[#14268d]/10 text-[#14268d] dark:bg-blue-950/60 dark:text-blue-300 border border-blue-200 dark:border-blue-800">الوثائق الرسمية</span>
            <h3 class="text-xl md:text-2xl font-black tracking-tight mt-1" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">إصدار وثيقة رسمية</h3>
            <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">تُصدر الوثيقة برقم تسلسلي ورمز QR للتحقق، وتُحفظ نسختها في الأرشيف. لا تصدر استمارة النجاح قبل الاعتماد المركزي للنتائج.</p>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
            <label class="text-xs font-bold space-y-1 md:col-span-2"><span>البحث عن الطالب (الاسم أو الرقم الأكاديمي)</span>
                <input type="text" data-od-search x-model="query" @keydown.enter.prevent="searchStudents()" placeholder="اكتب جزءاً من الاسم ثم اضغط بحث" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <div class="flex items-end"><button type="button" data-od-action="search" @click="searchStudents()" :disabled="busy" class="px-4 py-2 rounded-xl border text-xs font-bold disabled:opacity-50">بحث</button></div>
        </div>

        <div x-show="students.length" class="overflow-x-auto rounded-2xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <table class="w-full text-xs text-right" data-od-students>
                <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'"><tr><th class="px-3 py-2.5 font-black">الطالب</th><th class="px-3 py-2.5 font-black">الرقم الأكاديمي</th><th class="px-3 py-2.5 font-black"></th></tr></thead>
                <tbody>
                    <template x-for="s in students" :key="s.id">
                        <tr class="border-t" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                            <td class="px-3 py-2.5 font-bold" x-text="s.full_name"></td>
                            <td class="px-3 py-2.5 font-mono" x-text="s.academic_number || '—'"></td>
                            <td class="px-3 py-2.5"><button type="button" class="px-3 py-1 rounded-lg border text-[11px] font-bold" @click="pick(s)">اختيار</button></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <div x-show="student" class="space-y-3" data-od-form>
            <div class="text-sm font-black" x-text="student ? ('الطالب المختار: ' + student.full_name) : ''"></div>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                <label class="text-xs font-bold space-y-1"><span>نوع الوثيقة</span>
                    <select x-model="documentType" @change="preflight()" data-od-type class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                        <option value="">اختر النوع</option>
                        <template x-for="t in types" :key="t.code"><option :value="t.code" x-text="t.name"></option></template>
                    </select></label>
                <label class="text-xs font-bold space-y-1"><span>الدور</span>
                    <select x-model="round" @change="preflight()" class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                        <option value="FIRST">الدور الأول</option>
                        <option value="SECOND">الدور الثاني</option>
                    </select></label>
            </div>

            <div x-show="reasons.length" class="rounded-xl border border-rose-300 bg-rose-50 text-rose-800 p-3 text-xs font-bold space-y-1" data-od-reasons>
                <template x-for="r in reasons" :key="r.gate"><div x-text="r.message"></div></template>
            </div>
            <div x-show="checked && !reasons.length" class="rounded-xl border border-emerald-300 bg-emerald-50 text-emerald-800 p-3 text-xs font-bold" data-od-ready>الوثيقة جاهزة للإصدار.</div>

            <div class="flex flex-wrap gap-2.5">
                <button type="button" data-od-action="issue" @click="issue()" :disabled="busy || !documentType || reasons.length > 0" class="px-5 py-2 rounded-xl bg-[#14268d] text-white text-xs font-bold disabled:opacity-50">إصدار الوثيقة</button>
            </div>

            <div x-show="issued" class="rounded-xl border border-blue-300 bg-blue-50 text-blue-900 p-3 text-xs font-bold space-y-2" data-od-result>
                <div>تم الإصدار. الرقم التسلسلي: <span class="font-mono" x-text="issued ? issued.serial_label : ''"></span></div>
                <div x-show="issued && issued.status === 'PENDING_CENTRAL'">بانتظار الاعتماد المركزي قبل أن تصبح الوثيقة سارية.</div>
                <a x-show="issued" :href="issued ? issued.download_url : '#'" target="_blank" rel="noopener" class="inline-block px-4 py-1.5 rounded-lg border border-blue-400 text-[11px] font-black">عرض الوثيقة للطباعة</a>
            </div>
        </div>

        <div x-show="message" class="text-xs font-bold text-rose-700" data-od-message x-text="message"></div>
    </div>
</div>
