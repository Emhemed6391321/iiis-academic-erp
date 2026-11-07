{{-- 003 UI: year selector shared by the academic screens. $model is the Alpine expression holding the year id, $onChange the reload call. --}}
<div class="flex items-center gap-2 px-3 py-1.5 rounded-xl border bg-slate-50/80 dark:bg-slate-800/80" :class="darkMode ? 'border-slate-700' : 'border-slate-200'">
    <span class="text-xs font-bold text-slate-500 dark:text-slate-400">العام الدراسي:</span>
    <select x-model="{{ $model }}" @change="{{ $onChange }}" data-ac-year-select
            class="bg-transparent text-xs font-black text-[#14268d] dark:text-sky-400 outline-none cursor-pointer">
        <option value="">— اختر العام —</option>
        <template x-for="y in ac.years" :key="y.id">
            <option :value="y.id" x-text="y.name + (y.is_current ? ' (النشط)' : '')" class="text-slate-800 dark:text-slate-200 dark:bg-slate-900"></option>
        </template>
    </select>
</div>
