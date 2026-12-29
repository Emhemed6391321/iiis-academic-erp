{{-- 003 T081, redrawn in 2.45.0: the one version in force for the year on top, the marks it refuses under it, then the other versions.
     Logic: public/js/academic-structure.js. Publish, withdraw and apply need rules.publish; a new draft needs rules.edit; the rest is read-only (rules.view). --}}
@php($acUser = auth()->user())
@php($canEditRules = $acUser && $acUser->hasPermission('rules.edit'))
@php($canPublishRules = $acUser && $acUser->hasPermission('rules.publish'))
<div x-show="currentSection === 'ac_rulesets'" x-cloak data-ac-screen="rulesets" class="se space-y-6">
    <header class="se-head">
        <div>
            <h2>قواعد الأعوام</h2>
            <p>لكل عام إصدار واحد منشور، تُرصد به الدرجات وتُحسب به النتائج. نشر إصدار آخر يسحب السابق إلى مسودة.</p>
        </div>
        <div class="se-head-actions">
            @include('dashboard.partials.academic_year_picker', ['model' => 'ac.ruleSetYearId', 'onChange' => 'acLoadRuleSets()'])
            @if($canEditRules)
            <button type="button" data-ac-write="version-create" class="se-btn" x-show="acVersions().length" @click="acToggleNewVersion()" :disabled="acYearClosed(ac.ruleSetYearId)">إصدار جديد</button>
            @endif
        </div>
    </header>

@include('partials.page-guide', ['key' => 'dash.rule_sets', 'steps' => [
    'اختر العام الدراسي. إن لم توجد قواعد له اضغط «تنزيل القواعد الافتراضية»؛ تنزل مسودة قابلة للتعديل.',
    'لتصحيح خطأ في المنشور اضغط «سحب إلى مسودة»، أو اضغط «إصدار جديد» لتعديل نسخة منه ويبقى المنشور سارياً حتى تنشر النسخة.',
    'عدّل المسودة من «تعديل القواعد»، ثم اضغط «تحقق»؛ أي خطأ يمنع النشر.',
    'اضغط «نشر». تظهر لك قبل التأكيد أعداد الكشوف والدرجات التي تتأثر.',
    'الدرجات التي لا تناسب القاعدة الجديدة تظهر في «درجات تحتاج تصحيحاً»، وتُصحَّح من كشف الرصد.',
], 'tips' => [
    'النشر لا يغيّر درجة ولا يحذفها؛ يغيّر الحد الأعلى للخانات فقط.',
    'الإصدار الذي اعتُمدت به نتائج نهائية يصير مجمّداً ولا يُسحب. أنشئ منه إصداراً جديداً؛ يسري على الفروع التي لم تُعتمد نتائجها نهائياً.',
    'قبل النشر أكمل في «سياسة العام» مهلة التظلم وطريقة احتساب أيامها ومعالجة الغياب بعذر وأدنى سن للانتساب.',
]])

    @include('dashboard.partials.academic_notice', ['screen' => 'rulesets'])

    @if($canEditRules)
    <section x-show="ac.newVersion.open" x-cloak data-ac-form="version-create" class="se-panel">
        <div class="se-panel-head"><h3>إصدار جديد</h3></div>
        <div class="se-panel-body space-y-4">
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <label class="se-field"><span>يبدأ من</span>
                    <select x-model="ac.newVersion.source_version_id" class="se-input">
                        <template x-for="v in acVersions()" :key="v.id"><option :value="v.id" :selected="String(v.id) === String(ac.newVersion.source_version_id)" x-text="'نسخة من الإصدار ' + v.version_no + ' (' + acStatusLabel(v.status) + ')'"></option></template>
                        <option value="">إصدار فارغ بلا قواعد</option>
                    </select></label>
                <label class="se-field md:col-span-2"><span>سبب الإصدار (مطلوب)</span>
                    <input type="text" x-model="ac.newVersion.reason" maxlength="500" class="se-input" placeholder="مثال: تصحيح توزيع درجات الرياضيات"></label>
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="button" class="se-btn se-btn--primary" @click="acCreateVersion()" :disabled="ac.busy.rulesets">إنشاء المسودة</button>
                <button type="button" class="se-btn" @click="ac.newVersion.open = false">إلغاء</button>
            </div>
        </div>
    </section>
    @endif

    {{-- no rules at all for the year --}}
    <section class="se-panel" x-show="ac.ruleSetsLoaded && ac.ruleSetYearId && !acVersions().length && !ac.busy.rulesets" x-cloak>
        <div class="se-panel-body space-y-3">
            <h3>لا توجد قواعد لهذا العام</h3>
            <p class="se-sub">تُنزَّل القواعد الافتراضية كمسودة، تعدّلها ثم تنشرها.</p>
            @if($canEditRules)
            <button type="button" data-ac-write="default-rules" class="se-btn se-btn--primary" x-show="!acYearClosed(ac.ruleSetYearId)" @click="acInstallDefaultRules()" :disabled="ac.busy.rulesets">تنزيل القواعد الافتراضية</button>
            @endif
        </div>
    </section>

    {{-- the version in force --}}
    <section class="se-panel" x-show="acVersions().length" x-cloak data-ac-in-force>
        <template x-if="acInForce()">
            <div>
                <div class="se-panel-head">
                    <div>
                        <h3>الإصدار الساري: <span x-text="acInForce().version_no"></span> <span class="se-tag se-tag--ok" x-text="acStatusLabel(acInForce().status)"></span></h3>
                        <p class="se-sub"><span x-text="acInForce().published_at ? 'نُشر في ' + acStamp(acInForce().published_at) : ''"></span><span x-show="acInForce().change_reason" x-text="' · ' + (acInForce().change_reason || '')"></span></p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" class="se-btn se-btn--sm" data-ac-action="open-editor" @click="acOpenInEditor(acInForce().id)">عرض القواعد</button>
                        <a class="se-btn se-btn--sm" data-ac-action="print" :href="acPrintUrl(acInForce().id)" target="_blank" rel="noopener">طباعة</a>
                        @if($canPublishRules)
                        <button type="button" data-ac-write="version-withdraw" class="se-btn se-btn--sm se-btn--danger" x-show="acInForce().status === 'PUBLISHED' && !acYearClosed(ac.ruleSetYearId)" @click="ac.withdrawForm = { id: acInForce().id, reason: '' }">سحب إلى مسودة</button>
                        @endif
                    </div>
                </div>
                <div class="se-panel-body space-y-3" x-show="acInForce().status === 'FROZEN' || ac.ruleSheets.outdated || ac.withdrawForm.id">
                    <p class="se-sub" x-show="acInForce().status === 'FROZEN'">اعتُمدت بهذا الإصدار نتائج نهائية فلا يُعدَّل ولا يُسحب. لتغيير القواعد أنشئ منه إصداراً جديداً وعدّله ثم انشره؛ يسري على الفروع التي لم تُعتمد نتائجها نهائياً.</p>
                    <div class="se-note se-note--warn flex flex-wrap items-center justify-between gap-3" x-show="ac.ruleSheets.outdated" data-ac-outdated>
                        <span x-text="'كشوف رصد مفتوحة بإصدار آخر: ' + ac.ruleSheets.outdated + '. طبّق عليها الإصدار الساري لتتوحد الحدود.'"></span>
                        @if($canPublishRules)
                        <button type="button" data-ac-write="version-apply" class="se-btn se-btn--sm" x-show="!acYearClosed(ac.ruleSetYearId)" @click="acAskPublish(acInForce())" :disabled="ac.busy.rulesets">تطبيق على الكشوف</button>
                        @endif
                    </div>
                    @if($canPublishRules)
                    <div class="se-well space-y-3" x-show="ac.publishing.id === acInForce().id" data-ac-form="version-apply">
                        <h4>تطبيق الإصدار <span x-text="acInForce().version_no"></span> على كشوف العام</h4>
                        <ul class="text-sm space-y-1 list-disc ps-5"><template x-for="line in acImpactLines(true)" :key="line"><li x-text="line"></li></template></ul>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" class="se-btn se-btn--primary" @click="acConfirmPublish()" :disabled="ac.busy.rulesets || !ac.publishing.impact">تطبيق</button>
                            <button type="button" class="se-btn" @click="acCancelPublish()">إلغاء</button>
                        </div>
                    </div>
                    <div class="se-well space-y-3" x-show="ac.withdrawForm.id" data-ac-form="version-withdraw">
                        <h4>سحب الإصدار <span x-text="acInForce().version_no"></span> إلى مسودة</h4>
                        <ul class="text-sm space-y-1 list-disc ps-5">
                            <li>تبقى الدرجات المرصودة كما هي.</li>
                            <li x-show="!acFrozenBehind()">لا يُفتح كشف جديد ولا يُعتمد كشف حتى تنشر القواعد من جديد.</li>
                            <li x-show="acFrozenBehind()" x-text="acFrozenBehind() ? 'يعود الإصدار المجمّد ' + acFrozenBehind().version_no + ' سارياً حتى تنشر غيره.' : ''"></li>
                            <li>النتائج التي لم تُعتمد نهائياً تحتاج إعادة حساب بعد النشر.</li>
                        </ul>
                        <label class="se-field"><span>سبب السحب (مطلوب)</span>
                            <input type="text" x-model="ac.withdrawForm.reason" maxlength="500" class="se-input" placeholder="مثال: خطأ في توزيع درجات الفترة الثانية"></label>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" class="se-btn se-btn--primary" @click="acConfirmWithdraw()" :disabled="ac.busy.rulesets">سحب إلى مسودة</button>
                            <button type="button" class="se-btn" @click="ac.withdrawForm = { id: null, reason: '' }">إلغاء</button>
                        </div>
                    </div>
                    @endif
                </div>
            </div>
        </template>
        <template x-if="!acInForce()">
            <div class="se-panel-body space-y-2">
                <h3>لا يوجد إصدار منشور لهذا العام</h3>
                <p class="se-sub">لا يُفتح كشف رصد جديد ولا يُعتمد كشف حتى تنشر أحد الإصدارات أدناه.</p>
            </div>
        </template>
    </section>

    {{-- marks the version in force refuses: told here, corrected in the mark sheet --}}
    <section class="se-panel" x-show="ac.ruleSheets.to_correct.length" x-cloak data-ac-to-correct>
        <div class="se-panel-head">
            <div>
                <h3>درجات تحتاج تصحيحاً <span class="se-tag se-tag--bad" x-text="acMarksToCorrect()"></span></h3>
                <p class="se-sub">درجات أعلى من الحد في القواعد السارية. تُصحَّح من الكشف نفسه، ولا يُعتمد الكشف قبل تصحيحها. إن كانت فترة الرصد مغلقة فمدّدها للفرع من «فترات التقييم»، وإن لم تكن لصفة قيد الطالب (نظامي أو انتساب) قاعدة فأضفها وانشرها.</p>
            </div>
        </div>
        <div class="overflow-x-auto" style="max-height:26rem">
            <table class="se-table">
                <thead><tr><th>الفرع</th><th>المرحلة</th><th>المقرر</th><th>الفترة</th><th>حالة الكشف</th><th>عدد الدرجات</th><th></th></tr></thead>
                <tbody>
                    <template x-for="s in ac.ruleSheets.to_correct" :key="s.id">
                        <tr>
                            <td x-text="s.branch || '—'"></td><td x-text="s.level || '—'"></td><td x-text="s.subject || '—'"></td><td x-text="s.period"></td>
                            <td x-text="s.status"></td><td x-text="s.marks"></td>
                            <td><a class="se-link" :href="'/marks/sheets/' + s.id" target="_blank" rel="noopener">فتح الكشف</a></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </section>

    {{-- drafts, and frozen versions no longer in force --}}
    <section class="se-panel" x-show="acOtherVersions().length" x-cloak>
        <div class="se-panel-head"><h3>إصدارات أخرى</h3></div>
        <div class="overflow-x-auto">
            <table class="se-table">
                <thead><tr><th>الإصدار</th><th>الحالة</th><th>السبب</th><th></th></tr></thead>
                <template x-for="v in acOtherVersions()" :key="v.id">
                    <tbody>
                        <tr data-ac-version-row>
                            <td x-text="v.version_no"></td>
                            <td><span class="se-tag" x-text="acStatusLabel(v.status)"></span> <span class="se-muted" x-show="v.status === 'DRAFT' && v.first_used_at">سبق استعماله في الرصد</span></td>
                            <td x-text="v.change_reason || '—'"></td>
                            <td>
                                <div class="flex flex-wrap justify-end gap-2">
                                    <button type="button" class="se-btn se-btn--sm" data-ac-action="open-editor" @click="acOpenInEditor(v.id)" x-text="v.status === 'DRAFT' && hasPermission('rules.edit') && !acYearClosed(ac.ruleSetYearId) ? 'تعديل' : 'عرض'"></button>
                                    <button type="button" class="se-btn se-btn--sm" data-ac-action="validate" x-show="v.status === 'DRAFT'" @click="acValidateVersion(v.id)" :disabled="ac.busy.rulesets">تحقق</button>
                                    <a class="se-btn se-btn--sm" data-ac-action="print" :href="acPrintUrl(v.id)" target="_blank" rel="noopener">طباعة</a>
                                    @if($canPublishRules)
                                    <button type="button" data-ac-write="version-publish" class="se-btn se-btn--sm" x-show="v.status === 'DRAFT' && !acYearClosed(ac.ruleSetYearId)" @click="acAskPublish(v)" :disabled="ac.busy.rulesets">نشر</button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                        @if($canPublishRules)
                        <tr x-show="ac.publishing.id === v.id" data-ac-form="version-publish">
                            <td colspan="4">
                                <div class="se-well space-y-3">
                                    <h4>نشر الإصدار <span x-text="v.version_no"></span></h4>
                                    <ul class="text-sm space-y-1 list-disc ps-5"><template x-for="line in acImpactLines(false)" :key="line"><li x-text="line"></li></template></ul>
                                    <div class="flex flex-wrap gap-2">
                                        <button type="button" class="se-btn se-btn--primary" @click="acConfirmPublish()" :disabled="ac.busy.rulesets || !ac.publishing.impact">نشر الإصدار</button>
                                        <button type="button" class="se-btn" @click="acCancelPublish()">إلغاء</button>
                                    </div>
                                </div>
                            </td>
                        </tr>
                        @endif
                        {{-- live validator output; an error stops publishing --}}
                        <tr x-show="ac.validation.versionId === v.id" data-ac-validation>
                            <td colspan="4">
                                <div class="se-well space-y-2">
                                    <div class="flex items-center justify-between gap-3">
                                        <h4>نتيجة التحقق</h4>
                                        <button type="button" class="se-link" @click="ac.validation = { versionId: null, errors: [], warnings: [] }">إخفاء</button>
                                    </div>
                                    <p class="se-sub" x-show="!ac.validation.errors.length && !ac.validation.warnings.length">لا أخطاء ولا تنبيهات. يمكن نشر الإصدار.</p>
                                    <ul class="text-sm space-y-1">
                                        <template x-for="e in ac.validation.errors" :key="e.path + e.code"><li><span class="se-tag se-tag--bad">خطأ</span> <span x-text="acArabicize(e.message)"></span> <span class="se-muted" x-text="acPathLabel(e.path)"></span></li></template>
                                        <template x-for="w in ac.validation.warnings" :key="w.path + w.code"><li><span class="se-tag se-tag--warn">تنبيه</span> <span x-text="acArabicize(w.message)"></span> <span class="se-muted" x-text="acPathLabel(w.path)"></span></li></template>
                                    </ul>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </template>
            </table>
        </div>
    </section>

    @include('dashboard.sections.rule_compare')
</div>
