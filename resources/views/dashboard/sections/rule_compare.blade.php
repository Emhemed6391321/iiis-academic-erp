{{-- 003 T081: value-by-value comparison of two versions of the year's rule set (read-only, rules.view). Included by rule_sets.blade.php. --}}
<div data-ac-compare class="p-4 rounded-2xl border space-y-3" :class="darkMode ? 'border-slate-700 bg-slate-800/40' : 'border-slate-200 bg-slate-50'">
    <h4 class="text-sm font-black">مقارنة إصدارين</h4>
    <div class="grid grid-cols-1 md:grid-cols-4 gap-3 items-end">
        <label class="text-xs font-bold space-y-1"><span>الإصدار (أ)</span>
            <select x-model="ac.compare.a" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                <option value="">— اختر —</option>
                <template x-for="v in acVersions()" :key="v.id"><option :value="v.id" x-text="'الإصدار ' + v.version_no + ' (' + acStatusLabel(v.status) + ')'"></option></template>
            </select></label>
        <label class="text-xs font-bold space-y-1"><span>الإصدار (ب)</span>
            <select x-model="ac.compare.b" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                <option value="">— اختر —</option>
                <template x-for="v in acVersions()" :key="v.id"><option :value="v.id" x-text="'الإصدار ' + v.version_no + ' (' + acStatusLabel(v.status) + ')'"></option></template>
            </select></label>
        <button type="button" data-ac-action="compare" @click="acRunCompare()" :disabled="ac.busy.rulesets" class="px-4 py-2 rounded-xl border text-xs font-bold disabled:opacity-50">قارن</button>
    </div>
    <div x-show="ac.compare.result" x-cloak class="overflow-x-auto rounded-xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
        <table class="w-full text-xs text-right">
            <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-white text-slate-600'"><tr><th class="px-3 py-2 font-black">البند</th><th class="px-3 py-2 font-black">التغيير</th><th class="px-3 py-2 font-black">الإصدار (أ)</th><th class="px-3 py-2 font-black">الإصدار (ب)</th></tr></thead>
            <tbody>
                <template x-for="d in (ac.compare.result ? ac.compare.result.differences : [])" :key="d.path">
                    <tr class="border-t" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                        <td class="px-3 py-2" x-text="acPathLabel(d.path)"></td>
                        <td class="px-3 py-2"><span class="px-2 py-0.5 rounded-full text-[10px] font-black" :class="d.change === 'added' ? 'bg-emerald-100 text-emerald-800' : (d.change === 'removed' ? 'bg-rose-100 text-rose-800' : 'bg-amber-100 text-amber-800')" x-text="acChangeLabel(d.change)"></span></td>
                        <td class="px-3 py-2 font-mono" x-text="acShowValue(d.a)"></td>
                        <td class="px-3 py-2 font-mono" x-text="acShowValue(d.b)"></td>
                    </tr>
                </template>
                <tr x-show="ac.compare.result && !ac.compare.result.differences.length"><td colspan="4" class="px-3 py-5 text-center text-slate-400 font-bold">الإصداران متطابقان في كل القيم.</td></tr>
            </tbody>
        </table>
    </div>
</div>
