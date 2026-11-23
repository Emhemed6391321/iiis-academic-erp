{{-- 006 T037: issue an official document (pass forms first). Rendered only for a user holding a documents.issue_* permission while the module is open.
     Self-contained Alpine scope: logic lives in official_documents_script.blade.php (officialDocumentsScreen). --}}
<div x-show="currentSection === 'official_documents'" x-cloak data-od-screen="issue" class="space-y-6" x-data="officialDocumentsScreen()">
    @if(auth()->user()->hasPermission('documents.issue_branch|documents.issue_central'))
    @include('partials.page-guide', ['key' => 'dash.official_documents', 'steps' => [
        'اكتب جزءاً من اسم الطالب أو رقمه الأكاديمي ثم «بحث»، واضغط «اختيار» بجانب الطالب.',
        'اختر نوع الوثيقة والدور؛ إن ظهرت أسباب المنع أصلحها أولاً.',
        'حين تظهر «الوثيقة جاهزة للإصدار.» اضغط «إصدار الوثيقة» ثم «عرض الوثيقة للطباعة».',
        'لعدد كبير من الطلاب استعمل «إصدار بالجملة»: اختر النوع والعام والمرحلة ثم «عرض الطلاب» وحدّد ثم «إصدار للمحددين».',
        'قائمة أرقام الجلوس وكشوف الرصد تُطبع من «كشوف تشغيلية للطباعة» بعد اختيار العام والمرحلة.',
        'ابحث في «أرشيف الوثائق الصادرة» بالرقم أو الاسم أو النوع أو العام أو الحالة.',
    ], 'tips' => [
        'الوثيقة الصادرة لا تُعدَّل ولا تُحذف؛ التصحيح يكون بإعادة الإصدار أو الإلغاء مع سبب.',
        'اختياراتك في الكشوف والإصدار بالجملة والأرشيف تبقى محفوظة.',
    ]])
    @else
    @include('partials.page-guide', ['key' => 'dash.official_documents', 'steps' => [
        'ابحث في «أرشيف الوثائق الصادرة» بالرقم أو الاسم أو النوع أو العام أو الحالة.',
        'اضغط «بحث» لتطبيق الفلاتر، وتنقّل بين الصفحات من أسفل الجدول.',
    ], 'tips' => [
        'اختياراتك في الأرشيف تبقى محفوظة.',
    ]])
    @endif
    @if(auth()->user()->hasPermission('documents.issue_branch|documents.issue_central'))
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
                    <select x-model="round" @change="preflight()" data-od-round class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                        <option value="FIRST">الدور الأول</option>
                        <option value="SECOND">الدور الثاني</option>
                        <option value="SPECIAL">الامتحان الخاص</option>
                        <option value="SUPPLEMENTARY">امتحان الملحق</option>
                    </select></label>
                <label class="text-xs font-bold space-y-1" x-show="documentType === 'TRANSFER_PASS_FORM'"><span>الفترة</span>
                    <select x-model="term" @change="preflight()" data-od-term class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                        <option value="YEAR">نهاية العام</option>
                        <option value="S1">الفصل الأول</option>
                    </select></label>
                <label class="text-xs font-bold space-y-1" x-show="enrollments.length"><span>القيد</span>
                    <select x-model="enrollmentId" @change="preflight()" data-od-enrollment class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                        <template x-for="e in enrollments" :key="e.id"><option :value="String(e.id)" x-text="enrollmentLabel(e)"></option></template>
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
                <button type="button" data-od-action="print-issued" x-show="issued && issued.status === 'VALID' && !issuedPrinted" @click="printIssued()" :disabled="busy" class="inline-block px-4 py-1.5 rounded-lg border border-blue-400 text-[11px] font-black disabled:opacity-50">عرض الوثيقة للطباعة</button>
                <div x-show="issuedPrinted">طُبعت الوثيقة. لطباعتها مرة أخرى استخدم الأرشيف وأدخل السبب.</div>
            </div>
        </div>

        <div x-show="message" class="text-xs font-bold text-rose-700" data-od-message x-text="message"></div>
    </div>
    @endif

    @if(auth()->user()->hasPermission('documents.issue_branch|documents.issue_central'))
    {{-- K-1: operational sheets are PRINT ONLY: no serial, no archive row; every print is written to the audit log. --}}
    <div class="p-6 md:p-8 rounded-[20px] border space-y-4" data-od-sheets :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="pb-4 border-b" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <h3 class="text-xl font-black tracking-tight" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">كشوف تشغيلية للطباعة</h3>
            <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">قائمة أرقام الجلوس وكشف رصد الدرجات: طباعة فقط من البيانات الحالية، دون رقم تسلسلي ودون أرشفة، ويُسجَّل كل طباعة في سجل التدقيق.</p>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
            <label class="text-xs font-bold space-y-1"><span>العام الدراسي</span>
                <select x-model="sheets.year" data-od-sheet-year class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">اختر العام</option>
                    @foreach(\App\Models\AcademicYear::query()->orderByDesc('id')->get(['id', 'name']) as $y)
                    <option value="{{ $y->id }}">{{ $y->name }}</option>
                    @endforeach
                </select></label>
            <label class="text-xs font-bold space-y-1"><span>المرحلة الدراسية</span>
                <select x-model="sheets.level" data-od-sheet-level class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">اختر المرحلة</option>
                    @foreach(\App\Models\StudyYear::query()->orderBy('id')->get(['id', 'name']) as $l)
                    <option value="{{ $l->id }}">{{ $l->name }}</option>
                    @endforeach
                </select></label>
            <div class="flex items-end gap-2">
                <button type="button" data-od-action="print-seat-list" @click="printSeatList()" :disabled="!sheets.year || !sheets.level || (sheets.scope !== 'CENTRAL' && sheets.branchRequired && !sheets.branch)" class="px-4 py-2 rounded-xl bg-[#14268d] text-white text-xs font-bold disabled:opacity-50">طباعة قائمة أرقام الجلوس</button>
            </div>
            <div class="flex items-end gap-2">
                <button type="button" data-od-action="load-mark-sheets" @click="loadMarkSheets()" :disabled="!sheets.year || !sheets.level" class="px-4 py-2 rounded-xl border text-xs font-bold disabled:opacity-50">عرض كشوف الرصد</button>
            </div>
        </div>
        @if(auth()->user()->hasGlobalAccessScope())
        <div class="grid grid-cols-1 md:grid-cols-4 gap-3" data-od-sheet-central>
            <label class="text-xs font-bold space-y-1"><span>الفرع</span>
                <select x-model="sheets.branch" data-od-sheet-branch class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">اختر الفرع</option>
                    @foreach(\App\Models\Branch::query()->orderBy('name')->get(['id', 'name']) as $b)
                    <option value="{{ $b->id }}">{{ $b->name }}</option>
                    @endforeach
                </select></label>
            @if(auth()->user()->hasPermission('documents.issue_central'))
            <label class="text-xs font-bold space-y-1"><span>نوع القائمة</span>
                <select x-model="sheets.scope" data-od-sheet-scope class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="BRANCH">قائمة الفرع</option>
                    <option value="CENTRAL">قائمة الدبلوم المركزية</option>
                </select></label>
            @endif
        </div>
        @endif
        <div x-show="sheets.list.length" class="overflow-x-auto rounded-2xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <table class="w-full text-xs text-right"><tbody>
                <template x-for="m in sheets.list" :key="m.id">
                    <tr class="border-t" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                        <td class="px-3 py-2" x-text="'كشف رقم ' + m.id + ' - ' + m.period_key + ' - ' + (m.teacher_name || '')"></td>
                        <td class="px-3 py-2"><button type="button" class="px-3 py-1 rounded-lg border text-[11px] font-bold" @click="printMarkSheet(m)">طباعة كشف الرصد</button></td>
                    </tr>
                </template>
            </tbody></table>
        </div>
        <div x-show="sheets.message" class="text-xs font-bold text-rose-700" x-text="sheets.message"></div>
    </div>
    @endif

    @if(auth()->user()->hasPermission('documents.issue_branch|documents.issue_central'))
    {{-- Bulk issue: the server queues the batch (up to 200 students of one type) and the scheduled job issues it within a minute. --}}
    <div class="p-6 md:p-8 rounded-[20px] border space-y-4" data-od-batch :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="pb-4 border-b" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <h3 class="text-xl font-black tracking-tight" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">إصدار بالجملة</h3>
            <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">اختر النوع والعام والمرحلة ثم حدّد الطلاب. الحد الأقصى 200 طالب في الدفعة الواحدة. تُعالج الدفعة خلال دقيقة، ويُرفض كل طالب لا تنطبق عليه شروط الإصدار مع بيان السبب.</p>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
            <label class="text-xs font-bold space-y-1"><span>نوع الوثيقة</span>
                <select x-model="batch.type" data-od-batch-type class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">اختر النوع</option>
                    <template x-for="t in types" :key="t.code"><option :value="t.code" x-text="t.name"></option></template>
                </select></label>
            <label class="text-xs font-bold space-y-1" x-show="batch.type === 'TRANSFER_PASS_FORM'"><span>الفترة</span>
                <select x-model="batch.term" data-od-batch-term class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="YEAR">نهاية العام</option>
                    <option value="S1">الفصل الأول</option>
                </select></label>
            <label class="text-xs font-bold space-y-1"><span>الدور</span>
                <select x-model="batch.round" data-od-batch-round class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="FIRST">الدور الأول</option>
                    <option value="SECOND">الدور الثاني</option>
                    <option value="SPECIAL">الامتحان الخاص</option>
                    <option value="SUPPLEMENTARY">امتحان الملحق</option>
                </select></label>
            <label class="text-xs font-bold space-y-1"><span>العام الدراسي</span>
                <select x-model="batch.year" data-od-batch-year class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">اختر العام</option>
                    @foreach(\App\Models\AcademicYear::query()->orderByDesc('id')->get(['id', 'name']) as $y)
                    <option value="{{ $y->id }}">{{ $y->name }}</option>
                    @endforeach
                </select></label>
            <label class="text-xs font-bold space-y-1"><span>المرحلة الدراسية</span>
                <select x-model="batch.level" data-od-batch-level class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">اختر المرحلة</option>
                    @foreach(\App\Models\StudyYear::query()->orderBy('id')->get(['id', 'name']) as $l)
                    <option value="{{ $l->id }}">{{ $l->name }}</option>
                    @endforeach
                </select></label>
            @if(auth()->user()->hasGlobalAccessScope())
            <label class="text-xs font-bold space-y-1"><span>الفرع</span>
                <select x-model="batch.branch" data-od-batch-branch class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">كل الفروع</option>
                    @foreach(\App\Models\Branch::query()->orderBy('name')->get(['id', 'name']) as $b)
                    <option value="{{ $b->id }}">{{ $b->name }}</option>
                    @endforeach
                </select></label>
            @endif
        </div>
        <div class="flex flex-wrap gap-2.5">
            <button type="button" data-od-action="batch-load" @click="batchLoad()" :disabled="batch.busy || !batch.year || !batch.level" class="px-4 py-2 rounded-xl border text-xs font-bold disabled:opacity-50">عرض الطلاب</button>
        </div>
        <div x-show="batch.loaded" class="space-y-3">
            <div class="flex flex-wrap items-center gap-3 text-xs font-bold">
                <button type="button" data-od-action="batch-select-all" @click="batchSelectAll()" class="px-3 py-1 rounded-lg border text-[11px] font-bold">تحديد الكل</button>
                <button type="button" data-od-action="batch-clear" @click="batch.selected = []" class="px-3 py-1 rounded-lg border text-[11px] font-bold">إلغاء التحديد</button>
                <span data-od-batch-count x-text="'المحدد ' + batch.selected.length + ' من ' + batch.list.length + ' (الحد الأقصى 200)'"></span>
                <span x-show="batch.total > batch.list.length" x-text="'المعروض ' + batch.list.length + ' من ' + batch.total + ' طالب'"></span>
            </div>
            <div class="overflow-x-auto rounded-2xl border max-h-96 overflow-y-auto" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                <table class="w-full text-xs text-right">
                    <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'"><tr><th class="px-3 py-2.5"></th><th class="px-3 py-2.5 font-black">الطالب</th><th class="px-3 py-2.5 font-black">الرقم الأكاديمي</th></tr></thead>
                    <tbody>
                        <template x-for="s in batch.list" :key="s.student_id">
                            <tr class="border-t" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                                <td class="px-3 py-2"><input type="checkbox" :value="s.student_id" x-model.number="batch.selected" :disabled="!batch.selected.includes(s.student_id) && batch.selected.length >= 200"></td>
                                <td class="px-3 py-2 font-bold" x-text="s.full_name"></td>
                                <td class="px-3 py-2 font-mono" x-text="s.academic_number || '—'"></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <div class="flex flex-wrap gap-2.5">
                <button type="button" data-od-action="batch-submit" @click="batchSubmit()" :disabled="batch.busy || !batch.type || !batch.selected.length || batch.selected.length > 200" class="px-5 py-2 rounded-xl bg-[#14268d] text-white text-xs font-bold disabled:opacity-50">إصدار للمحددين</button>
            </div>
        </div>
        <div x-show="batch.status" class="rounded-xl border border-blue-300 bg-blue-50 text-blue-900 p-3 text-xs font-bold space-y-2" data-od-batch-status>
            <div x-text="batchStatusLine()"></div>
            <button type="button" data-od-action="batch-refresh" @click="batchRefresh()" :disabled="batch.busy" class="px-4 py-1.5 rounded-lg border border-blue-400 text-[11px] font-black disabled:opacity-50">تحديث</button>
            <ul class="space-y-1" x-show="batch.status && batch.status.documents.length">
                <template x-for="d in (batch.status ? batch.status.documents : [])" :key="'ok' + d.student_id">
                    <li x-text="batchName(d.student_id) + ': صدرت الوثيقة ' + (d.serial_label || '')"></li>
                </template>
            </ul>
            <ul class="space-y-1 text-rose-800" x-show="batch.status && batch.status.failed.length">
                <template x-for="f in (batch.status ? batch.status.failed : [])" :key="'no' + f.student_id">
                    <li x-text="batchName(f.student_id) + ': رُفض. ' + (f.message || '')"></li>
                </template>
            </ul>
        </div>
        <div x-show="batch.message" class="text-xs font-bold text-rose-700" data-od-batch-message x-text="batch.message"></div>
    </div>
    @endif

    @if(auth()->user()->hasPermission('documents.archive.view'))
    <div class="p-6 md:p-8 rounded-[20px] border space-y-5" data-od-archive :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="pb-5 border-b" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <h3 class="text-xl font-black tracking-tight" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">أرشيف الوثائق الصادرة</h3>
            <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">الوثيقة الصادرة لا تُعدَّل ولا تُحذف. إعادة الطباعة تخرج النسخة المؤرشفة نفسها، وإعادة الإصدار تنشئ رقماً جديداً، والإلغاء يتطلب سبباً.</p>
        </div>

        <div x-show="staleCount > 0" class="rounded-xl border border-amber-300 bg-amber-50 text-amber-900 p-3 text-xs font-bold" data-od-stale-banner>
            <span x-text="staleCount"></span> وثيقة سارية تغيّرت نتائجها بعد إصدارها؛ يُنصح بإعادة إصدارها.
            <button type="button" class="underline mr-2" @click="filters.stale = !filters.stale; loadArchive(1)" x-text="filters.stale ? 'عرض الكل' : 'عرض هذه الوثائق'"></button>
        </div>

        @if(auth()->user()->hasPermission('documents.approve_central'))
        <div class="rounded-xl border border-emerald-300 bg-emerald-50 text-emerald-900 p-3 text-xs font-bold flex flex-wrap items-center gap-3" data-od-pending-approval>
            <span>وثائق بانتظار اعتمادك المركزي (كشف سنوات النقل وغيره مما يتطلب اعتماداً مركزياً).</span>
            <button type="button" data-od-action="show-pending" @click="filters.status = 'PENDING_CENTRAL'; filters.stale = false; loadArchive(1)" class="px-3 py-1 rounded-lg border border-emerald-400 text-[11px] font-black">عرض القائمة</button>
        </div>
        @endif

        <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
            <label class="text-xs font-bold space-y-1"><span>الرقم التسلسلي</span>
                <input type="text" x-model="filters.serial" @keydown.enter.prevent="loadArchive(1)" data-od-filter-serial class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <label class="text-xs font-bold space-y-1"><span>اسم الطالب</span>
                <input type="text" x-model="filters.student" @keydown.enter.prevent="loadArchive(1)" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            <label class="text-xs font-bold space-y-1"><span>الحالة</span>
                <select x-model="filters.status" @change="loadArchive(1)" class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">كل الحالات</option>
                    <option value="VALID">سارية</option>
                    <option value="PENDING_CENTRAL">بانتظار الاعتماد المركزي</option>
                    <option value="REVOKED">ملغاة</option>
                    <option value="REISSUED">أُعيد إصدارها</option>
                </select></label>
            <label class="text-xs font-bold space-y-1" x-show="types.length"><span>نوع الوثيقة</span>
                <select x-model="filters.type" @change="loadArchive(1)" data-od-filter-type class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">كل الأنواع</option>
                    <template x-for="t in types" :key="'f' + t.code"><option :value="t.code" x-text="t.name"></option></template>
                </select></label>
            <label class="text-xs font-bold space-y-1"><span>العام الدراسي</span>
                <select x-model="filters.year" @change="loadArchive(1)" data-od-filter-year class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">كل الأعوام</option>
                    @foreach(\App\Models\AcademicYear::query()->orderByDesc('id')->get(['id', 'name']) as $y)
                    <option value="{{ $y->id }}">{{ $y->name }}</option>
                    @endforeach
                </select></label>
            @if(auth()->user()->hasGlobalAccessScope())
            <label class="text-xs font-bold space-y-1"><span>الفرع</span>
                <select x-model="filters.branch" @change="loadArchive(1)" data-od-filter-branch class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">كل الفروع</option>
                    @foreach(\App\Models\Branch::query()->orderBy('name')->get(['id', 'name']) as $b)
                    <option value="{{ $b->id }}">{{ $b->name }}</option>
                    @endforeach
                </select></label>
            @endif
            <div class="flex items-end"><button type="button" data-od-action="archive-search" @click="loadArchive(1)" :disabled="archiveBusy" class="px-4 py-2 rounded-xl border text-xs font-bold disabled:opacity-50">بحث</button></div>
        </div>

        <div class="overflow-x-auto rounded-2xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <table class="w-full text-xs text-right" data-od-archive-table>
                <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'"><tr><th class="px-3 py-2.5 font-black">الرقم</th><th class="px-3 py-2.5 font-black">النوع</th><th class="px-3 py-2.5 font-black">الطالب</th><th class="px-3 py-2.5 font-black">الحالة</th><th class="px-3 py-2.5 font-black">الطباعة</th><th class="px-3 py-2.5 font-black"></th></tr></thead>
                <tbody>
                    <template x-for="d in archive" :key="d.id">
                        <tr class="border-t" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                            <td class="px-3 py-2.5 font-mono" x-text="d.serial_label"></td>
                            <td class="px-3 py-2.5" x-text="d.document_type_name"></td>
                            <td class="px-3 py-2.5 font-bold" x-text="d.student_name"></td>
                            <td class="px-3 py-2.5"><span x-text="statusLabel(d.status)"></span><span x-show="d.source_changed_at" class="mr-1 text-amber-700 font-black">(تغيّرت النتائج)</span></td>
                            <td class="px-3 py-2.5" x-text="d.print_count"></td>
                            <td class="px-3 py-2.5 space-x-reverse space-x-1.5 whitespace-nowrap">
                                @if(auth()->user()->hasPermission('documents.reprint'))
                                <button type="button" x-show="d.status === 'VALID'" @click="reprint(d)" data-od-action="reprint" class="px-2 py-1 rounded-lg border text-[11px] font-bold" x-text="Number(d.print_count) > 0 ? 'إعادة طباعة' : 'طباعة'"></button>
                                @endif
                                @if(auth()->user()->hasPermission('documents.approve_central'))
                                <button type="button" x-show="d.status === 'PENDING_CENTRAL'" @click="approve(d)" class="px-2 py-1 rounded-lg border border-emerald-400 text-emerald-700 text-[11px] font-bold">اعتماد مركزي</button>
                                @endif
                                @if(auth()->user()->hasPermission('documents.reissue'))
                                <button type="button" x-show="d.status === 'VALID'" @click="askReason(d, 'reissue')" class="px-2 py-1 rounded-lg border text-[11px] font-bold">إعادة إصدار</button>
                                @endif
                                @if(auth()->user()->hasPermission('documents.revoke'))
                                <button type="button" x-show="d.status === 'VALID' || d.status === 'PENDING_CENTRAL'" @click="askReason(d, 'revoke')" class="px-2 py-1 rounded-lg border border-rose-400 text-rose-700 text-[11px] font-bold">إلغاء</button>
                                @endif
                            </td>
                        </tr>
                    </template>
                    <tr x-show="!archive.length"><td colspan="6" class="px-3 py-4 text-center text-slate-500 font-bold">لا توجد وثائق مطابقة.</td></tr>
                </tbody>
            </table>
        </div>

        <div x-show="archiveLast > 1" class="flex items-center gap-3 text-xs font-bold" data-od-archive-pager>
            <button type="button" @click="loadArchive(archivePage - 1)" :disabled="archivePage <= 1 || archiveBusy" class="px-3 py-1 rounded-lg border disabled:opacity-50">السابق</button>
            <span>صفحة <span x-text="archivePage"></span> من <span x-text="archiveLast"></span></span>
            <button type="button" @click="loadArchive(archivePage + 1)" :disabled="archivePage >= archiveLast || archiveBusy" class="px-3 py-1 rounded-lg border disabled:opacity-50">التالي</button>
        </div>

        <div x-show="action" class="rounded-xl border border-slate-300 p-4 space-y-3" data-od-reason-dialog>
            <div class="text-sm font-black" x-text="action ? ((action.kind === 'revoke' ? 'إلغاء الوثيقة ' : (action.kind === 'reprint' ? 'إعادة طباعة الوثيقة ' : 'إعادة إصدار الوثيقة ')) + action.doc.serial_label) : ''"></div>
            <label class="text-xs font-bold space-y-1 block"><span x-text="action && action.kind === 'revoke' ? 'سبب الإلغاء (10 أحرف على الأقل، إلزامي)' : (action && action.kind === 'reprint' ? 'سبب إعادة الطباعة (5 أحرف على الأقل، إلزامي ويُسجَّل في سجل التدقيق)' : 'سبب إعادة الإصدار (إلزامي)')"></span>
                <textarea :value="action ? action.reason : ''" @input="if (action) { action.reason = $event.target.value }" rows="2" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></textarea></label>
            <div class="flex gap-2">
                <button type="button" data-od-action="confirm-reason" @click="confirmAction()" :disabled="archiveBusy" class="px-4 py-1.5 rounded-xl bg-[#14268d] text-white text-xs font-bold disabled:opacity-50">تأكيد</button>
                <button type="button" @click="action = null" class="px-4 py-1.5 rounded-xl border text-xs font-bold">تراجع</button>
            </div>
        </div>
        <div x-show="archiveMessage" class="text-xs font-bold text-rose-700" data-od-archive-message x-text="archiveMessage"></div>
    </div>
    @endif

    @if(auth()->user()->hasPermission('documents.templates.manage'))
    <div class="p-6 md:p-8 rounded-[20px] border space-y-5" data-od-templates :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="pb-5 border-b" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <h3 class="text-xl font-black tracking-tight" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">قوالب الوثائق والموقّعون</h3>
            <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">نصوص الترويسة والعناوين تُعدَّل في مسودة جديدة ثم تُنشر؛ القالب المنشور لا يُعدَّل بل يُسحب عند نشر إصدار أحدث، والوثائق الصادرة سابقاً تحتفظ بقالبها. مسميات الموقّعين وأسماؤهم تُعدَّل من إعدادات الموقّعين.</p>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
            <label class="text-xs font-bold space-y-1 md:col-span-2"><span>نوع الوثيقة</span>
                <select x-model="tpl.type" @change="loadTemplates()" data-od-tpl-type class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">اختر النوع</option>
                    <template x-for="t in tplTypes" :key="t.code"><option :value="t.code" x-text="t.name"></option></template>
                </select></label>
        </div>

        <div x-show="tpl.list.length" class="overflow-x-auto rounded-2xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <table class="w-full text-xs text-right" data-od-tpl-table>
                <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'"><tr><th class="px-3 py-2.5 font-black">الإصدار</th><th class="px-3 py-2.5 font-black">الحالة</th><th class="px-3 py-2.5 font-black">العام</th><th class="px-3 py-2.5 font-black">استُخدم في</th><th class="px-3 py-2.5 font-black"></th></tr></thead>
                <tbody>
                    <template x-for="t in tpl.list" :key="t.id">
                        <tr class="border-t" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                            <td class="px-3 py-2.5 font-mono" x-text="t.version"></td>
                            <td class="px-3 py-2.5 font-bold" x-text="tplStatus(t.status)"></td>
                            <td class="px-3 py-2.5" x-text="t.academic_year_id ? 'عام محدد' : 'الافتراضي لكل الأعوام'"></td>
                            <td class="px-3 py-2.5" x-text="t.used_count + ' وثيقة'"></td>
                            <td class="px-3 py-2.5 space-x-reverse space-x-1.5 whitespace-nowrap">
                                <button type="button" class="px-2 py-1 rounded-lg border text-[11px] font-bold" @click="tplSelect(t)">عرض</button>
                                <button type="button" x-show="t.status === 'DRAFT'" data-od-action="tpl-publish" @click="tplPublish(t)" class="px-2 py-1 rounded-lg border border-emerald-400 text-emerald-700 text-[11px] font-bold">نشر</button>
                                <button type="button" data-od-action="tpl-preview" @click="tplPreview(t)" class="px-2 py-1 rounded-lg border text-[11px] font-bold">معاينة</button>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
        <div x-show="tpl.type && !tpl.list.length" class="text-xs font-bold text-slate-500">لا توجد قوالب لهذا النوع.</div>

        <div x-show="tpl.current" class="rounded-xl border border-slate-300 p-4 space-y-3" data-od-tpl-editor>
            <div class="text-sm font-black" x-text="tpl.current ? ('الإصدار ' + tpl.current.version + ' - ' + tplStatus(tpl.current.status)) : ''"></div>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                <label class="text-xs font-bold space-y-1"><span>الدولة</span><input type="text" x-model="tpl.form.gov_line" maxlength="80" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <label class="text-xs font-bold space-y-1"><span>الوزارة</span><input type="text" x-model="tpl.form.ministry_line" maxlength="120" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <label class="text-xs font-bold space-y-1"><span>الإدارة</span><input type="text" x-model="tpl.form.department_line" maxlength="120" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <label class="text-xs font-bold space-y-1"><span>سطر المعهد (يقبل {branch_name} فقط)</span><input type="text" x-model="tpl.form.institute_line_template" maxlength="160" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <label class="text-xs font-bold space-y-1 md:col-span-2"><span>عنوان الوثيقة (المتغيرات: {level} {year_hijri} {year_gregorian} {branch_name} {enrollment_type})</span><input type="text" x-model="tpl.form.title" maxlength="160" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <label class="text-xs font-bold space-y-1 md:col-span-2"><span>نص التذييل</span><input type="text" x-model="tpl.form.footer_text" maxlength="400" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <label class="text-xs font-bold space-y-1"><span>تسمية الجهة</span>
                    <select x-model="tpl.form.unit_word" class="w-full px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                        <option value="">دون تحديد</option><option value="قسم">قسم</option><option value="وحدة">وحدة</option>
                    </select></label>
                <label class="text-xs font-bold flex items-center gap-2 mt-5"><input type="checkbox" x-model="tpl.form.show_logos" class="rounded w-4 h-4"><span>إظهار الشعارات</span></label>
            </div>

            <div class="space-y-1" data-od-tpl-slots>
                <div class="text-xs font-black">الموقّعون في هذا القالب (من إعدادات الموقّعين)</div>
                <template x-for="s in (tpl.current ? tpl.current.signatory_slots : [])" :key="s.slot_key">
                    <div class="text-xs flex flex-wrap gap-2 items-center">
                        <span class="font-bold" x-text="s.label || s.title"></span>
                        <span x-text="s.title ? ('المسمى: ' + s.title) : 'المسمى غير معرّف'"></span>
                        <span x-text="s.name ? ('الاسم: ' + s.name) : 'الاسم غير مُدخل'"></span>
                        <span x-show="s.required && !s.defined" class="px-2 py-0.5 rounded bg-rose-100 text-rose-800 font-black">يمنع الإصدار حتى تُستكمل البيانات</span>
                    </div>
                </template>
            </div>

            <div class="flex flex-wrap gap-2">
                <button type="button" data-od-action="tpl-new-draft" @click="tplNewDraft()" :disabled="tpl.busy" class="px-4 py-1.5 rounded-xl bg-[#14268d] text-white text-xs font-bold disabled:opacity-50">حفظ كمسودة جديدة (إصدار جديد)</button>
            </div>
        </div>
        <div x-show="tpl.message" class="text-xs font-bold text-rose-700" data-od-tpl-message x-text="tpl.message"></div>
    </div>
    @endif
</div>
