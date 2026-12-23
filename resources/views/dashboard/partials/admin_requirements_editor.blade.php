{{-- 002 US2 (FR-011): editor of the registration requirements (mandatory fields/documents) and of the core-field list.
     Logic: registrationRequirementsEditor() in public/js/registration-wizard.js. Every save is ledgered with a reason. --}}
<div x-data="registrationRequirementsEditor()" class="space-y-6" data-reg-requirements-editor>
    <div class="p-6 rounded-[20px] border space-y-5"
         :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-sm'">
        <div class="border-b pb-4" :class="darkMode ? 'border-slate-800' : 'border-slate-100'">
            <h3 class="font-bold text-sm" :class="darkMode ? 'text-white' : 'text-slate-800'">📋 متطلبات التسجيل (البيانات والمستندات الإلزامية)</h3>
            <p class="text-xs text-slate-400 mt-0.5">تقرؤها استمارة التسجيل والخادم معاً. التعديل يسري فوراً دون تحديث للمنظومة، ويُسجَّل في سجل التدقيق مع السبب.</p>
        </div>

        <p x-show="!ed.loaded" class="text-xs text-slate-400">جاري التحميل…</p>

        <template x-if="ed.loaded">
            <div class="space-y-6">
                <div>
                    <h4 class="font-bold text-xs mb-2">الحقول</h4>
                    <div class="space-y-1.5">
                        <template x-for="(f, i) in ed.req.fields" :key="i">
                            <div class="flex flex-wrap items-center gap-3 p-2 rounded-xl border text-xs" :class="darkMode ? 'border-slate-800' : 'border-slate-200'">
                                <span class="font-bold min-w-[8rem]" x-text="fieldLabel(f.key)"></span>
                                <span class="text-slate-400" x-text="whenText(f.when)"></span>
                                <label class="flex items-center gap-1">الخطوة
                                    <select x-model.number="f.step" class="rounded-lg border px-1 py-0.5" :class="darkMode ? 'bg-slate-800 border-slate-700' : 'bg-white border-slate-300'">
                                        <template x-for="n in [1,2,3,4]" :key="n"><option :value="n" x-text="n"></option></template>
                                    </select>
                                </label>
                                <label class="flex items-center gap-1"><input type="checkbox" x-model="f.required"> إلزامي</label>
                                <button type="button" @click="removeField(i)" class="text-rose-600 font-bold mr-auto">حذف</button>
                            </div>
                        </template>
                    </div>
                    <div class="flex items-center gap-2 mt-2 text-xs">
                        <select x-model="ed.addField" class="rounded-lg border px-2 py-1" :class="darkMode ? 'bg-slate-800 border-slate-700' : 'bg-white border-slate-300'">
                            <option value="">— إضافة حقل —</option>
                            <template x-for="(meta, key) in ed.fieldCatalog" :key="key"><option :value="key" x-text="meta.label"></option></template>
                        </select>
                        <button type="button" @click="addFieldRow()" class="px-3 py-1 rounded-lg bg-slate-200 text-slate-800 font-bold">إضافة</button>
                    </div>
                </div>

                <div>
                    <h4 class="font-bold text-xs mb-2">المستندات</h4>
                    <div class="space-y-1.5">
                        <template x-for="(d, i) in ed.req.documents" :key="i">
                            <div class="flex flex-wrap items-center gap-3 p-2 rounded-xl border text-xs" :class="darkMode ? 'border-slate-800' : 'border-slate-200'">
                                <span class="font-bold min-w-[8rem]" x-text="ed.docTypes[d.type] || d.type"></span>
                                <span class="text-slate-400" x-text="whenText(d.when)"></span>
                                <label class="flex items-center gap-1"><input type="checkbox" x-model="d.required"> إلزامي</label>
                                <button type="button" @click="removeDoc(i)" class="text-rose-600 font-bold mr-auto">حذف</button>
                            </div>
                        </template>
                    </div>
                    <div class="flex items-center gap-2 mt-2 text-xs">
                        <select x-model="ed.addDoc" class="rounded-lg border px-2 py-1" :class="darkMode ? 'bg-slate-800 border-slate-700' : 'bg-white border-slate-300'">
                            <option value="">— إضافة نوع مستند —</option>
                            <template x-for="(label, type) in ed.docTypes" :key="type"><option :value="type" x-text="label"></option></template>
                        </select>
                        <button type="button" @click="addDocRow()" class="px-3 py-1 rounded-lg bg-slate-200 text-slate-800 font-bold">إضافة</button>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-3 text-xs">
                    <input type="text" x-model="ed.reason" placeholder="سبب التعديل (5 أحرف على الأقل)" class="flex-1 min-w-[14rem] rounded-xl border px-3 py-2"
                           :class="darkMode ? 'bg-slate-800 border-slate-700 text-white' : 'bg-white border-slate-300'">
                    <button type="button" @click="save()" :disabled="ed.saving || ed.reason.trim().length < 5"
                            class="px-5 py-2 rounded-xl bg-primary-dark text-white font-black disabled:opacity-50">حفظ المتطلبات</button>
                </div>

                <div class="border-t pt-4" :class="darkMode ? 'border-slate-800' : 'border-slate-100'">
                    <h4 class="font-bold text-xs mb-2">الحقول الأساسية (تُقفل بعد القيد ولا تُعدَّل إلا عبر الإدارة العامة)</h4>
                    <div class="flex flex-wrap gap-2 text-xs">
                        <template x-for="key in ed.coreCatalog" :key="key">
                            <label class="flex items-center gap-1 px-2 py-1 rounded-lg border" :class="darkMode ? 'border-slate-700' : 'border-slate-200'">
                                <input type="checkbox" :checked="ed.core.includes(key)" @change="toggleCore(key)"> <span x-text="key"></span>
                            </label>
                        </template>
                    </div>
                    <div class="flex flex-wrap items-center gap-3 text-xs mt-3">
                        <input type="text" x-model="ed.coreReason" placeholder="سبب التعديل (5 أحرف على الأقل)" class="flex-1 min-w-[14rem] rounded-xl border px-3 py-2"
                               :class="darkMode ? 'bg-slate-800 border-slate-700 text-white' : 'bg-white border-slate-300'">
                        <button type="button" @click="saveCore()" :disabled="ed.saving || ed.coreReason.trim().length < 5"
                                class="px-5 py-2 rounded-xl bg-primary-dark text-white font-black disabled:opacity-50">حفظ الحقول الأساسية</button>
                    </div>
                </div>

                <p x-show="ed.message" class="text-xs font-bold text-emerald-600" x-text="ed.message"></p>
                <ul x-show="ed.errors.length > 0" class="text-xs font-bold text-rose-600 list-disc pr-5">
                    <template x-for="(e, i) in ed.errors" :key="i"><li x-text="e"></li></template>
                </ul>
            </div>
        </template>
    </div>
</div>
