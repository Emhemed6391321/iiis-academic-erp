{{-- 002 US2: footer of the registration wizard. The approval button exists ONLY on step 5 and is enabled only when every
     mandatory field and document is complete. The server re-validates everything regardless (RegistrationSubmissionService). --}}
<div x-show="regWizard.canApprove === false" x-cloak data-reg-no-approval
     class="p-3 rounded-xl border border-slate-300 bg-slate-50 text-slate-700 text-[0.6875rem] font-bold">
    صلاحية اعتماد التسجيل من الفرع غير متاحة لحسابك؛ يمكنك حفظ الملف كمسودة فقط، ويُعتمد التسجيل من مستخدم مخوّل.
</div>

<div x-show="regTabIndex() === 5 && !regCanApprove() && regWizard.canApprove !== false" x-cloak data-reg-missing
     class="p-3 rounded-xl border border-amber-300 bg-amber-50 text-amber-900 text-[0.6875rem] font-bold space-y-1">
    <div>لا يمكن اعتماد التسجيل قبل استيفاء ما يلي:</div>
    <ul class="list-disc pr-5 space-y-0.5">
        <template x-for="(m, i) in regMissingList()" :key="i">
            <li><span x-text="'الخطوة ' + m.step + ': ' + m.text"></span></li>
        </template>
    </ul>
</div>

{{-- Steps 1-4: the "next" button is disabled until the step is complete, so say exactly what is still missing
     (otherwise the click silently does nothing). --}}
<div x-show="regTabIndex() < 5 && !regStepComplete(regTabIndex())" x-cloak data-reg-step-missing
     class="p-3 rounded-xl border border-amber-300 bg-amber-50 text-amber-900 text-[0.6875rem] font-bold space-y-1">
    <div>لإكمال هذه الخطوة والانتقال للتالية أكمل ما يلي:</div>
    <ul class="list-disc pr-5 space-y-0.5">
        <template x-for="(m, i) in regMissingList().filter(x => Number(x.step) === regTabIndex())" :key="i">
            <li><span x-text="m.text"></span></li>
        </template>
    </ul>
</div>

<div class="pt-4 border-t border-slate-100 dark:border-slate-800 flex items-center justify-between gap-3">
    <div class="flex items-center gap-2">
        <button type="button" x-show="regTabIndex() > 1" @click="regPrev()"
                class="px-4 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 font-bold hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors">
            ← الخطوة السابقة
        </button>
        <button type="button" x-show="regTabIndex() < 5" @click="regNext()" :disabled="!regStepComplete(regTabIndex())"
                class="px-4 py-2.5 rounded-xl bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-200 font-bold hover:bg-slate-200 dark:hover:bg-slate-700 transition-colors disabled:opacity-40 disabled:cursor-not-allowed">
            الخطوة التالية →
        </button>
    </div>

    <div class="flex items-center gap-3">
        <button type="button" @click="regSaveDraft(true)" :disabled="regWizard.saving"
                class="px-4 py-2.5 rounded-xl border border-slate-300 dark:border-slate-600 text-slate-600 dark:text-slate-300 font-bold hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors disabled:opacity-50">
            💾 حفظ كمسودة
        </button>
        <button type="button" @click="createStudentModal.open = false; stopCamera();"
                class="px-4 py-2.5 rounded-xl text-slate-500 hover:text-slate-700 dark:hover:text-slate-300 font-bold transition-colors">
            إلغاء
        </button>
        <!-- Step 5 only: on any other step the button does not exist, so Enter cannot submit the form -->
        <template x-if="regTabIndex() === 5 && regWizard.canApprove !== false">
            <button type="submit" :disabled="!regCanApprove()" data-reg-approve
                    class="px-6 py-2.5 rounded-xl bg-gradient-to-r from-primary to-primary-dark hover:brightness-110 text-white font-black shadow-lg shadow-blue-900/25 transition-all flex items-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed cursor-pointer">
                <svg x-show="createStudentModal.submitting" class="w-4 h-4 animate-spin" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                <span x-text="createStudentModal.submitting ? 'جاري الحفظ...' : '💾 اعتماد التسجيل'"></span>
            </button>
        </template>
    </div>
</div>
