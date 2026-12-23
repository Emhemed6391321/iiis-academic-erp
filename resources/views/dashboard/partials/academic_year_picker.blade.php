{{-- 003 UI: year selector shared by the academic screens. $model is the Alpine expression holding the year id, $onChange the reload call. --}}
<div class="flex items-center gap-2 px-3 py-1.5 rounded-lg border bg-slate-50/80 dark:bg-slate-800/80" :class="darkMode ? 'border-slate-700' : 'border-slate-200'">
    <span class="text-xs font-medium text-slate-500 dark:text-slate-400">العام الدراسي:</span>
    <select x-model="{{ $model }}" @change="{{ $onChange }}" data-ac-year-select
            class="bg-transparent text-xs font-semibold text-primary-dark dark:text-sky-400 outline-none cursor-pointer">
        <option value="">— اختر العام —</option>
        {{-- grouped by the year's state: the working year, the years to come, the past years newest first (acPickerYears) --}}
        <optgroup label="العام الحالي">
            <template x-for="y in acPickerYears('current')" :key="y.id">
                <option :value="y.id" x-text="y.name" class="text-slate-800 dark:text-slate-200 dark:bg-slate-900"></option>
            </template>
        </optgroup>
        <optgroup label="أعوام قادمة" x-show="acPickerYears('coming').length">
            <template x-for="y in acPickerYears('coming')" :key="y.id">
                <option :value="y.id" x-text="y.name" class="text-slate-800 dark:text-slate-200 dark:bg-slate-900"></option>
            </template>
        </optgroup>
        <optgroup label="أعوام سابقة" x-show="acPickerYears('past').length">
            <template x-for="y in acPickerYears('past')" :key="y.id">
                <option :value="y.id" x-text="y.name" class="text-slate-800 dark:text-slate-200 dark:bg-slate-900"></option>
            </template>
        </optgroup>
    </select>
</div>
