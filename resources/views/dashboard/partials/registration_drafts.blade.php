{{-- 002 US2 (FR-008): "my drafts" strip of the registration wizard. Drafts keep what was typed; nothing is ever deleted. --}}
<div class="px-6 py-2 border-b border-slate-100 dark:border-slate-800 text-[0.6875rem] flex flex-wrap items-center gap-3" data-reg-drafts>
    <button type="button" @click="regWizard.draftsOpen = !regWizard.draftsOpen; if (regWizard.draftsOpen) regLoadDrafts()"
            class="px-3 py-1 rounded-lg border border-slate-300 dark:border-slate-600 font-bold text-slate-600 dark:text-slate-300">
        مسوداتي (<span x-text="regWizard.drafts.length"></span>)
    </button>
    <span class="text-slate-400" x-show="regWizard.draftId && regWizard.savedAt">آخر حفظ للمسودة: <span x-text="regWizard.savedAt"></span></span>
    <span class="text-amber-600 font-bold" x-show="regWizard.stale">المسودة عُدّلت من نافذة أخرى — حدّث الصفحة.</span>
    <span class="text-amber-700 font-bold" x-show="regWizard.warnings.length > 0">تنبيه: هذه الهوية مسجلة سابقاً (لا يمنع الحفظ).</span>

    <div x-show="regWizard.draftsOpen" x-cloak class="basis-full space-y-1.5">
        <p x-show="regWizard.drafts.length === 0" class="text-slate-400">لا توجد مسودات محفوظة.</p>
        <template x-for="d in regWizard.drafts" :key="d.id">
            <div class="flex items-center justify-between gap-2 p-2 rounded-xl bg-slate-50 dark:bg-slate-800/40 border border-slate-200 dark:border-slate-700">
                <div class="min-w-0">
                    <span class="font-bold text-slate-800 dark:text-slate-200" x-text="d.title || 'مسودة بلا اسم'"></span>
                    <span class="text-slate-400"> — الخطوة <span x-text="d.current_step"></span> — <span x-text="d.files_count"></span> ملف</span>
                </div>
                <div class="flex items-center gap-1.5">
                    <button type="button" @click="regResume(d.id)" class="px-2.5 py-1 rounded-lg bg-primary text-white font-bold">استئناف</button>
                    <button type="button" @click="regDiscardDraft(d.id)" class="px-2.5 py-1 rounded-lg text-rose-600 font-bold">إلغاء</button>
                </div>
            </div>
        </template>
    </div>
</div>
