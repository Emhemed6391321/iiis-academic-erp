{{-- 002 US3: step-5 review. Shows what is still missing and, when the server answers 409 EXCEPTIONAL_REQUIRED, the exceptional
     panel: every applicable reason, the guardian request upload, the justification and the "طلب تسجيل استثنائي" button.
     Nothing is saved before the request is sent; the reasons are recomputed on the server (a client cannot choose them). --}}
<div x-show="regTabIndex() === 5" x-cloak class="p-3 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/50 text-[0.6875rem] space-y-1" data-reg-summary>
    <div class="font-black text-slate-700 dark:text-slate-200">ملخص قبل الاعتماد</div>
    <div class="text-slate-600 dark:text-slate-300">
        <span x-text="[createStudentModal.form.first_name, createStudentModal.form.father_name, createStudentModal.form.grandfather_name, createStudentModal.form.family_name].filter(Boolean).join(' ')"></span>
        <span class="text-slate-400"> — </span>
        <span x-text="createStudentModal.form.nationality_category === 'OTHER' ? 'غير ليبي (يتطلب اعتماد الإدارة العامة)' : 'ليبي'"></span>
    </div>
    <div class="text-slate-500">عند وجود سبب يستوجب الاعتماد المركزي (سن، جنسية، صف، أو انتهاء فترة التسجيل) تظهر الأسباب كلها ويمكن رفع طلب تسجيل استثنائي.</div>
</div>

{{-- US8: a blind student needs the signed PDF medical report before approval; the exemption is then derived by the server. --}}
<div x-show="regIsBlind()" x-cloak data-reg-blind-note
     class="p-3 rounded-xl border border-amber-300 bg-amber-50 text-amber-900 text-[0.6875rem] font-bold">
    الطالب المكفوف: يلزم التقرير الطبي بصيغة PDF موقّع قبل الاعتماد، وعند الاعتماد يُعفى الطالب من مادة الحاسوب فقط.
</div>

<template x-if="regWizard.exceptional">
<div data-reg-exceptional
     class="p-4 rounded-xl border-2 border-amber-400 bg-amber-50 dark:bg-amber-900/10 text-amber-900 dark:text-amber-200 space-y-3">
    <div class="font-black text-sm">تعذر التسجيل المباشر</div>
    <p class="text-[0.75rem] font-bold" x-text="regWizard.exceptional && regWizard.exceptional.message"></p>
    <ul class="list-disc pr-5 space-y-1 text-[0.75rem]">
        <template x-for="(r, i) in (regWizard.exceptional ? regWizard.exceptional.reasons : [])" :key="i">
            <li><span class="font-black" x-text="r.label"></span>: <span x-text="r.detail"></span></li>
        </template>
    </ul>
    <p class="text-[0.6875rem]">لم تُحفظ أي بيانات ولم يُولَّد رقم قيد. لرفع طلب استثنائي إلى الإدارة العامة ارفع طلب ولي الأمر واكتب السبب.</p>

    <div>
        <label class="block font-bold mb-1 text-[0.75rem]">طلب ولي الأمر <span class="text-rose-500">*</span> <span class="text-slate-500 font-normal">(PDF أو صورة، حتى 10 ميغابايت)</span></label>
        <input type="file" accept="application/pdf,image/*" @change="regExceptionalPickGuardian($event)" data-reg-guardian
               class="block w-full text-[0.75rem] text-slate-700 dark:text-slate-200">
    </div>
    <div>
        <label class="block font-bold mb-1 text-[0.75rem]">سبب الطلب <span class="text-rose-500">*</span> <span class="text-slate-500 font-normal">(10 أحرف على الأقل)</span></label>
        <textarea rows="3" maxlength="2000" x-model="regWizard.exceptional.justification" data-reg-justification
                  class="w-full px-3 py-2 rounded-xl border border-amber-300 bg-white dark:bg-slate-800 text-slate-900 dark:text-white text-[0.75rem] outline-none focus:ring-2 focus:ring-primary"></textarea>
    </div>

    <p class="text-[0.75rem] font-bold text-rose-600" x-show="regWizard.exceptional && regWizard.exceptional.error" x-text="regWizard.exceptional && regWizard.exceptional.error"></p>

    <div class="flex items-center gap-3">
        <button type="button" @click="regSubmitExceptional()" :disabled="!regExceptionalReady()" data-reg-exceptional-submit
                class="px-5 py-2.5 rounded-xl bg-amber-600 hover:bg-amber-700 text-white font-black disabled:opacity-50 disabled:cursor-not-allowed">
            <span x-text="regWizard.exceptional && regWizard.exceptional.submitting ? 'جاري الرفع...' : 'طلب تسجيل استثنائي'"></span>
        </button>
        <button type="button" @click="regExceptionalCancel()" class="px-4 py-2.5 rounded-xl text-slate-600 dark:text-slate-300 font-bold hover:bg-slate-100 dark:hover:bg-slate-800">إلغاء</button>
    </div>
</div>
</template>
