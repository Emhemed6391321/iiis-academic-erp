{{-- 003 UI: year selector shared by the academic screens. $model is the Alpine expression holding the year id, $onChange the reload call. --}}
<div class="flex items-center gap-2 px-3 py-1.5 rounded-xl border bg-slate-50/80 dark:bg-slate-800/80" :class="darkMode ? 'border-slate-700' : 'border-slate-200'">
    <span class="text-xs font-bold text-slate-500 dark:text-slate-400">العام الدراسي:</span>
    <select x-model="{{ $model }}" @change="{{ $onChange }}" data-ac-year-select
            class="bg-transparent text-xs font-black text-[#14268d] dark:text-sky-400 outline-none cursor-pointer">
        <option value="">— اختر العام —</option>
        {{-- current years first, historical ones in their own group: nothing here changes shared state (the old per-screen toggle did) --}}
        <optgroup label="الأعوام الحالية">
            <template x-for="y in acYearsCurrent()" :key="y.id">
                <option :value="y.id" x-text="y.name + (y.is_current ? ' (النشط)' : '')" class="text-slate-800 dark:text-slate-200 dark:bg-slate-900"></option>
            </template>
        </optgroup>
        <optgroup label="أعوام سابقة" x-show="acYearsPast().length">
            <template x-for="y in acYearsPast()" :key="y.id">
                <option :value="y.id" x-text="y.name" class="text-slate-800 dark:text-slate-200 dark:bg-slate-900"></option>
            </template>
        </optgroup>
    </select>
</div>
