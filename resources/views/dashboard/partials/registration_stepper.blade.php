{{-- 002 US2: the five registration steps. A step is enabled only when every earlier step is complete; the rules come from the
     server's requirement settings through public/js/registration-wizard.js (fail-closed if that file is missing). --}}
<div class="flex items-center gap-1.5 px-6 py-2.5 bg-slate-50/80 dark:bg-slate-800/40 border-b border-slate-100 dark:border-slate-800 overflow-x-auto"
     role="tablist" aria-label="خطوات التسجيل" data-reg-stepper>
    <template x-for="step in regSteps()" :key="step.n">
        <button type="button" role="tab" data-reg-step
                :disabled="step.n > regMaxUnlocked()"
                :tabindex="step.n > regMaxUnlocked() ? -1 : 0"
                :aria-disabled="step.n > regMaxUnlocked() ? 'true' : 'false'"
                :aria-selected="regTabIndex() === step.n ? 'true' : 'false'"
                @click="regGoStep(step.n)"
                @keydown="regKeyGuard($event, step.n)"
                class="px-3 py-1.5 rounded-xl font-bold text-xs flex items-center gap-2 transition-all flex-shrink-0 disabled:opacity-40 disabled:cursor-not-allowed"
                :class="regTabIndex() === step.n ? 'bg-[#2b78a5] text-white shadow-sm' : 'text-slate-600 dark:text-slate-400 hover:bg-slate-200/60 dark:hover:bg-slate-700/60'">
            <span x-text="step.label"></span>
            <span x-show="step.done && step.n < 5" class="w-1.5 h-1.5 rounded-full bg-emerald-400"></span>
            <span x-show="step.n > regMaxUnlocked()" aria-hidden="true">🔒</span>
        </button>
    </template>
</div>

<!-- Fail closed: without the wizard module the steps stay locked; nothing falls back to ungated tabs -->
<div x-show="regWizard.missing" x-cloak class="px-6 py-2 bg-rose-50 text-rose-700 text-xs font-bold border-b border-rose-200">
    تعذر تحميل معالج التسجيل، حدّث الصفحة (Ctrl+F5) ثم أعد المحاولة.
</div>
<div x-show="regWizard.loadError" x-cloak class="px-6 py-2 bg-amber-50 text-amber-800 text-xs font-bold border-b border-amber-200 flex items-center justify-between gap-3">
    <span x-text="regWizard.loadError"></span>
    <button type="button" @click="regResolve()" class="px-3 py-1 rounded-lg bg-amber-600 text-white">إعادة المحاولة</button>
</div>
