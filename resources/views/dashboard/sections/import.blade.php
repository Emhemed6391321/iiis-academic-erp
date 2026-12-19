{{-- 007 US1-US4: استيراد السجلات التاريخية (central, IT role). Templates, editable code tables, staging upload with automatic validation, error report and corrected re-upload.
     Nothing on this screen writes to student records: an upload only fills staging tables. Logic: dashboard/partials/import_script.blade.php. --}}
@include('dashboard.partials.import_script')
<div x-show="currentSection === 'import_hub'" x-cloak data-import-screen="hub" class="space-y-6" x-data="importHub()" x-init="$watch('currentSection', function (s) { if (s === 'import_hub') { importOpen(); } }); if (currentSection === 'import_hub') { importOpen(); }">
    <div class="p-6 md:p-8 rounded-[20px] border space-y-5" :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="pb-5 border-b" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <span class="px-2.5 py-0.5 rounded-[6px] text-[10px] font-black bg-[#14268d]/10 text-[#14268d] dark:bg-blue-950/60 dark:text-blue-300 border border-blue-200 dark:border-blue-800">الإدارة المركزية</span>
            <h3 class="text-xl md:text-2xl font-black tracking-tight mt-1" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">استيراد السجلات التاريخية</h3>
            <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">حمّل القوالب الرسمية، عدّل جداول الرموز، وارفع الملفات للتحقق منها. الرفع هنا لا يغيّر سجلات الطلبة أو الدرجات؛ لا ينفَّذ شيء قبل مراجعة واعتماد منفصلين.</p>
        </div>

        <div x-show="importError" x-cloak data-import-error class="p-3 rounded-xl border border-rose-300 bg-rose-50 text-rose-800 text-xs font-bold" x-text="importError"></div>
        <div x-show="importNotice" x-cloak data-import-notice class="p-3 rounded-xl border border-emerald-300 bg-emerald-50 text-emerald-800 text-xs font-bold" x-text="importNotice"></div>

        <div class="flex flex-wrap gap-2" data-import-tabs>
            <button type="button" @click="tab = 'templates'" class="px-4 py-2 rounded-xl border text-xs font-bold" :class="tab === 'templates' ? 'bg-[#14268d] text-white border-[#14268d]' : ''">القوالب الرسمية</button>
            <button type="button" @click="tab = 'upload'" x-show="hasPermission('import.upload')" class="px-4 py-2 rounded-xl border text-xs font-bold" :class="tab === 'upload' ? 'bg-[#14268d] text-white border-[#14268d]' : ''">رفع ملف</button>
            <button type="button" @click="tab = 'batches'; loadBatches()" class="px-4 py-2 rounded-xl border text-xs font-bold" :class="tab === 'batches' ? 'bg-[#14268d] text-white border-[#14268d]' : ''">الدفعات ونتائج التحقق</button>
            <button type="button" @click="openCodes()" x-show="hasPermission('import.codes.manage')" class="px-4 py-2 rounded-xl border text-xs font-bold" :class="tab === 'codes' ? 'bg-[#14268d] text-white border-[#14268d]' : ''">جداول الرموز</button>
        </div>

        {{-- القوالب --}}
        <div x-show="tab === 'templates'" x-cloak data-import-panel="templates" class="space-y-3">
            <p class="text-xs font-bold text-slate-500">كل قالب يحوي ورقة «البيانات» وورقة «تعليمات» وورقة «الرموز» المحدّثة من جداول الرموز الحالية.</p>
            <div class="grid md:grid-cols-3 gap-4">
                <template x-for="t in templates" :key="t.type">
                    <div class="p-4 rounded-2xl border space-y-2" :class="darkMode ? 'border-slate-800 bg-slate-950/40' : 'border-[#e8ebf2] bg-slate-50'">
                        <h4 class="font-black text-sm" x-text="t.label"></h4>
                        <p class="text-[11px] text-slate-500" x-text="templateHelp[t.type]"></p>
                        <p class="text-[11px] text-slate-500">إصدار القالب: <span x-text="t.version"></span> — عدد الأعمدة: <span x-text="t.columns.length"></span></p>
                        <a :href="templateUrl(t.type)" data-import-download class="inline-block px-4 py-2 rounded-xl bg-[#14268d] text-white text-xs font-bold">تنزيل القالب</a>
                    </div>
                </template>
            </div>
        </div>

        {{-- رفع ملف --}}
        <div x-show="tab === 'upload'" x-cloak data-import-panel="upload" class="space-y-4">
            <div class="flex flex-wrap gap-3 items-end">
                <label class="text-xs font-bold space-y-1"><span>نوع الملف</span>
                    <select x-model="uploadForm.template_type" class="px-3 py-2 rounded-lg border text-xs font-bold block" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                        <template x-for="t in templates" :key="t.type"><option :value="t.type" x-text="t.label"></option></template>
                    </select></label>
                <label class="text-xs font-bold space-y-1"><span>الملف (xlsx أو csv)</span>
                    <input type="file" x-ref="importFile" accept=".xlsx,.csv" class="block text-xs"></label>
                <label class="text-xs font-bold space-y-1"><span>أو اسم ملف من صندوق الملفات الكبيرة</span>
                    <input type="text" x-model="uploadForm.inbox_file" placeholder="مثال: students-2018.xlsx" class="px-3 py-2 rounded-lg border text-xs block w-64" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <button type="button" @click="uploadFile()" :disabled="busy" data-import-upload class="px-5 py-2 rounded-xl bg-[#14268d] text-white text-xs font-bold disabled:opacity-50">رفع وفحص الملف</button>
            </div>
            <p class="text-[11px] text-slate-500">يُرفض الملف قبل أي معالجة إذا كان إصدار القالب أحدث من المدعوم أو ينقصه عمود مطلوب، ويذكر النظام اسم العمود.</p>
        </div>

        {{-- الدفعات --}}
        <div x-show="tab === 'batches'" x-cloak data-import-panel="batches" class="space-y-5">
            <div class="overflow-x-auto rounded-2xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                <table class="w-full text-xs text-right" data-import-batches-table>
                    <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'">
                        <tr><th class="px-3 py-2.5 font-black">رقم الدفعة</th><th class="px-3 py-2.5 font-black">النوع</th><th class="px-3 py-2.5 font-black">الملف</th><th class="px-3 py-2.5 font-black">الحالة</th><th class="px-3 py-2.5 font-black">الصفوف</th><th class="px-3 py-2.5 font-black">الأخطاء</th><th class="px-3 py-2.5 font-black">التحذيرات</th><th class="px-3 py-2.5 font-black"></th></tr>
                    </thead>
                    <tbody>
                        <template x-for="b in batches" :key="b.id">
                            <tr class="border-t" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                                <td class="px-3 py-2.5 font-mono" x-text="b.public_no"></td>
                                <td class="px-3 py-2.5" x-text="b.template_label"></td>
                                <td class="px-3 py-2.5" x-text="b.original_file_name"></td>
                                <td class="px-3 py-2.5"><span class="px-2 py-0.5 rounded-full text-[10px] font-black bg-slate-200 text-slate-700" x-text="b.status_label"></span></td>
                                <td class="px-3 py-2.5" x-text="b.rows_total"></td>
                                <td class="px-3 py-2.5 font-bold text-rose-700" x-text="b.error_count"></td>
                                <td class="px-3 py-2.5 font-bold text-amber-700" x-text="b.warning_count"></td>
                                <td class="px-3 py-2.5"><button type="button" @click="openBatch(b.id)" class="px-3 py-1 rounded-lg border text-[11px] font-bold">فتح</button></td>
                            </tr>
                        </template>
                        <tr x-show="batches.length === 0"><td colspan="8" class="px-3 py-6 text-center text-slate-500 font-bold">لا توجد دفعات بعد.</td></tr>
                    </tbody>
                </table>
            </div>
            <div x-show="batchTotal > 50" x-cloak class="flex items-center gap-3 text-xs font-bold" data-import-batches-pager>
                <button type="button" @click="loadBatches(batchPage - 1)" :disabled="batchPage <= 1" class="px-3 py-1 rounded-lg border disabled:opacity-50">السابق</button>
                <span>صفحة <span x-text="batchPage"></span> من <span x-text="pageCount(batchTotal, 50)"></span></span>
                <button type="button" @click="loadBatches(batchPage + 1)" :disabled="batchPage >= pageCount(batchTotal, 50)" class="px-3 py-1 rounded-lg border disabled:opacity-50">التالي</button>
            </div>

            <div x-show="batchDetail" x-cloak data-import-detail class="p-5 rounded-2xl border space-y-4" :class="darkMode ? 'border-slate-800 bg-slate-950/40' : 'border-[#e8ebf2] bg-slate-50'">
                <template x-if="batchDetail">
                    <div class="space-y-4">
                        <div class="flex flex-wrap gap-4 items-center justify-between">
                            <div>
                                <h4 class="font-black text-base"><span x-text="batchDetail.public_no"></span> — <span x-text="batchDetail.template_label"></span></h4>
                                <p class="text-[11px] text-slate-500">الملف: <span x-text="batchDetail.original_file_name"></span>
                                    <template x-if="batchDetail.parent_public_no"><span> — تصحيح للدفعة <span x-text="batchDetail.parent_public_no"></span></span></template></p>
                            </div>
                            <span class="px-3 py-1 rounded-full text-xs font-black bg-slate-200 text-slate-700" x-text="batchDetail.status_label"></span>
                        </div>

                        <div>
                            <div class="h-2.5 rounded-full bg-slate-200 overflow-hidden"><div class="h-full bg-[#14268d]" :style="'width:' + batchDetail.progress_percent + '%'"></div></div>
                            <p class="text-[11px] text-slate-500 mt-1">التقدم <span x-text="batchDetail.progress_percent"></span>% — المرحلة: <span x-text="batchDetail.phase_label || '—'"></span> — الوقت المتبقي: <span x-text="etaText(batchDetail.eta_seconds)"></span></p>
                        </div>

                        <div class="grid grid-cols-2 md:grid-cols-4 gap-3 text-xs">
                            <div class="p-3 rounded-xl border"><div class="text-slate-500 font-bold">الصفوف</div><div class="text-lg font-black" x-text="batchDetail.rows_total"></div></div>
                            <div class="p-3 rounded-xl border"><div class="text-slate-500 font-bold">أخطاء حاجبة</div><div class="text-lg font-black text-rose-700" x-text="batchDetail.error_count"></div></div>
                            <div class="p-3 rounded-xl border"><div class="text-slate-500 font-bold">تحذيرات</div><div class="text-lg font-black text-amber-700" x-text="batchDetail.warning_count"></div></div>
                            <div class="p-3 rounded-xl border"><div class="text-slate-500 font-bold">الدفعة الأم</div><div class="text-lg font-black" x-text="batchDetail.parent_public_no || '—'"></div></div>
                        </div>

                        <div><a :href="originalUrl()" data-import-original class="inline-block px-4 py-2 rounded-xl border text-xs font-bold">تنزيل الملف الأصلي</a></div>

                        <div x-show="batchDetail.awaiting_run && !batchDetail.too_large_for_http" class="flex flex-wrap items-center gap-3">
                            <button type="button" @click="runSlices()" :disabled="runningSlices || !hasPermission('import.execute')" data-import-run class="px-5 py-2 rounded-xl bg-[#14268d] text-white text-xs font-bold disabled:opacity-50">متابعة التحقق من الدفعة</button>
                            <span x-show="runningSlices" class="text-xs font-bold text-slate-500">جارٍ التحقق، لا تغلق الصفحة...</span>
                        </div>
                        <div x-show="batchDetail.awaiting_run && batchDetail.too_large_for_http" class="p-3 rounded-xl border border-amber-300 bg-amber-50 text-amber-900 text-xs space-y-2">
                            <p class="font-bold">الدفعة كبيرة على التشغيل من المتصفح. شغّلها على الخادم ليلاً بالأمر التالي، ثم عد هنا لمتابعة التقدم:</p>
                            <code class="block p-2 rounded-lg bg-white text-[11px] break-all" dir="ltr" x-text="batchDetail.artisan_command"></code>
                            <button type="button" @click="copyCommand()" class="px-3 py-1 rounded-lg border text-[11px] font-bold">نسخ الأمر</button>
                            <button type="button" @click="openBatch(batchDetail.id)" class="px-3 py-1 rounded-lg border text-[11px] font-bold">تحديث الحالة</button>
                        </div>

                        <div x-show="batchDetail.issue_counts && batchDetail.issue_counts.length" class="space-y-2">
                            <h5 class="font-black text-xs">ملخص الملاحظات</h5>
                            <div class="flex flex-wrap gap-2">
                                <template x-for="c in batchDetail.issue_counts" :key="c.code + c.severity">
                                    <span class="px-3 py-1 rounded-full text-[11px] font-bold" :class="issueClass(c.severity)"><span x-text="c.label"></span>: <span x-text="c.count"></span></span>
                                </template>
                            </div>
                            <div class="flex flex-wrap gap-2 pt-1">
                                <a :href="reportUrl()" data-import-report class="px-4 py-2 rounded-xl border text-xs font-bold">تنزيل تقرير الأخطاء والتحذيرات</a>
                                <span x-show="hasPermission('import.upload')" class="flex items-center gap-2">
                                    <input type="file" x-ref="resubmitFile" accept=".xlsx,.csv" class="text-xs">
                                    <button type="button" @click="uploadFile(null, batchDetail.id)" :disabled="busy" data-import-resubmit class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold disabled:opacity-50">رفع الملف المصحّح</button>
                                </span>
                            </div>
                        </div>

                        <div x-show="summary" x-cloak data-import-summary class="p-4 rounded-xl border space-y-2 text-xs">
                            <h5 class="font-black">ملخص المراجعة الفنية</h5>
                            <div class="grid grid-cols-2 md:grid-cols-4 gap-2">
                                <div class="p-2 rounded-lg border">طلبة جدد: <b x-text="summary && summary.new_students"></b></div>
                                <div class="p-2 rounded-lg border">مطابقون لطلبة موجودين: <b x-text="summary && summary.matched_students"></b></div>
                                <div class="p-2 rounded-lg border">قيود: <b x-text="summary && summary.enrollments"></b></div>
                                <div class="p-2 rounded-lg border">درجات: <b x-text="summary && summary.marks"></b></div>
                                <div class="p-2 rounded-lg border">أخطاء حاجبة: <b class="text-rose-700" x-text="summary && summary.errors"></b></div>
                                <div class="p-2 rounded-lg border">تحذيرات: <b class="text-amber-700" x-text="summary && summary.warnings"></b></div>
                                <div class="p-2 rounded-lg border">مطابقات معلّقة: <b x-text="summary && summary.pending_matches"></b></div>
                                <div class="p-2 rounded-lg border">فروق النتائج: <b x-text="summary && summary.discrepancies"></b></div>
                            </div>
                        </div>

                        <div x-show="matches.length" x-cloak data-import-matches class="p-4 rounded-xl border space-y-3 text-xs">
                            <h5 class="font-black">مطابقات تحتاج قراراً (<span x-text="matchTotal"></span>)</h5>
                            <p class="text-slate-500 font-bold">لا يُدمج أي طالب آلياً. اختر لكل صف: ربطه بطالب موجود، أو إنشاؤه جديداً، أو تجاوزه. لا يُعدَّل أي حقل في ملف الطالب الحي إلا إذا اخترت «استبدال» له صراحةً.</p>
                            <template x-for="it in matches" :key="it.row_id">
                                <div class="p-3 rounded-xl border space-y-2" x-show="matchChoice[it.row_id]">
                                    <div class="font-black">الصف <span x-text="it.file_row_no"></span> — <span x-text="it.name"></span> <span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[11px]" x-text="it.match_label"></span></div>
                                    <template x-for="c in it.candidates" :key="c.student_id">
                                        <div class="p-2 rounded-lg border space-y-1">
                                            <label class="flex items-center gap-2 font-bold"><input type="radio" :name="'cand' + it.row_id" :value="c.student_id" x-model="matchChoice[it.row_id].student_id"> <span x-text="c.name"></span> — <span x-text="c.birth_date"></span> <span x-show="c.national_id" x-text="'(' + c.national_id + ')'"></span></label>
                                            <template x-for="d in c.differences" :key="d.field">
                                                <div class="flex flex-wrap items-center gap-2 pr-6">
                                                    <span class="font-bold" x-text="d.label"></span>: الحالي «<span x-text="d.live || '—'"></span>» / في الملف «<span x-text="d.imported"></span>»
                                                    <select x-show="d.overwritable && matchChoice[it.row_id].decision === 'link' && String(matchChoice[it.row_id].student_id) === String(c.student_id)" x-model="matchChoice[it.row_id].fields[d.field]" class="px-2 py-1 rounded-lg border text-[11px]">
                                                        <option value="keep">إبقاء الحالي</option><option value="overwrite">استبدال بقيمة الملف</option>
                                                    </select>
                                                </div>
                                            </template>
                                        </div>
                                    </template>
                                    <div class="flex flex-wrap items-center gap-2">
                                        <select x-model="matchChoice[it.row_id].decision" class="px-2 py-1 rounded-lg border text-[11px]"><option value="">— القرار —</option><option value="link">ربط بالطالب المحدد</option><option value="create">إنشاء طالب جديد</option><option value="skip">تجاوز الصف</option></select>
                                        <button type="button" @click="resolveMatch(it)" data-import-resolve class="px-3 py-1.5 rounded-lg bg-[#14268d] text-white text-[11px] font-bold">حفظ القرار</button>
                                    </div>
                                </div>
                            </template>
                        </div>

                        <div x-show="hasPermission('import.approve') && summary && ['validated','needs_review'].indexOf(batchDetail.status) !== -1" x-cloak data-import-approval class="p-4 rounded-xl border space-y-2 text-xs">
                            <h5 class="font-black">الاعتماد أو الرفض</h5>
                            <p class="text-slate-500 font-bold">الاعتماد لا يكتب أي بيانات حية؛ يلزم معتمِد غير من رفع الملف، ونسخة احتياطية موثّقة عمرها أقل من ساعة، ثم إجراء تنفيذ صريح منفصل.</p>
                            <textarea x-model="approveForm.note" rows="2" placeholder="ملاحظة الاعتماد: ما الذي راجعته؟" class="w-full px-3 py-2 rounded-lg border text-xs"></textarea>
                            <div x-show="summary && summary.years && summary.years.length" data-import-result-modes class="space-y-1">
                                <p class="font-black">نتيجة كل عام</p>
                                <p class="text-slate-500 font-bold">الرسمية: النتيجة المسجلة في الملف، مع نتيجة محسوبة للمقارنة. المحسوبة: يحسبها النظام بقواعد العام المنشورة.</p>
                                <template x-for="y in ((summary && summary.years) || [])" :key="y">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-bold" x-text="y"></span>
                                        <select x-model="resultModes[y]" class="px-2 py-1 rounded-lg border text-[11px]"><option value="official_with_parallel">رسمية مع مقارنة</option><option value="computed">محسوبة</option></select>
                                        <span x-show="modeErrors[y]" class="text-rose-700 font-bold" x-text="modeErrors[y]"></span>
                                    </div>
                                </template>
                            </div>
                            <label x-show="summary && summary.requires_ack_warnings" class="flex items-center gap-2 font-bold"><input type="checkbox" x-model="approveForm.ack"> راجعت التحذيرات وأقرّ بها</label>
                            <div class="flex flex-wrap gap-2 items-center">
                                <button type="button" @click="approveBatch()" :disabled="!summary || !summary.can_approve" data-import-approve class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold disabled:opacity-50">اعتماد الدفعة</button>
                                <input type="text" x-model="rejectReason" placeholder="سبب الرفض" class="px-3 py-2 rounded-lg border text-xs">
                                <button type="button" @click="rejectBatch()" data-import-reject class="px-4 py-2 rounded-xl border border-rose-300 text-rose-700 text-xs font-bold">رفض الدفعة</button>
                            </div>
                        </div>

                        <div x-show="hasPermission('import.execute') && ['approved','executing','failed'].indexOf(batchDetail.status) !== -1" x-cloak data-import-execute class="p-4 rounded-xl border border-amber-300 bg-amber-50 text-amber-900 space-y-2 text-xs">
                            <h5 class="font-black">تنفيذ الدفعة (كتابة حية)</h5>
                            <p class="font-bold" x-show="batchDetail.status === 'approved'">هذا الإجراء يكتب بيانات تاريخية في سجلات النظام الحية على أجزاء قصيرة. لا يُغيّر ما هو موجود، ويمكن إيقافه واستئنافه. الدفعات الكبيرة تُنفَّذ ليلاً من الخادم.</p>
                            <p class="font-bold text-rose-700" x-show="batchDetail.status === 'failed'" x-text="batchDetail.last_error"></p>
                            <div class="h-2 rounded-full bg-white border overflow-hidden"><div class="h-2 bg-emerald-600" :style="'width:' + (batchDetail.progress_percent || 0) + '%'"></div></div>
                            <div class="flex flex-wrap items-center gap-3">
                                <button type="button" x-show="!batchDetail.too_large_for_http" @click="executeBatch()" :disabled="executing" data-import-execute-btn class="px-4 py-2 rounded-xl bg-amber-600 text-white text-xs font-bold disabled:opacity-50" x-text="batchDetail.status === 'approved' ? 'تنفيذ الدفعة الآن' : 'استئناف التنفيذ'"></button>
                                <span x-show="batchDetail.too_large_for_http" class="font-bold">الدفعة كبيرة: نفّذها على الخادم ليلاً بالأمر أدناه مع <code dir="ltr">--execute</code>.</span>
                                <code x-show="batchDetail.too_large_for_http" class="block p-2 rounded-lg bg-white text-[11px] break-all" dir="ltr" x-text="batchDetail.artisan_command + ' --execute'"></code>
                                <span x-show="executing" class="font-bold">جارٍ التنفيذ، لا تغلق الصفحة...</span>
                            </div>
                        </div>

                        <div x-show="hasPermission('import.rollback') && ['executed','failed','rolling_back'].indexOf(batchDetail.status) !== -1" x-cloak data-import-rollback class="p-4 rounded-xl border border-rose-300 bg-rose-50 text-rose-900 space-y-2 text-xs">
                            <h5 class="font-black">التراجع عن الدفعة</h5>
                            <p class="font-bold">لا يُحذف أي سجل: تُبطَل السجلات المستوردة فتختفي من الشاشات، وتُستعاد الحقول التي استُبدلت في طلبة موجودين. يُمنع التراجع إن استُعملت السجلات في عملية لاحقة (تعديل درجة، وثيقة صادرة، ترحيل، اعتماد مركزي).</p>
                            <ul class="list-disc pr-5" x-show="rollbackUsages.length"><template x-for="u in rollbackUsages" :key="u.code"><li class="font-bold text-rose-700"><span x-text="u.label"></span> (<span x-text="u.count"></span>)</li></template></ul>
                            <div class="flex flex-wrap gap-2 items-center">
                                <input type="text" x-model="rollbackReason" placeholder="سبب التراجع (إلزامي)" class="px-3 py-2 rounded-lg border text-xs w-72">
                                <button type="button" x-show="!batchDetail.too_large_for_http" @click="rollbackBatch()" :disabled="rollingBack" data-import-rollback-btn class="px-4 py-2 rounded-xl bg-rose-700 text-white text-xs font-bold disabled:opacity-50">تراجع عن الدفعة</button>
                                <code x-show="batchDetail.too_large_for_http" class="block p-2 rounded-lg bg-white text-[11px] break-all" dir="ltr">php artisan import:rollback <span x-text="batchDetail.id"></span> --reason="..."</code>
                            </div>
                        </div>

                        <div x-show="hasPermission('import.discrepancies.review') && ['executed','rolled_back'].indexOf(batchDetail.status) !== -1" x-cloak data-import-discrepancies class="p-4 rounded-xl border bg-white space-y-2 text-xs">
                            <div class="flex items-center justify-between">
                                <h5 class="font-black">مقارنة النتائج الرسمية بالحساب الموازي</h5>
                                <div class="flex gap-2">
                                    <select x-model="discrepancyFilter" @change="loadDiscrepancies(1)" class="px-2 py-1 rounded-lg border font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                                        <option value="open">غير المراجَعة</option><option value="all">الكل</option>
                                    </select>
                                    <button type="button" @click="loadDiscrepancies(1)" data-import-discrepancies-load class="px-3 py-1 rounded-lg border font-bold">عرض الفروق</button>
                                    <button type="button" @click="downloadDiscrepancies()" data-import-discrepancies-report class="px-3 py-1 rounded-lg border font-bold">تنزيل تقرير المقارنة</button>
                                </div>
                            </div>
                            <p class="text-slate-500">النتيجة الرسمية القديمة تبقى كما صدرت؛ المراجعة هنا لا تغيّرها.</p>
                            <p x-show="discrepancyTotal === 0 && discrepancyLoaded" class="font-bold text-emerald-700">لا فروق.</p>
                            <table class="w-full" x-show="discrepancies.length">
                                <thead><tr class="text-slate-500"><th class="text-right">الطالب</th><th class="text-right">العام</th><th class="text-right">نوع الفرق</th><th class="text-right">الرسمي</th><th class="text-right">المحسوب</th><th class="text-right">المراجعة</th><th></th></tr></thead>
                                <tbody><template x-for="d in discrepancies" :key="d.id"><tr class="border-t">
                                    <td x-text="d.student_name"></td><td x-text="d.year_name"></td><td><span x-text="d.kind_label"></span> <span x-text="d.subject_name || ''"></span></td>
                                    <td x-text="d.official_value"></td><td x-text="d.computed_value"></td><td x-text="d.review_label"></td>
                                    <td><input type="text" x-model="discrepancyNote[d.id]" placeholder="ملاحظة" class="px-2 py-1 border rounded w-32">
                                        <button type="button" @click="reviewDiscrepancy(d.id, 'accepted_official')" class="px-2 py-1 rounded border font-bold">اعتماد الرسمي</button>
                                        <button type="button" @click="reviewDiscrepancy(d.id, 'escalated')" class="px-2 py-1 rounded border font-bold">تصعيد</button></td>
                                </tr></template></tbody>
                            </table>
                            <div x-show="discrepancyTotal > discPerPage" class="flex items-center gap-3 font-bold" data-import-discrepancies-pager>
                                <button type="button" @click="loadDiscrepancies(discPage - 1)" :disabled="discPage <= 1" class="px-3 py-1 rounded-lg border disabled:opacity-50">السابق</button>
                                <span>صفحة <span x-text="discPage"></span> من <span x-text="pageCount(discrepancyTotal, discPerPage)"></span></span>
                                <button type="button" @click="loadDiscrepancies(discPage + 1)" :disabled="discPage >= pageCount(discrepancyTotal, discPerPage)" class="px-3 py-1 rounded-lg border disabled:opacity-50">التالي</button>
                            </div>
                        </div>

                        <div class="space-y-2">
                            <div class="flex flex-wrap gap-2 items-end">
                                <h5 class="font-black text-xs ml-auto">صفوف الملف (<span x-text="batchRowsTotal"></span>)</h5>
                                <label class="text-[11px] font-bold">حالة الصف
                                    <select x-model="rowFilter.status" @change="loadRows(1)" class="px-2 py-1 rounded-lg border text-[11px] block" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                                        <option value="">الكل</option><option value="valid">سليم</option><option value="invalid">به أخطاء</option><option value="pending">بانتظار التحقق</option>
                                    </select></label>
                                <label class="text-[11px] font-bold">الشدة
                                    <select x-model="rowFilter.severity" @change="loadRows(1)" class="px-2 py-1 rounded-lg border text-[11px] block" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                                        <option value="">الكل</option><option value="blocker">أخطاء حاجبة</option><option value="warning">تحذيرات</option>
                                    </select></label>
                            </div>
                            <div class="overflow-x-auto rounded-xl border max-h-96 overflow-y-auto" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                                <table class="w-full text-[11px] text-right" data-import-rows-table>
                                    <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-white text-slate-600'">
                                        <tr><th class="px-3 py-2 font-black">رقم الصف في الملف</th><th class="px-3 py-2 font-black">البيانات</th><th class="px-3 py-2 font-black">الحالة</th><th class="px-3 py-2 font-black">الملاحظات</th></tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="r in batchRows" :key="r.id">
                                            <tr class="border-t align-top" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                                                <td class="px-3 py-2 font-black" x-text="r.file_row_no"></td>
                                                <td class="px-3 py-2" x-text="rowValues(r.values)"></td>
                                                <td class="px-3 py-2"><span x-text="r.status_label"></span><span class="block text-slate-500" x-show="r.match_status !== 'none'" x-text="r.match_label"></span></td>
                                                <td class="px-3 py-2 space-y-1">
                                                    <template x-for="i in r.issues" :key="i.message">
                                                        <div class="px-2 py-1 rounded-lg" :class="issueClass(i.severity)"><strong x-text="i.label"></strong> — <span x-text="i.message"></span></div>
                                                    </template>
                                                </td>
                                            </tr>
                                        </template>
                                        <tr x-show="batchRows.length === 0"><td colspan="4" class="px-3 py-5 text-center text-slate-500 font-bold">لا صفوف مطابقة.</td></tr>
                                    </tbody>
                                </table>
                            </div>
                            <div x-show="batchRowsTotal > 100" class="flex items-center gap-3 text-xs font-bold" data-import-rows-pager>
                                <button type="button" @click="loadRows(rowPage - 1)" :disabled="rowPage <= 1" class="px-3 py-1 rounded-lg border disabled:opacity-50">السابق</button>
                                <span>صفحة <span x-text="rowPage"></span> من <span x-text="pageCount(batchRowsTotal, 100)"></span></span>
                                <button type="button" @click="loadRows(rowPage + 1)" :disabled="rowPage >= pageCount(batchRowsTotal, 100)" class="px-3 py-1 rounded-lg border disabled:opacity-50">التالي</button>
                            </div>
                        </div>
                    </div>
                </template>
            </div>
        </div>

        {{-- جداول الرموز --}}
        <div x-show="tab === 'codes'" x-cloak data-import-panel="codes" class="space-y-4">
            <div class="flex flex-wrap gap-2">
                <template x-for="key in mapOrder" :key="key">
                    <button type="button" @click="pickCodeType(key)" class="px-3 py-1.5 rounded-xl border text-xs font-bold" :class="codeType === key ? 'bg-[#14268d] text-white border-[#14268d]' : ''" x-text="mapLabels[key]"></button>
                </template>
            </div>
            <p x-show="codeType === 'year'" class="text-[11px] p-3 rounded-xl border border-amber-300 bg-amber-50 text-amber-900 font-bold">جدول الأعوام قيم مقترحة تحتاج مراجعة ضد محضر العميل: فجوة العام 2018-2019 وإزاحة السنوات الهجرية 1438-1440. عدّل السنة الهجرية والميلادية للسطر المعني قبل أول استيراد.</p>

            <div class="flex flex-wrap gap-3 items-end">
                <input type="text" x-model="codeSearch" @keydown.enter="loadCodes()" placeholder="بحث بالرمز أو الاسم" class="px-3 py-2 rounded-lg border text-xs w-56" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                <button type="button" @click="loadCodes()" class="px-4 py-2 rounded-xl border text-xs font-bold">بحث</button>
                <button type="button" @click="newCode()" data-import-code-new class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold mr-auto">إضافة رمز</button>
            </div>

            <div class="overflow-x-auto rounded-2xl border max-h-96 overflow-y-auto" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                <table class="w-full text-xs text-right" data-import-codes-table>
                    <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'">
                        <tr><th class="px-3 py-2.5 font-black">الرمز أو الاسم القديم</th><th class="px-3 py-2.5 font-black">المقابل في النظام</th><th class="px-3 py-2.5 font-black">الحالة</th><th class="px-3 py-2.5 font-black">ملاحظة</th><th class="px-3 py-2.5 font-black"></th></tr>
                    </thead>
                    <tbody>
                        <template x-for="c in codeItems" :key="c.id">
                            <tr class="border-t" :class="[darkMode ? 'border-slate-800' : 'border-[#e8ebf2]', c.is_active ? '' : 'opacity-60']">
                                <td class="px-3 py-2 font-bold" x-text="codeLabel(c)"></td>
                                <td class="px-3 py-2" x-text="targetLabel(c)"></td>
                                <td class="px-3 py-2"><span class="px-2 py-0.5 rounded-full text-[10px] font-black" :class="c.is_active ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-700'" x-text="c.is_active ? 'فعّال' : 'معطّل'"></span></td>
                                <td class="px-3 py-2 text-slate-500" x-text="c.note || ''"></td>
                                <td class="px-3 py-2 space-x-2 space-x-reverse whitespace-nowrap">
                                    <button type="button" @click="editCode(c)" class="px-3 py-1 rounded-lg border text-[11px] font-bold">تعديل</button>
                                    <button type="button" x-show="c.is_active" @click="askDeactivate(c)" class="px-3 py-1 rounded-lg border border-rose-300 text-rose-700 text-[11px] font-bold">تعطيل</button>
                                </td>
                            </tr>
                        </template>
                        <tr x-show="codeItems.length === 0"><td colspan="5" class="px-3 py-6 text-center text-slate-500 font-bold">لا رموز في هذا الجدول.</td></tr>
                    </tbody>
                </table>
            </div>
            <p class="text-[11px] text-slate-500">لا يوجد حذف لسطور الرموز: السطر المستعمل في الدفعات يبقى ويُعطَّل فقط، وكل تغيير يُسجَّل بسببه في سجل التدقيق.</p>

            <div x-show="codeForm" x-cloak data-import-code-form class="p-5 rounded-2xl border space-y-3" :class="darkMode ? 'border-slate-800 bg-slate-950/40' : 'border-[#e8ebf2] bg-slate-50'">
                <template x-if="codeForm">
                    <div class="space-y-3">
                        <h5 class="font-black text-sm" x-text="(codeForm.id ? 'تعديل سطر في جدول ' : 'إضافة سطر إلى جدول ') + mapLabels[codeForm.map_type]"></h5>
                        <p x-show="codeDetail && codeDetail.in_use" class="text-[11px] p-2 rounded-lg bg-amber-100 text-amber-900 font-bold">هذا الرمز استُعمل في صفوف استيراد: لا يمكن تغيير رمزه أو اسمه، ويمكن تعديل المقابل أو تعطيله.</p>
                        <div class="grid md:grid-cols-3 gap-3">
                            <label class="text-xs font-bold space-y-1"><span>الرمز في الملفات القديمة</span>
                                <input type="text" x-model="codeForm.external_code" :disabled="codeDetail && codeDetail.in_use" class="px-3 py-2 rounded-lg border text-xs block w-full" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                            <label class="text-xs font-bold space-y-1" x-show="codeForm.map_type === 'subject'"><span>الاسم التاريخي للمقرر</span>
                                <input type="text" x-model="codeForm.historical_name" :disabled="codeDetail && codeDetail.in_use" class="px-3 py-2 rounded-lg border text-xs block w-full" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                            <label class="text-xs font-bold space-y-1" x-show="needsTarget(codeForm.map_type)"><span>المقابل في النظام</span>
                                <select x-model="codeForm.target_id" class="px-3 py-2 rounded-lg border text-xs block w-full" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                                    <option value="">— بلا مقابل (يبقى معطّلاً) —</option>
                                    <template x-for="o in targetChoices()" :key="o.id"><option :value="o.id" x-text="o.name || o.default_name"></option></template>
                                </select></label>
                            <label class="text-xs font-bold space-y-1" x-show="!needsTarget(codeForm.map_type)"><span>القيمة المقابلة</span>
                                <select x-model="codeForm.internal_code" class="px-3 py-2 rounded-lg border text-xs block w-full" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                                    <option value="">— اختر —</option>
                                    <template x-for="v in internalChoices(codeForm.map_type)" :key="v"><option :value="v" x-text="internalLabels[v]"></option></template>
                                </select></label>
                            <label class="text-xs font-bold space-y-1" x-show="codeForm.map_type === 'year'"><span>السنة الميلادية</span>
                                <input type="number" x-model="codeForm.gregorian_year" class="px-3 py-2 rounded-lg border text-xs block w-full" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                            <label class="text-xs font-bold space-y-1" x-show="codeForm.map_type === 'year'"><span>السنة الهجرية</span>
                                <input type="number" x-model="codeForm.hijri_year" class="px-3 py-2 rounded-lg border text-xs block w-full" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                            <label class="text-xs font-bold flex items-center gap-2 pt-5"><input type="checkbox" x-model="codeForm.is_active" class="rounded"><span>فعّال</span></label>
                        </div>
                        <label class="text-xs font-bold space-y-1 block"><span>ملاحظة</span>
                            <input type="text" x-model="codeForm.note" class="px-3 py-2 rounded-lg border text-xs block w-full" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                        <label class="text-xs font-bold space-y-1 block"><span>سبب التغيير (إلزامي، يُسجَّل في سجل التدقيق)</span>
                            <textarea x-model="codeForm.reason" rows="2" class="px-3 py-2 rounded-lg border text-xs block w-full" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></textarea></label>
                        <div class="flex gap-2">
                            <button type="button" @click="saveCode()" :disabled="busy" data-import-code-save class="px-5 py-2 rounded-xl bg-[#14268d] text-white text-xs font-bold disabled:opacity-50">حفظ</button>
                            <button type="button" @click="codeForm = null; codeDetail = null" class="px-5 py-2 rounded-xl border text-xs font-bold">إلغاء</button>
                        </div>
                    </div>
                </template>
            </div>

            <div x-show="deactivateTarget" x-cloak data-import-deactivate class="p-5 rounded-2xl border border-rose-300 bg-rose-50 space-y-2">
                <p class="text-xs font-black text-rose-900">تعطيل الرمز «<span x-text="deactivateTarget ? codeLabel(deactivateTarget) : ''"></span>»؟ لن يُقبل في الملفات الجديدة، وتبقى الدفعات السابقة كما هي.</p>
                <textarea x-model="deactivateReason" rows="2" placeholder="سبب التعطيل (إلزامي)" class="px-3 py-2 rounded-lg border text-xs block w-full bg-white"></textarea>
                <div class="flex gap-2">
                    <button type="button" @click="confirmDeactivate()" class="px-5 py-2 rounded-xl bg-rose-600 text-white text-xs font-bold">تأكيد التعطيل</button>
                    <button type="button" @click="deactivateTarget = null" class="px-5 py-2 rounded-xl border text-xs font-bold bg-white">إلغاء</button>
                </div>
            </div>

            <div x-show="codeType === 'subject' && unmappedNames.length" x-cloak data-import-bulk class="p-5 rounded-2xl border space-y-3" :class="darkMode ? 'border-slate-800 bg-slate-950/40' : 'border-[#e8ebf2] bg-slate-50'">
                <h5 class="font-black text-sm">ربط جماعي لأسماء مقررات قديمة لم يجدها التحقق</h5>
                <p class="text-[11px] text-slate-500">لكل اسم: اختر مقرراً من الكتالوج، أو أنشئ مقرراً تاريخياً بلا رمز رسمي (لا يؤثر على النتائج).</p>
                <template x-for="l in bulkLinks" :key="l.historical_name">
                    <div class="flex flex-wrap gap-3 items-center text-xs">
                        <strong class="w-56" x-text="l.historical_name"></strong>
                        <select x-model="l.subject_id" class="px-2 py-1.5 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                            <option value="">— مقرر من الكتالوج —</option>
                            <template x-for="s in (codeOptions ? codeOptions.subjects : [])" :key="s.id"><option :value="s.id" x-text="s.name"></option></template>
                        </select>
                        <label class="flex items-center gap-1"><input type="checkbox" x-model="l.create_legacy" class="rounded"><span>إنشاء مقرر تاريخي</span></label>
                        <select x-show="l.create_legacy" x-model="l.study_year_id" class="px-2 py-1.5 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                            <option value="">— المستوى —</option>
                            <template x-for="y in (codeOptions ? codeOptions.study_years : [])" :key="y.id"><option :value="y.id" x-text="y.name"></option></template>
                        </select>
                    </div>
                </template>
                <textarea x-model="bulkReason" rows="2" placeholder="سبب الربط (إلزامي)" class="px-3 py-2 rounded-lg border text-xs block w-full" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></textarea>
                <button type="button" @click="submitBulk()" class="px-5 py-2 rounded-xl bg-[#14268d] text-white text-xs font-bold">حفظ الربط</button>
            </div>
        </div>
    </div>
</div>
