{{-- 003 T081: value-by-value comparison of two versions of the year's rule set (read-only, rules.view). Included by rule_sets.blade.php. --}}
<section data-ac-compare class="se-panel" x-show="acVersions().length > 1" x-cloak>
    <div class="se-panel-head"><h3>مقارنة إصدارين</h3></div>
    <div class="se-panel-body space-y-4">
        <div class="flex flex-wrap items-end gap-4">
            <label class="se-field"><span>الإصدار الأول</span>
                <select x-model="ac.compare.a" class="se-input">
                    <option value="">اختر</option>
                    <template x-for="v in acVersions()" :key="v.id"><option :value="v.id" x-text="'الإصدار ' + v.version_no + ' (' + acStatusLabel(v.status) + ')'"></option></template>
                </select></label>
            <label class="se-field"><span>الإصدار الثاني</span>
                <select x-model="ac.compare.b" class="se-input">
                    <option value="">اختر</option>
                    <template x-for="v in acVersions()" :key="v.id"><option :value="v.id" x-text="'الإصدار ' + v.version_no + ' (' + acStatusLabel(v.status) + ')'"></option></template>
                </select></label>
            <button type="button" data-ac-action="compare" class="se-btn" @click="acRunCompare()" :disabled="ac.busy.rulesets">قارن</button>
        </div>
        <div x-show="ac.compare.result" x-cloak class="se-table-wrap" style="max-height:32rem">
            <table class="se-table">
                <thead><tr><th>البند</th><th>التغيير</th><th>الإصدار الأول</th><th>الإصدار الثاني</th></tr></thead>
                <tbody>
                    <template x-for="d in (ac.compare.result ? ac.compare.result.differences : [])" :key="d.path">
                        <tr>
                            <td x-text="acPathLabel(d.path)"></td>
                            <td><span class="se-tag" x-text="acChangeLabel(d.change)"></span></td>
                            <td x-text="acShowValue(d.a)"></td>
                            <td x-text="acShowValue(d.b)"></td>
                        </tr>
                    </template>
                    <tr x-show="ac.compare.result && !ac.compare.result.differences.length"><td colspan="4" class="se-muted">الإصداران متطابقان في كل القيم.</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</section>
