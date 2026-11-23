{{-- 003 T055: subject catalogue (per-year names, active flag, manual equivalents), sections (شعب) and review items. Logic: public/js/academic-structure.js. --}}
@php($acUser = auth()->user())
@php($canManageCatalog = $acUser && $acUser->hasPermission('catalog.manage'))
<div x-show="currentSection === 'ac_subjects'" x-cloak data-ac-screen="subjects" class="space-y-6">
    <div class="p-6 md:p-8 rounded-[20px] border space-y-5" :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 pb-5 border-b" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <div>
                <span class="px-2.5 py-0.5 rounded-[6px] text-[10px] font-black bg-[#14268d]/10 text-[#14268d] dark:bg-blue-950/60 dark:text-blue-300 border border-blue-200 dark:border-blue-800">الأعوام والقواعد</span>
                <h3 class="text-xl md:text-2xl font-black tracking-tight mt-1" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">المقررات والشُّعب</h3>
                <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">المقررات لا تُحذف بل تُعطَّل. اسم المقرر قابل للتعديل لكل عام دراسي دون المساس بالأعوام السابقة.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2.5">
                @include('dashboard.partials.academic_year_picker', ['model' => 'ac.yearId', 'onChange' => 'acLoadCatalog()'])
            </div>
        </div>

@include('partials.page-guide', ['key' => 'dash.subject_catalog', 'steps' => [
    'اختر العام الدراسي من أعلى الصفحة؛ لكل عام مقرراته.',
    'لإضافة مقرر اضغط «إضافة مقرر» وأدخل الاسم والمستوى (والنوع والرمز الرسمي)، ثم «حفظ المقرر».',
    'استعمل فلاتر المستوى والنوع والحالة والبحث للوصول إلى المقرر.',
    '«تعديل / تعطيل» يغيّر الاسم الافتراضي أو يعطّل المقرر، و«اسم العام» يغيّر اسمه في العام المختار فقط.',
    'تبويب «الشُّعب» لإضافة الشعب وتفعيلها، وتبويب «عناصر المراجعة» لما يحتاج مراجعة.',
], 'tips' => [
    'المقررات لا تُحذف بل تُعطَّل.',
    'قواعد المقررات ودرجاتها تُعدَّل في «تعديل القواعد» وليس هنا.',
]])

        <div class="flex gap-2 border-b pb-2" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'" role="tablist">
            <button type="button" role="tab" @click="acCatalogTab('subjects')" data-ac-tab="subjects" class="px-4 py-2 rounded-xl text-xs font-black" :class="ac.catalogTab === 'subjects' ? 'bg-[#14268d] text-white' : 'border'">المقررات</button>
            <button type="button" role="tab" @click="acCatalogTab('sections')" data-ac-tab="sections" class="px-4 py-2 rounded-xl text-xs font-black" :class="ac.catalogTab === 'sections' ? 'bg-[#14268d] text-white' : 'border'">الشُّعب</button>
            <button type="button" role="tab" x-show="hasPermission('catalog.manage') || hasPermission('academic_years.manage') || hasPermission('branch_exam_codes.manage')" @click="acCatalogTab('review')" data-ac-tab="review" class="px-4 py-2 rounded-xl text-xs font-black" :class="ac.catalogTab === 'review' ? 'bg-[#14268d] text-white' : 'border'">عناصر المراجعة</button>
        </div>

        {{-- subjects --}}
        <div x-show="ac.catalogTab === 'subjects'" class="space-y-4">
            @include('dashboard.partials.academic_notice', ['screen' => 'subjects'])
            <div class="flex flex-wrap gap-2.5 items-center">
                <select x-model="ac.subjectFilter.level" @change="acLoadCatalog()" class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">كل المستويات</option><option value="1">المستوى 1</option><option value="2">المستوى 2</option><option value="3">المستوى 3</option>
                </select>
                <select x-model="ac.subjectFilter.kind" @change="acLoadCatalog()" class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">كل الأنواع</option><option value="CURRENT">حالي</option><option value="LEGACY">تاريخي</option>
                </select>
                <select x-model="ac.subjectFilter.status" @change="acSaveSubjectFilter()" data-ac-subject-status class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="">كل الحالات</option><option value="active">مفعّل</option><option value="inactive">معطّل</option>
                </select>
                <input type="search" x-model="ac.subjectFilter.q" @input="acSaveSubjectFilter()" placeholder="بحث بالاسم أو الرمز" class="px-3 py-2 rounded-lg border text-xs w-56" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                @if($canManageCatalog)
                <button type="button" data-ac-write="subject-create" @click="acOpenNewSubject()" class="px-4 py-2.5 rounded-[12px] bg-gradient-to-r from-[#14268d] to-[#2b78a5] text-white text-xs font-bold">إضافة مقرر</button>
                @endif
            </div>

            @if($canManageCatalog)
            <div x-show="ac.newSubject.open" x-cloak data-ac-form="subject-create" class="p-4 rounded-2xl border grid grid-cols-1 md:grid-cols-4 gap-3" :class="darkMode ? 'border-slate-700 bg-slate-800/50' : 'border-slate-200 bg-slate-50'">
                <label class="text-xs font-bold space-y-1 md:col-span-2"><span>اسم المقرر *</span><input type="text" x-model="ac.newSubject.name" maxlength="150" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <label class="text-xs font-bold space-y-1"><span>المستوى *</span>
                    <select x-model="ac.newSubject.study_year_id" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                        <option value="">— اختر —</option>
                        <template x-for="sy in ac.studyYears" :key="sy.id"><option :value="sy.id" x-text="sy.name"></option></template>
                    </select></label>
                <label class="text-xs font-bold space-y-1"><span>النوع</span>
                    <select x-model="ac.newSubject.kind" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"><option value="CURRENT">حالي</option><option value="LEGACY">تاريخي</option></select></label>
                <label class="text-xs font-bold space-y-1"><span>الرمز الرسمي (1101–3112)</span><input type="number" x-model="ac.newSubject.official_code" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <div class="md:col-span-4 flex gap-2">
                    <button type="button" @click="acCreateSubject()" :disabled="ac.busy.subjects" class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold disabled:opacity-50">حفظ المقرر</button>
                    <button type="button" @click="ac.newSubject.open = false" class="px-4 py-2 rounded-xl border text-xs font-bold">إلغاء</button>
                </div>
            </div>

            <div x-show="ac.subjectEdit.id" x-cloak data-ac-form="subject-edit" class="p-4 rounded-2xl border grid grid-cols-1 md:grid-cols-3 gap-3" :class="darkMode ? 'border-slate-700 bg-slate-800/50' : 'border-slate-200 bg-slate-50'">
                <label class="text-xs font-bold space-y-1"><span>الاسم الافتراضي *</span><input type="text" x-model="ac.subjectEdit.name" maxlength="150" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <label class="flex items-center gap-2 text-xs font-bold pt-5"><input type="checkbox" x-model="ac.subjectEdit.is_active" class="rounded"><span>المقرر مفعّل (إلغاء التفعيل يعطّله دون حذف)</span></label>
                <label class="text-xs font-bold space-y-1"><span>السبب (مطلوب عند إلغاء التفعيل، 5 أحرف على الأقل)</span><input type="text" x-model="ac.subjectEdit.reason" maxlength="500" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <div class="md:col-span-3 flex gap-2">
                    <button type="button" @click="acSaveSubject()" :disabled="ac.busy.subjects" class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold disabled:opacity-50">حفظ</button>
                    <button type="button" @click="ac.subjectEdit.id = null" class="px-4 py-2 rounded-xl border text-xs font-bold">إلغاء</button>
                </div>
            </div>

            <div x-show="ac.yearName.id" x-cloak data-ac-form="subject-year-name" class="p-4 rounded-2xl border grid grid-cols-1 md:grid-cols-3 gap-3" :class="darkMode ? 'border-slate-700 bg-slate-800/50' : 'border-slate-200 bg-slate-50'">
                <label class="text-xs font-bold space-y-1 md:col-span-2"><span>اسم المقرر في العام «<span x-text="acYearName(ac.yearId)"></span>» *</span><input type="text" x-model="ac.yearName.name" maxlength="150" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <div class="flex gap-2 items-end">
                    <button type="button" @click="acSaveYearName()" :disabled="ac.busy.subjects" class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold disabled:opacity-50">حفظ اسم العام</button>
                    <button type="button" @click="ac.yearName.id = null" class="px-4 py-2 rounded-xl border text-xs font-bold">إلغاء</button>
                </div>
            </div>
            @endif

            <div class="overflow-x-auto rounded-2xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                <table class="w-full text-xs text-right">
                    <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'">
                        <tr><th class="px-3 py-2.5 font-black">الرمز</th><th class="px-3 py-2.5 font-black">المقرر (في العام المختار)</th><th class="px-3 py-2.5 font-black">الاسم الافتراضي</th><th class="px-3 py-2.5 font-black">المستوى</th><th class="px-3 py-2.5 font-black">النوع</th><th class="px-3 py-2.5 font-black">الحالة</th><th class="px-3 py-2.5 font-black">التكافؤ</th><th class="px-3 py-2.5 font-black">إجراءات</th></tr>
                    </thead>
                    <tbody>
                        <template x-for="s in acFilteredSubjects()" :key="s.id">
                            <tr class="border-t" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'" data-ac-subject-row>
                                <td class="px-3 py-2.5 font-mono" x-text="s.official_code || s.internal_code || '—'"></td>
                                <td class="px-3 py-2.5 font-bold" x-text="s.name"></td>
                                <td class="px-3 py-2.5" x-text="s.default_name"></td>
                                <td class="px-3 py-2.5" x-text="s.level || '—'"></td>
                                <td class="px-3 py-2.5" x-text="s.kind === 'LEGACY' ? 'تاريخي' : 'حالي'"></td>
                                <td class="px-3 py-2.5"><span class="px-2 py-0.5 rounded-full text-[10px] font-black" :class="s.is_active ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-700'" x-text="s.is_active ? 'مفعّل' : 'معطّل'"></span></td>
                                <td class="px-3 py-2.5">
                                    @if($canManageCatalog)
                                    {{-- the server only accepts a manual equivalent for historical (LEGACY) subjects --}}
                                    <template x-if="s.kind === 'LEGACY'">
                                        <select :value="s.equivalent_subject_id || ''" @change="acSetEquivalent(s, $event.target.value)" data-ac-write="subject-equivalent" class="px-2 py-1 rounded border text-[11px] max-w-[260px]" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                                            <option value="">— بلا ربط —</option>
                                            <template x-for="o in acEquivalentTargets(s)" :key="o.id"><option :value="o.id" :selected="o.id === s.equivalent_subject_id" x-text="acSubjectOptionLabel(o)"></option></template>
                                        </select>
                                    </template>
                                    <template x-if="s.kind !== 'LEGACY'">
                                        <span class="text-[11px] text-slate-400" data-ac-equivalent-na title="ربط التكافؤ اليدوي يخص المقررات التاريخية فقط" x-text="s.equivalent_subject_id ? 'مرتبط' : 'لا ينطبق على المقرر الحالي'"></span>
                                    </template>
                                    @else
                                    <span x-text="s.equivalent_subject_id ? 'مرتبط' : '—'"></span>
                                    @endif
                                </td>
                                <td class="px-3 py-2.5">
                                    @if($canManageCatalog)
                                    <div class="flex flex-wrap gap-1.5">
                                        <button type="button" data-ac-write="subject-edit" @click="acStartSubjectEdit(s)" class="px-2.5 py-1 rounded-lg border text-[11px] font-bold">تعديل / تعطيل</button>
                                        <button type="button" data-ac-write="subject-year-name" x-show="!acYearClosed(ac.yearId)" @click="acStartYearName(s)" :disabled="!ac.yearId" class="px-2.5 py-1 rounded-lg border text-[11px] font-bold disabled:opacity-40" :title="ac.yearId ? '' : 'اختر عاماً أولاً'">اسم العام</button>
                                    </div>
                                    @else
                                    <span class="text-[11px] text-slate-400">عرض فقط</span>
                                    @endif
                                </td>
                            </tr>
                        </template>
                        <tr x-show="!acFilteredSubjects().length && !ac.busy.subjects"><td colspan="8" class="px-3 py-6 text-center text-slate-400 font-bold">لا توجد مقررات مطابقة.</td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        {{-- link a legacy course to a catalogue subject (catalog.manage) --}}
        @if($canManageCatalog)
        <div x-show="ac.catalogTab === 'subjects'" class="p-4 rounded-2xl border space-y-3" data-ac-form="course-link" :class="darkMode ? 'border-slate-700 bg-slate-800/40' : 'border-slate-200 bg-slate-50'">
            <h4 class="text-sm font-black">ربط مقرر قديم بالكتالوج</h4>
            <p class="text-[11px] text-slate-500">للمقررات التي تعذّر ربطها آلياً: اختر عاماً ثم المقرر القديم والمقرر الرسمي المقابل له واكتب سبب الربط ليُوثَّق.</p>
            @include('dashboard.partials.academic_notice', ['screen' => 'courselink'])
            <div class="grid grid-cols-1 md:grid-cols-4 gap-3 items-end">
                <label class="text-xs font-bold space-y-1"><span>عام المقرر القديم</span>
                    <select x-model="ac.courseLink.yearId" @change="acLoadCourseLink()" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                        <option value="">— كل الأعوام —</option>
                        <template x-for="y in ac.years" :key="y.id"><option :value="y.id" x-text="y.name"></option></template>
                    </select></label>
                <label class="text-xs font-bold space-y-1"><span>المقرر القديم *</span>
                    <select x-model="ac.courseLink.courseId" @focus="ac.courseLink.loaded || acLoadCourseLink()" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                        <option value="">— اختر —</option>
                        <template x-for="c in ac.courseLink.courses" :key="c.id"><option :value="c.id" x-text="c.code + ' · ' + c.name + (c.subject_id ? ' (مرتبط بـ ' + acCourseSubject(c) + ')' : ' (غير مرتبط)')"></option></template>
                    </select></label>
                <label class="text-xs font-bold space-y-1"><span>المقرر في الكتالوج *</span>
                    <select x-model="ac.courseLink.subjectId" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                        <option value="">— اختر —</option>
                        <template x-for="s in ac.subjects" :key="s.id"><option :value="s.id" x-text="s.name + (s.official_code ? ' (' + s.official_code + ')' : '')"></option></template>
                    </select></label>
                <label class="text-xs font-bold space-y-1"><span>سبب الربط *</span><input type="text" x-model="ac.courseLink.reason" maxlength="500" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
            </div>
            <div class="flex gap-2">
                <button type="button" data-ac-write="course-link" @click="acLinkCourse()" :disabled="ac.busy.courselink" class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold disabled:opacity-50">ربط المقرر</button>
                <button type="button" @click="acLoadCourseLink()" :disabled="ac.busy.courselink" class="px-4 py-2 rounded-xl border text-xs font-bold disabled:opacity-50">تحديث القائمة</button>
            </div>
        </div>
        @endif

        {{-- sections --}}
        <div x-show="ac.catalogTab === 'sections'" x-cloak class="space-y-4">
            @include('dashboard.partials.academic_notice', ['screen' => 'sections'])
            @if($canManageCatalog)
            <div class="flex flex-wrap gap-2.5 items-end">
                <label class="text-xs font-bold space-y-1"><span>اسم الشعبة</span><input type="text" x-model="ac.newSection.name" maxlength="150" class="px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <label class="text-xs font-bold space-y-1"><span>رمز الشعبة (1–255)</span><input type="number" x-model="ac.newSection.section_code" min="1" max="255" class="px-3 py-2 rounded-lg border text-xs w-32" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <button type="button" data-ac-write="section-create" @click="acCreateSection()" :disabled="ac.busy.sections" class="px-4 py-2.5 rounded-[12px] bg-gradient-to-r from-[#14268d] to-[#2b78a5] text-white text-xs font-bold disabled:opacity-50">إضافة شعبة</button>
            </div>
            @endif
            <div class="overflow-x-auto rounded-2xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                <table class="w-full text-xs text-right">
                    <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'"><tr><th class="px-3 py-2.5 font-black">الشعبة</th><th class="px-3 py-2.5 font-black">الرمز</th><th class="px-3 py-2.5 font-black">الحالة</th><th class="px-3 py-2.5 font-black">إجراء</th></tr></thead>
                    <tbody>
                        <template x-for="sec in ac.sections" :key="sec.id">
                            <tr class="border-t" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                                <td class="px-3 py-2.5 font-bold" x-text="sec.name"></td>
                                <td class="px-3 py-2.5 font-mono" x-text="sec.section_code || '—'"></td>
                                <td class="px-3 py-2.5"><span class="px-2 py-0.5 rounded-full text-[10px] font-black" :class="sec.is_active ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-700'" x-text="sec.is_active ? 'مفعّلة' : 'معطّلة'"></span></td>
                                <td class="px-3 py-2.5">
                                    @if($canManageCatalog)
                                    <button type="button" data-ac-write="section-toggle" @click="acToggleSection(sec)" class="px-2.5 py-1 rounded-lg border text-[11px] font-bold" x-text="sec.is_active ? 'تعطيل' : 'تفعيل'"></button>
                                    @else
                                    <span class="text-[11px] text-slate-400">عرض فقط</span>
                                    @endif
                                </td>
                            </tr>
                        </template>
                        <tr x-show="!ac.sections.length && !ac.busy.sections"><td colspan="4" class="px-3 py-6 text-center text-slate-400 font-bold">لا توجد شعب.</td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        {{-- review items --}}
        <div x-show="ac.catalogTab === 'review'" x-cloak class="space-y-4">
            @include('dashboard.partials.academic_notice', ['screen' => 'review'])
            <div class="flex gap-2.5 items-center">
                <select x-model="ac.reviewResolved" @change="acLoadReview()" class="px-3 py-2 rounded-lg border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'">
                    <option value="0">المفتوحة</option><option value="1">المغلقة</option><option value="">الكل</option>
                </select>
            </div>
            @if($canManageCatalog)
            <div x-show="ac.resolve.id" x-cloak data-ac-form="review-resolve" class="p-4 rounded-2xl border space-y-3" :class="darkMode ? 'border-slate-700 bg-slate-800/50' : 'border-slate-200 bg-slate-50'">
                <label class="text-xs font-bold space-y-1 block"><span>ملاحظة الإغلاق *</span><input type="text" x-model="ac.resolve.note" maxlength="500" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
                <div class="flex gap-2">
                    <button type="button" @click="acResolveItem()" :disabled="ac.busy.review" class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold disabled:opacity-50">إغلاق العنصر</button>
                    <button type="button" @click="ac.resolve = { id: null, note: '' }" class="px-4 py-2 rounded-xl border text-xs font-bold">إلغاء</button>
                </div>
            </div>
            @endif
            <div class="space-y-2">
                <template x-for="item in ac.reviewItems" :key="item.id">
                    <div class="p-3 rounded-xl border flex flex-wrap items-center justify-between gap-3" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'" data-ac-review-row>
                        <div class="text-xs">
                            <div class="font-black" x-text="acReviewKind(item)"></div>
                            <div class="text-slate-600 dark:text-slate-300" x-text="acReviewEntity(item)"></div>
                            <dl class="mt-1 space-y-0.5" x-show="acReviewDetails(item).length" data-ac-review-details>
                                <template x-for="d in acReviewDetails(item)" :key="d.key + d.value"><div class="flex gap-1.5"><dt class="text-slate-500 font-bold" x-text="d.label + ':'"></dt><dd class="text-slate-700 dark:text-slate-200" x-text="d.value"></dd></div></template>
                            </dl>
                            <div class="mt-1 text-[10px] text-slate-400 font-mono" dir="ltr" data-ac-review-code x-text="acReviewCode(item)"></div>
                        </div>
                        @if($canManageCatalog)
                        <button type="button" data-ac-write="review-resolve" x-show="!item.resolved_at" @click="ac.resolve = { id: item.id, note: '' }" class="px-3 py-1.5 rounded-lg border text-[11px] font-bold">إغلاق بملاحظة</button>
                        @endif
                        <span x-show="item.resolved_at" class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800 text-[10px] font-black">مغلق</span>
                    </div>
                </template>
                <p x-show="!ac.reviewItems.length && !ac.busy.review" class="text-center text-slate-400 font-bold text-xs py-6">لا توجد عناصر مراجعة.</p>
            </div>
        </div>
    </div>
</div>
