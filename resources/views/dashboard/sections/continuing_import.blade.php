{{-- مؤقت: «إضافة طلاب السنتين الثانية والثالثة» من ملف Excel أو CSV. للمدير العام فقط (يُرسم من الخادم له وحده، والخادم يرفض غيره).
     «فحص الملف» لا يحفظ شيئاً. «استيراد» يعيد الفحص ويضيف الصفوف السليمة فقط. المنطق: ContinuingStudentImportService. --}}
<script>
    window.continuingImport = function () {
        var BASE = '/api/v1/continuing-students';
        var csrf = function () { var m = document.querySelector('meta[name="csrf-token"]'); return m ? m.getAttribute('content') : ''; };

        return {
            file: null,
            fileName: '',
            busy: false,
            error: '',
            notice: '',
            check: null,
            result: null,
            filter: 'all',
            confirmOpen: false,

            templateUrl: function (format, examples) {
                return BASE + '/template?format=' + format + (examples ? '&examples=1' : '');
            },
            pick: function (event) {
                var f = event.target.files && event.target.files[0];
                this.file = f || null;
                this.fileName = f ? f.name : '';
                this.check = null;
                this.result = null;
                this.error = '';
                this.notice = '';
            },
            send: async function (action) {
                if (!this.file) { this.error = 'اختر الملف أولاً.'; return null; }
                this.busy = true;
                this.error = '';
                this.notice = '';
                try {
                    var form = new FormData();
                    form.append('file', this.file);
                    var res = await fetch(BASE + '/' + action, { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf() }, body: form, credentials: 'same-origin' });
                    var data = await res.json().catch(function () { return {}; });
                    if (!res.ok && !(data.imported || data.rejected)) {
                        var first = data.errors ? Object.values(data.errors)[0] : null;
                        this.error = data.message || (first && first[0]) || 'تعذر إكمال الطلب.';
                        return null;
                    }
                    return data;
                } catch (e) {
                    this.error = 'تعذر الاتصال بالخادم. أعد المحاولة.';
                    return null;
                } finally {
                    this.busy = false;
                }
            },
            runCheck: async function () {
                this.result = null;
                var data = await this.send('check');
                if (data) { this.check = data; this.filter = data.invalid > 0 ? 'bad' : 'all'; }
            },
            runImport: async function () {
                this.confirmOpen = false;
                var data = await this.send('import');
                if (!data) { return; }
                this.result = data;
                this.check = null;
                if (data.imported && data.imported.length) { this.notice = data.message; } else { this.error = data.message; }
                // The same file cannot be imported twice by mistake: the user picks it again to retry.
                this.file = null;
                this.fileName = '';
                if (this.$refs.fileInput) { this.$refs.fileInput.value = ''; }
            },
            shownRows: function () {
                if (!this.check) { return []; }
                var f = this.filter;
                return this.check.rows.filter(function (r) { return f === 'all' || (f === 'bad' ? !r.ok : r.ok); });
            },
            exportRejected: function () {
                var rows = (this.result ? this.result.rejected : (this.check ? this.check.rows.filter(function (r) { return !r.ok; }) : [])) || [];
                var esc = function (v) { v = String(v == null ? '' : v); return /[",\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; };
                var lines = [['الصف', 'الاسم', 'الرقم الوطني', 'الأخطاء'].join(',')];
                rows.forEach(function (r) { lines.push([r.line, r.name, r.national_id, (r.errors || []).join(' | ')].map(esc).join(',')); });
                var blob = new Blob(['﻿' + lines.join('\n')], { type: 'text/csv;charset=utf-8' });
                var a = document.createElement('a');
                a.href = URL.createObjectURL(blob);
                a.download = 'أخطاء_الاستيراد.csv';
                a.click();
                setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000);
            }
        };
    };
</script>
<div x-show="currentSection === 'continuing_import'" x-cloak data-continuing-import class="space-y-6" x-data="continuingImport()">
    <div class="p-6 md:p-8 rounded-[20px] border space-y-5" :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="pb-5 border-b" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <span class="px-2.5 py-0.5 rounded-[6px] text-[0.625rem] font-black bg-amber-100 text-amber-800 border border-amber-200">مؤقت - للمدير العام</span>
            <h3 class="text-xl md:text-2xl font-black tracking-tight mt-1" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">إضافة طلاب السنتين الثانية والثالثة ومعيدي الأولى</h3>
            <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-1 leading-relaxed">أضف طلاب السنتين الثانية والثالثة ومعيدي السنة الأولى من ملف واحد، بشروط التسجيل نفسها. يأخذ كل طالب رقم قيد ويُقيَّد في العام الدراسي الحالي، فيظهر في كشوف رصد الدرجات. اكتب «معيد» في عمود «حالة القيد» للطالب المعيد. المستجدون في السنة الأولى والطلاب غير الليبيين يُسجَّلون من استمارة التسجيل.</p>
        </div>

        <div x-show="error" x-cloak data-ci-error class="p-3 rounded-xl border border-rose-300 bg-rose-50 text-rose-800 text-xs font-bold" x-text="error"></div>
        <div x-show="notice" x-cloak data-ci-notice class="p-3 rounded-xl border border-emerald-300 bg-emerald-50 text-emerald-800 text-xs font-bold" x-text="notice"></div>

        {{-- 1. القالب --}}
        <div class="p-4 rounded-2xl border space-y-3" :class="darkMode ? 'border-slate-800 bg-slate-950/40' : 'border-[#e8ebf2] bg-slate-50'">
            <h4 class="font-black text-sm">1. نزّل القالب وعبّئه</h4>
            <p class="text-[0.6875rem] text-slate-500 leading-relaxed">في القالب ورقة «الطلاب» بأسماء الأعمدة كما في النظام، وورقة «التعليمات»، وورقة «القوائم» فيها أسماء الفروع والشعب والسنوات كما تُكتب. ملف المثال فيه طالبان معبآن للاسترشاد؛ احذفهما قبل إدخال الطلاب.</p>
            <div class="flex flex-wrap gap-2">
                <a :href="templateUrl('xlsx', false)" data-ci-template class="px-4 py-2 rounded-xl bg-primary-dark text-white text-xs font-bold">القالب (Excel)</a>
                <a :href="templateUrl('xlsx', true)" data-ci-example class="px-4 py-2 rounded-xl border text-xs font-bold" :class="darkMode ? 'border-slate-700' : 'border-slate-300 bg-white'">مثال فيه طالبان (Excel)</a>
                <a :href="templateUrl('csv', false)" class="px-4 py-2 rounded-xl border text-xs font-bold" :class="darkMode ? 'border-slate-700' : 'border-slate-300 bg-white'">القالب (CSV)</a>
                <a :href="templateUrl('csv', true)" class="px-4 py-2 rounded-xl border text-xs font-bold" :class="darkMode ? 'border-slate-700' : 'border-slate-300 bg-white'">المثال (CSV)</a>
            </div>
        </div>

        {{-- 2. الملف --}}
        <div class="p-4 rounded-2xl border space-y-3" :class="darkMode ? 'border-slate-800 bg-slate-950/40' : 'border-[#e8ebf2] bg-slate-50'">
            <h4 class="font-black text-sm">2. ارفع الملف وافحصه</h4>
            <div class="flex flex-wrap gap-3 items-center">
                <input type="file" x-ref="fileInput" @change="pick($event)" accept=".xlsx,.csv,.xls" data-ci-file class="block text-xs">
                <button type="button" @click="runCheck()" :disabled="busy || !file" data-ci-check class="px-5 py-2 rounded-xl bg-primary-dark text-white text-xs font-bold disabled:opacity-50">فحص الملف</button>
                <span x-show="busy" x-cloak class="text-xs font-bold text-slate-500">جارٍ العمل، لا تغلق الصفحة...</span>
            </div>
            <p class="text-[0.6875rem] text-slate-500">الفحص لا يحفظ شيئاً. صحّح الأخطاء في الملف نفسه ثم اختره وافحصه مرة أخرى.</p>
        </div>

        {{-- نتيجة الفحص --}}
        <div x-show="check" x-cloak data-ci-check-result class="space-y-4">
            <div class="grid grid-cols-3 gap-3 text-xs">
                <div class="p-3 rounded-xl border"><div class="text-slate-500 font-bold">صفوف الملف</div><div class="text-lg font-black" x-text="check ? check.total : 0"></div></div>
                <div class="p-3 rounded-xl border"><div class="text-slate-500 font-bold">سليمة</div><div class="text-lg font-black text-emerald-700" data-ci-valid x-text="check ? check.valid : 0"></div></div>
                <div class="p-3 rounded-xl border"><div class="text-slate-500 font-bold">فيها أخطاء</div><div class="text-lg font-black text-rose-700" data-ci-invalid x-text="check ? check.invalid : 0"></div></div>
            </div>

            <div class="flex flex-wrap gap-2 items-center">
                <button type="button" @click="filter = 'all'" class="px-3 py-1 rounded-lg border text-[0.6875rem] font-bold" :class="filter === 'all' ? 'bg-primary-dark text-white border-primary-dark' : ''">الكل</button>
                <button type="button" @click="filter = 'bad'" class="px-3 py-1 rounded-lg border text-[0.6875rem] font-bold" :class="filter === 'bad' ? 'bg-rose-600 text-white border-rose-600' : ''">فيها أخطاء</button>
                <button type="button" @click="filter = 'ok'" class="px-3 py-1 rounded-lg border text-[0.6875rem] font-bold" :class="filter === 'ok' ? 'bg-emerald-600 text-white border-emerald-600' : ''">سليمة</button>
                <button type="button" x-show="check && check.invalid > 0" @click="exportRejected()" class="px-3 py-1 rounded-lg border text-[0.6875rem] font-bold">تنزيل الأخطاء</button>
            </div>

            <div class="overflow-x-auto rounded-2xl border max-h-[480px] overflow-y-auto" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                <table class="w-full text-xs text-right" data-ci-rows>
                    <thead class="sticky top-0" :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'">
                        <tr><th class="px-3 py-2.5 font-black">الصف</th><th class="px-3 py-2.5 font-black">الاسم</th><th class="px-3 py-2.5 font-black">الرقم الوطني</th><th class="px-3 py-2.5 font-black">الفرع</th><th class="px-3 py-2.5 font-black">السنة</th><th class="px-3 py-2.5 font-black">صفة القيد</th><th class="px-3 py-2.5 font-black">النتيجة</th></tr>
                    </thead>
                    <tbody>
                        <template x-for="r in shownRows()" :key="r.line">
                            <tr class="border-t align-top" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                                <td class="px-3 py-2 font-mono" x-text="r.line"></td>
                                <td class="px-3 py-2 font-bold" x-text="r.name || '—'"></td>
                                <td class="px-3 py-2 font-mono" x-text="r.national_id || '—'"></td>
                                <td class="px-3 py-2" x-text="r.branch || '—'"></td>
                                <td class="px-3 py-2" x-text="r.study_year || '—'"></td>
                                <td class="px-3 py-2" x-text="r.study_type || '—'"></td>
                                <td class="px-3 py-2">
                                    <span x-show="r.ok" class="px-2 py-0.5 rounded-full text-[0.625rem] font-black bg-emerald-100 text-emerald-800">سليم</span>
                                    <ul x-show="!r.ok" class="space-y-0.5 text-rose-700 font-bold list-disc pr-4">
                                        <template x-for="(e, i) in r.errors" :key="i"><li x-text="e"></li></template>
                                    </ul>
                                </td>
                            </tr>
                        </template>
                        <tr x-show="shownRows().length === 0"><td colspan="7" class="px-3 py-6 text-center text-slate-500 font-bold">لا صفوف.</td></tr>
                    </tbody>
                </table>
            </div>

            {{-- 3. الاستيراد --}}
            <div class="p-4 rounded-2xl border space-y-3" :class="darkMode ? 'border-slate-800 bg-slate-950/40' : 'border-[#e8ebf2] bg-slate-50'">
                <h4 class="font-black text-sm">3. استورد الطلاب</h4>
                <p x-show="check && check.valid === 0" class="text-xs font-bold text-rose-700">لا يوجد صف سليم. صحّح الأخطاء ثم افحص الملف مرة أخرى.</p>
                <p x-show="check && check.valid > 0 && check.invalid > 0" class="text-xs font-bold text-amber-700">ستُضاف الصفوف السليمة فقط (<span x-text="check ? check.valid : 0"></span>). الصفوف التي فيها أخطاء لا تُضاف، ويمكن إضافتها لاحقاً بملف آخر بعد تصحيحها.</p>
                <button type="button" x-show="check && check.valid > 0" @click="confirmOpen = true" :disabled="busy" data-ci-import class="px-5 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold disabled:opacity-50">استيراد <span x-text="check ? check.valid : 0"></span> طالب</button>
                <div x-show="confirmOpen" x-cloak class="p-3 rounded-xl border border-amber-300 bg-amber-50 text-amber-900 text-xs space-y-2">
                    <p class="font-bold">سيُضاف <span x-text="check ? check.valid : 0"></span> طالب ويأخذ كل منهم رقم قيد. لا يُلغى ذلك من هذه الشاشة. هل تتابع؟</p>
                    <div class="flex gap-2">
                        <button type="button" @click="runImport()" :disabled="busy" data-ci-confirm class="px-4 py-1.5 rounded-lg bg-emerald-600 text-white font-bold disabled:opacity-50">نعم، استورد</button>
                        <button type="button" @click="confirmOpen = false" class="px-4 py-1.5 rounded-lg border font-bold">إلغاء</button>
                    </div>
                </div>
            </div>
        </div>

        {{-- نتيجة الاستيراد --}}
        <div x-show="result" x-cloak data-ci-result class="space-y-4">
            <div class="grid grid-cols-2 gap-3 text-xs">
                <div class="p-3 rounded-xl border"><div class="text-slate-500 font-bold">أُضيفوا</div><div class="text-lg font-black text-emerald-700" data-ci-imported x-text="result ? result.imported.length : 0"></div></div>
                <div class="p-3 rounded-xl border"><div class="text-slate-500 font-bold">لم يُضافوا</div><div class="text-lg font-black text-rose-700" x-text="result ? result.rejected.length : 0"></div></div>
            </div>
            <div x-show="result && result.imported.length" class="overflow-x-auto rounded-2xl border max-h-[420px] overflow-y-auto" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                <table class="w-full text-xs text-right" data-ci-imported-rows>
                    <thead class="sticky top-0" :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'">
                        <tr><th class="px-3 py-2.5 font-black">الصف</th><th class="px-3 py-2.5 font-black">رقم القيد</th><th class="px-3 py-2.5 font-black">الاسم</th><th class="px-3 py-2.5 font-black">الرقم الوطني</th><th class="px-3 py-2.5 font-black">الفرع</th><th class="px-3 py-2.5 font-black">السنة</th></tr>
                    </thead>
                    <tbody>
                        <template x-for="r in (result ? result.imported : [])" :key="r.student_id">
                            <tr class="border-t" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                                <td class="px-3 py-2 font-mono" x-text="r.line"></td>
                                <td class="px-3 py-2 font-mono font-black text-primary-dark" x-text="r.academic_number"></td>
                                <td class="px-3 py-2 font-bold" x-text="r.name"></td>
                                <td class="px-3 py-2 font-mono" x-text="r.national_id"></td>
                                <td class="px-3 py-2" x-text="r.branch"></td>
                                <td class="px-3 py-2" x-text="r.study_year"></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <div x-show="result && result.rejected.length" class="space-y-2">
                <div class="flex items-center gap-2">
                    <h5 class="font-black text-xs">لم يُضافوا</h5>
                    <button type="button" @click="exportRejected()" class="px-3 py-1 rounded-lg border text-[0.6875rem] font-bold">تنزيل الأخطاء</button>
                </div>
                <ul class="text-xs space-y-1">
                    <template x-for="r in (result ? result.rejected : [])" :key="r.line">
                        <li class="p-2 rounded-lg border border-rose-200 bg-rose-50 text-rose-800"><b>الصف <span x-text="r.line"></span> - <span x-text="r.name || r.national_id"></span>:</b> <span x-text="(r.errors || []).join(' ')"></span></li>
                    </template>
                </ul>
            </div>
        </div>
    </div>
</div>
