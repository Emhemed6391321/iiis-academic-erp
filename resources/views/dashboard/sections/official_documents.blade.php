{{-- 006 T037: issue an official document (pass forms first). Rendered only for a user holding a documents.issue_* permission while the module is open.
     Self-contained Alpine scope: logic lives in official_documents_script.blade.php (officialDocumentsScreen). --}}
@php
    $odUser = auth()->user();
    $odCanIssue = $odUser && $odUser->hasPermission('documents.issue_branch|documents.issue_central');
    $odCanArchive = $odUser && $odUser->hasPermission('documents.archive.view');
    $odCanTemplates = $odUser && $odUser->hasPermission('documents.templates.manage');
    $odTabs = array_values(array_filter([
        $odCanIssue ? 'issue' : null,
        $odCanIssue ? 'batch' : null,
        $odCanIssue ? 'sheets' : null,
        $odCanArchive ? 'archive' : null,
        $odCanTemplates ? 'templates' : null,
    ]));
    $odDefaultTab = $odTabs[0] ?? 'issue';
    $odYears = \App\Models\AcademicYear::query()->orderByDesc('id')->get(['id', 'name']);
    $odLevels = \App\Models\StudyYear::query()->orderBy('id')->get(['id', 'name']);
    $odBranches = ($odUser && $odUser->hasGlobalAccessScope())
        ? \App\Models\Branch::query()->orderBy('name')->get(['id', 'name'])
        : collect();
@endphp
<div x-show="currentSection === 'official_documents'" x-cloak data-od-screen="issue" class="space-y-5" x-data="officialDocumentsScreen('{{ $odDefaultTab }}', @js($odTabs))">

    {{-- Top Page Header + Back to Studies Hub --}}
    <div class="relative overflow-hidden rounded-[22px] border p-5 md:p-6 transition-all"
         :class="darkMode ? 'bg-slate-900/90 border-slate-800 shadow-[0_14px_30px_rgba(0,0,0,0.28)]' : 'bg-white border-[#e8ebf2] shadow-[0_12px_28px_rgba(15,23,42,0.05)]'">
        <div class="pointer-events-none absolute -top-20 -left-20 h-52 w-52 rounded-full bg-gradient-to-br from-[#2b78a5]/15 to-transparent blur-3xl"></div>
        <div class="relative z-10 flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
            <div class="flex items-start gap-3.5">
                <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-gradient-to-br from-[#2b78a5] to-[#14268d] text-white shadow-md shadow-blue-900/20">
                    <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                    </svg>
                </div>
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="px-2.5 py-0.5 rounded-[6px] text-[10px] font-black bg-[#14268d]/10 text-[#14268d] dark:bg-blue-950/60 dark:text-blue-300 border border-blue-200 dark:border-blue-800">قسم الدراسة والامتحانات · الوثائق الرسمية</span>
                    </div>
                    <h2 class="text-xl md:text-2xl font-black tracking-tight mt-1" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">إصدار وإدارة الوثائق الرسمية</h2>
                    <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">تُصدر الوثيقة برقم تسلسلي فريد ورمز QR للتحقق، وتُحفظ نسختها في الأرشيف دون تعديل. لا تصدر استمارة نهاية العام قبل الاعتماد المركزي للنتائج.</p>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2 self-start md:self-center">
                <button type="button" @click="currentSection = 'studies_hub'"
                        class="inline-flex items-center gap-1.5 rounded-xl border px-3.5 py-2 text-xs font-black transition-all"
                        :class="darkMode ? 'border-slate-700 bg-slate-800/80 text-sky-300 hover:bg-slate-800' : 'border-sky-200 bg-sky-50 text-[#0369a1] hover:bg-sky-100'">
                    <span>&#8594; العودة إلى القسم</span>
                </button>
            </div>
        </div>

        {{-- Segmented Navigation Tabs --}}
        @if(count($odTabs) > 1)
        <div class="relative z-10 mt-5 pt-4 border-t flex flex-wrap gap-2" :class="darkMode ? 'border-slate-800' : 'border-slate-100'" role="tablist" aria-label="أقسام الوثائق الرسمية">
            @if($odCanIssue)
            <button type="button" role="tab" :aria-selected="activeTab === 'issue'" @click="setTab('issue')"
                    class="inline-flex items-center gap-2 rounded-xl px-3.5 py-2.5 text-xs font-black transition-all border"
                    :class="activeTab === 'issue'
                        ? 'bg-gradient-to-r from-[#2b78a5] to-[#14268d] text-white border-transparent shadow-md shadow-blue-900/20'
                        : (darkMode ? 'bg-slate-800/60 border-slate-700/80 text-slate-300 hover:bg-slate-800' : 'bg-slate-50 border-slate-200 text-slate-700 hover:bg-slate-100')">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" /></svg>
                <span>إصدار فردي</span>
            </button>
            <button type="button" role="tab" :aria-selected="activeTab === 'batch'" @click="setTab('batch')"
                    class="inline-flex items-center gap-2 rounded-xl px-3.5 py-2.5 text-xs font-black transition-all border"
                    :class="activeTab === 'batch'
                        ? 'bg-gradient-to-r from-[#2b78a5] to-[#14268d] text-white border-transparent shadow-md shadow-blue-900/20'
                        : (darkMode ? 'bg-slate-800/60 border-slate-700/80 text-slate-300 hover:bg-slate-800' : 'bg-slate-50 border-slate-200 text-slate-700 hover:bg-slate-100')">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
                <span>إصدار بالجملة</span>
            </button>
            <button type="button" role="tab" :aria-selected="activeTab === 'sheets'" @click="setTab('sheets')"
                    class="inline-flex items-center gap-2 rounded-xl px-3.5 py-2.5 text-xs font-black transition-all border"
                    :class="activeTab === 'sheets'
                        ? 'bg-gradient-to-r from-[#2b78a5] to-[#14268d] text-white border-transparent shadow-md shadow-blue-900/20'
                        : (darkMode ? 'bg-slate-800/60 border-slate-700/80 text-slate-300 hover:bg-slate-800' : 'bg-slate-50 border-slate-200 text-slate-700 hover:bg-slate-100')">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" /></svg>
                <span>الكشوف التشغيلية</span>
            </button>
            @endif
            @if($odCanArchive)
            <button type="button" role="tab" :aria-selected="activeTab === 'archive'" @click="setTab('archive')"
                    class="inline-flex items-center gap-2 rounded-xl px-3.5 py-2.5 text-xs font-black transition-all border"
                    :class="activeTab === 'archive'
                        ? 'bg-gradient-to-r from-[#2b78a5] to-[#14268d] text-white border-transparent shadow-md shadow-blue-900/20'
                        : (darkMode ? 'bg-slate-800/60 border-slate-700/80 text-slate-300 hover:bg-slate-800' : 'bg-slate-50 border-slate-200 text-slate-700 hover:bg-slate-100')">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 8h14M5 8a2 2 0 110-4h14a2 2 0 110 4M5 8v10a2 2 0 002 2h10a2 2 0 002-2V8m-9 4h4" /></svg>
                <span>أرشيف الوثائق</span>
                <span x-show="staleCount > 0" x-text="staleCount"
                      class="px-1.5 py-0.5 rounded-full text-[10px] font-black bg-amber-500 text-white"></span>
            </button>
            @endif
            @if($odCanTemplates)
            <button type="button" role="tab" :aria-selected="activeTab === 'templates'" @click="setTab('templates')"
                    class="inline-flex items-center gap-2 rounded-xl px-3.5 py-2.5 text-xs font-black transition-all border"
                    :class="activeTab === 'templates'
                        ? 'bg-gradient-to-r from-[#2b78a5] to-[#14268d] text-white border-transparent shadow-md shadow-blue-900/20'
                        : (darkMode ? 'bg-slate-800/60 border-slate-700/80 text-slate-300 hover:bg-slate-800' : 'bg-slate-50 border-slate-200 text-slate-700 hover:bg-slate-100')">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" /></svg>
                <span>القوالب والموقّعون</span>
            </button>
            @endif
        </div>
        @endif
    </div>

    {{-- 2.17.8: what blocks issuing before a student is picked (missing template or signatory). Hidden when every type is ready. --}}
    @if($odCanIssue)
    <div x-show="readiness.loaded && (readiness.blocked().length || {{ ($odUser && $odUser->hasGlobalAccessScope()) ? 'true' : 'false' }})" x-cloak data-od-readiness
         class="rounded-2xl border p-4 space-y-3"
         :class="darkMode ? 'bg-amber-950/30 border-amber-800/60 text-amber-100' : 'bg-amber-50 border-amber-200 text-amber-900'">
        <div class="flex flex-wrap items-center gap-3">
            <h3 class="text-sm font-black">نواقص الإصدار</h3>
            <span class="text-xs font-bold" x-show="readiness.blocked().length" x-text="readiness.blocked().length + ' من ' + readiness.list.length + ' وثائق لا تصدر حتى تُكمل'"></span>
            <span class="text-xs font-bold" x-show="!readiness.blocked().length">كل الوثائق جاهزة للإصدار.</span>
            @if($odUser && $odUser->hasGlobalAccessScope())
            <select x-model="readiness.branch" @change="loadReadiness()" data-od-readiness-branch class="px-3 py-1.5 rounded-xl border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                <option value="">الإدارة العامة</option>
                @foreach($odBranches as $b)
                <option value="{{ $b->id }}">{{ $b->name }}</option>
                @endforeach
            </select>
            @endif
            @if($odUser && $odUser->hasPermission('admin_settings.manage'))
            <button type="button" @click="openSignatoriesSettings()" data-od-readiness-fix class="ms-auto px-3 py-1.5 rounded-xl text-xs font-black bg-amber-600 text-white hover:bg-amber-700">إعدادات الموقّعين</button>
            @endif
        </div>
        <ul class="space-y-1.5 text-xs" x-show="readiness.blocked().length">
            <template x-for="t in readiness.blocked()" :key="t.code">
                <li>
                    <span class="font-black" x-text="t.name"></span>:
                    <span x-text="t.problems.map((p) => p.label + ' (' + p.problem + ')').join('، ')"></span>
                </li>
            </template>
        </ul>
        @if(! ($odUser && $odUser->hasPermission('admin_settings.manage')))
        <p class="text-[11px] font-bold opacity-80" x-show="readiness.blocked().length">يكملها مدير النظام من الإعدادات ← الموقّعون.</p>
        @endif
    </div>
    @endif

    {{-- Collapsible Guide --}}
    @if($odCanIssue)
    @include('partials.page-guide', ['key' => 'dash.official_documents', 'steps' => [
        'اكتب جزءاً من اسم الطالب أو رقمه الأكاديمي ثم «بحث»، واضغط «اختيار» بجانب الطالب.',
        'اختر نوع الوثيقة والدور (واختر الفترة «الفصل الأول» عند استمارة سنوات النقل لإصدار وثيقة الفصل الأول)؛ إن ظهرت أسباب المنع أصلحها أولاً.',
        'حين تظهر «الوثيقة جاهزة للإصدار.» اضغط «إصدار الوثيقة» ثم «عرض الوثيقة للطباعة».',
        'لعدد كبير من الطلاب افتح تبويب «إصدار بالجملة»: اختر النوع والعام والمرحلة ثم «عرض الطلاب» وحدّد ثم «إصدار للمحددين».',
        'قائمة أرقام الجلوس وكشوف الرصد تُطبع من تبويب «الكشوف التشغيلية» بعد اختيار العام والمرحلة.',
        'ابحث في تبويب «أرشيف الوثائق» بالرقم أو الاسم أو النوع أو العام أو الحالة.',
    ], 'tips' => [
        'الوثيقة الصادرة لا تُعدَّل ولا تُحذف؛ التصحيح يكون بإعادة الإصدار أو الإلغاء مع سبب.',
        'اختياراتك في الكشوف والإصدار بالجملة والأرشيف تبقى محفوظة.',
    ]])
    @else
    @include('partials.page-guide', ['key' => 'dash.official_documents', 'steps' => [
        'ابحث في «أرشيف الوثائق الصادرة» بالرقم أو الاسم أو النوع أو العام أو الحالة.',
        'اضغط «بحث» لتطبيق الفلاتر، وتنقّل بين الصفحات من أسفل الجدول.',
    ], 'tips' => [
        'اختياراتك في الأرشيف تبقى محفوظة.',
    ]])
    @endif

    {{-- =====================================================================
         TAB 1: إصدار وثيقة رسمية (فردي)
         ===================================================================== --}}
    @if($odCanIssue)
    <div x-show="activeTab === 'issue'" class="p-6 md:p-7 rounded-[20px] border space-y-6" :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="pb-4 border-b flex flex-wrap items-center justify-between gap-3" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <div>
                <h3 class="text-lg md:text-xl font-black tracking-tight" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">إصدار وثيقة رسمية</h3>
                <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">إصدار وثيقة لطالب واحد بخطوات واضحة مع فحص فوري للجاهزية قبل استهلاك رقم تسلسلي.</p>
            </div>
            <div class="flex items-center gap-1.5 text-[11px] font-bold">
                <span class="px-2.5 py-1 rounded-full" :class="student ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400' : 'bg-[#2b78a5]/15 text-[#14268d] dark:text-sky-300'">1. الطالب</span>
                <span class="text-slate-400">←</span>
                <span class="px-2.5 py-1 rounded-full" :class="(student && documentType) ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400' : (student ? 'bg-[#2b78a5]/15 text-[#14268d] dark:text-sky-300' : 'bg-slate-100 text-slate-400 dark:bg-slate-800')">2. الوثيقة</span>
                <span class="text-slate-400">←</span>
                <span class="px-2.5 py-1 rounded-full" :class="issued ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400' : ((checked && !reasons.length) ? 'bg-[#2b78a5]/15 text-[#14268d] dark:text-sky-300' : 'bg-slate-100 text-slate-400 dark:bg-slate-800')">3. الإصدار</span>
            </div>
        </div>

        {{-- Step 1: Student Search --}}
        <div class="rounded-2xl border p-4 md:p-5 space-y-4" :class="darkMode ? 'bg-slate-950/40 border-slate-800' : 'bg-slate-50/70 border-slate-200/80'">
            <div class="flex items-center gap-2 text-xs font-black" :class="darkMode ? 'text-sky-300' : 'text-[#14268d]'">
                <span class="inline-flex h-5 w-5 items-center justify-center rounded-full bg-[#2b78a5] text-[11px] text-white">1</span>
                <span>البحث عن الطالب واختياره</span>
            </div>
            <div class="flex flex-col sm:flex-row gap-2.5">
                <label class="text-xs font-bold space-y-1 flex-1">
                    <span class="sr-only">البحث عن الطالب (الاسم أو الرقم الأكاديمي)</span>
                    <input type="text" data-od-search x-model="query" @keydown.enter.prevent="searchStudents()"
                           placeholder="اكتب جزءاً من اسم الطالب أو الرقم الأكاديمي ثم اضغط بحث..."
                           class="w-full px-3.5 py-2.5 rounded-xl border text-xs font-semibold focus:outline-none focus:ring-2 focus:ring-[#2b78a5]/40"
                           :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100 placeholder-slate-500' : 'bg-white border-slate-300 text-slate-900 placeholder-slate-400'">
                </label>
                <button type="button" data-od-action="search" @click="searchStudents()" :disabled="busy"
                        class="inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-xl bg-gradient-to-r from-[#2b78a5] to-[#14268d] text-white text-xs font-black shadow-sm transition-all hover:opacity-95 disabled:opacity-50 shrink-0">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" /></svg>
                    <span>بحث</span>
                </button>
            </div>

            <div x-show="students.length" class="overflow-x-auto rounded-xl border" :class="darkMode ? 'border-slate-800 bg-slate-900' : 'border-slate-200 bg-white'">
                <table class="w-full text-xs text-right" data-od-students>
                    <thead :class="darkMode ? 'bg-slate-800/80 text-slate-300' : 'bg-slate-50 text-slate-600'">
                        <tr>
                            <th class="px-3.5 py-2.5 font-black">الطالب</th>
                            <th class="px-3.5 py-2.5 font-black">الرقم الأكاديمي</th>
                            <th class="px-3.5 py-2.5 font-black text-left">إجراء</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="s in students" :key="s.id">
                            <tr class="border-t transition-colors" :class="darkMode ? 'border-slate-800 hover:bg-slate-800/40' : 'border-slate-100 hover:bg-sky-50/50'">
                                <td class="px-3.5 py-2.5 font-bold" x-text="s.full_name"></td>
                                <td class="px-3.5 py-2.5"><span class="font-mono px-2 py-0.5 rounded-md text-[11px]" :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-100 text-slate-700'" x-text="s.academic_number || '—'"></span></td>
                                <td class="px-3.5 py-2.5 text-left">
                                    <button type="button" class="px-3.5 py-1.5 rounded-lg bg-[#2b78a5]/10 text-[#14268d] dark:bg-sky-900/40 dark:text-sky-300 border border-[#2b78a5]/25 text-[11px] font-black hover:bg-[#2b78a5] hover:text-white transition-colors" @click="pick(s)">اختيار</button>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>

            {{-- Selected Student Banner --}}
            <div x-show="student" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border px-4 py-3"
                 :class="darkMode ? 'bg-sky-950/35 border-sky-800/60 text-sky-100' : 'bg-sky-50/80 border-sky-200 text-slate-900'">
                <div class="flex items-center gap-3">
                    <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-[#2b78a5] to-[#14268d] text-white text-xs font-black"
                         x-text="student && student.full_name ? student.full_name.trim().charAt(0) : 'ط'"></div>
                    <div>
                        <div class="text-[11px] font-bold text-slate-500 dark:text-sky-300/80">الطالب المختار</div>
                        <div class="text-sm font-black flex flex-wrap items-center gap-2">
                            <span x-text="student ? student.full_name : ''"></span>
                            <span x-show="student && student.academic_number" class="font-mono text-[11px] px-2 py-0.5 rounded-md bg-white/80 dark:bg-slate-900/70 border border-sky-200 dark:border-sky-800" x-text="student ? student.academic_number : ''"></span>
                        </div>
                    </div>
                </div>
                <button type="button" @click="clearStudent()"
                        class="px-3 py-1.5 rounded-lg border text-[11px] font-bold transition-colors"
                        :class="darkMode ? 'border-slate-700 text-slate-300 hover:bg-slate-800' : 'border-slate-300 bg-white text-slate-600 hover:bg-slate-100'">
                    تغيير الطالب
                </button>
            </div>
        </div>

        {{-- Step 2 & 3: Document Configuration, Preflight & Issuance --}}
        <div x-show="student" class="rounded-2xl border p-4 md:p-5 space-y-5" data-od-form :class="darkMode ? 'bg-slate-950/40 border-slate-800' : 'bg-white border-slate-200/80'">
            <div class="flex items-center gap-2 text-xs font-black" :class="darkMode ? 'text-sky-300' : 'text-[#14268d]'">
                <span class="inline-flex h-5 w-5 items-center justify-center rounded-full bg-[#2b78a5] text-[11px] text-white">2</span>
                <span>تحديد نوع الوثيقة وبيانات الإصدار</span>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-4">
                <label class="text-xs font-bold space-y-1.5">
                    <span class="block text-slate-600 dark:text-slate-300">نوع الوثيقة</span>
                    <select x-model="documentType" @change="preflight()" data-od-type
                            class="w-full px-3 py-2.5 rounded-xl border text-xs font-bold focus:outline-none focus:ring-2 focus:ring-[#2b78a5]/40"
                            :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                        <option value="">اختر النوع</option>
                        <template x-for="t in types" :key="t.code"><option :value="t.code" x-text="t.name"></option></template>
                    </select>
                </label>

                <label class="text-xs font-bold space-y-1.5" x-show="!isReportCard(documentType)">
                    <span class="block text-slate-600 dark:text-slate-300">الدور</span>
                    <select x-model="round" @change="preflight()" data-od-round
                            class="w-full px-3 py-2.5 rounded-xl border text-xs font-bold focus:outline-none focus:ring-2 focus:ring-[#2b78a5]/40"
                            :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                        <option value="FIRST">الدور الأول</option>
                        <option value="SECOND">الدور الثاني</option>
                        <option value="SPECIAL">الامتحان الخاص</option>
                        <option value="SUPPLEMENTARY">امتحان الملحق</option>
                    </select>
                </label>

                <label class="text-xs font-bold space-y-1.5" x-show="enrollments.length">
                    <span class="block text-slate-600 dark:text-slate-300">القيد</span>
                    <select x-model="enrollmentId" @change="preflight()" data-od-enrollment
                            class="w-full px-3 py-2.5 rounded-xl border text-xs font-bold focus:outline-none focus:ring-2 focus:ring-[#2b78a5]/40"
                            :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                        <template x-for="e in enrollments" :key="e.id"><option :value="String(e.id)" x-text="enrollmentLabel(e)"></option></template>
                    </select>
                </label>
            </div>

            <div x-show="isReportCard(documentType)" data-od-card-note
                 class="rounded-xl border px-3.5 py-2.5 text-[11.5px] font-bold"
                 :class="darkMode ? 'border-sky-800/60 bg-sky-950/30 text-sky-200' : 'border-sky-200 bg-sky-50 text-sky-900'">
                تصدر البطاقة بعد اعتماد كشوف الفرع، وفيها تقدير كل مقرر دون ناجح أو راسب.
            </div>

            {{-- Preflight feedback --}}
            <div x-show="reasons.length" class="rounded-xl border border-rose-300 dark:border-rose-800 bg-rose-50 dark:bg-rose-950/30 text-rose-800 dark:text-rose-200 p-4 text-xs font-bold space-y-1.5" data-od-reasons>
                <div class="flex items-center gap-2 font-black text-rose-700 dark:text-rose-300">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" /></svg>
                    <span>تعذّر استيفاء شروط الإصدار:</span>
                </div>
                <template x-for="r in reasons" :key="r.gate"><div class="pr-6" x-text="'• ' + r.message"></div></template>
            </div>

            <div x-show="checked && !reasons.length" class="rounded-xl border border-emerald-300 dark:border-emerald-800 bg-emerald-50 dark:bg-emerald-950/30 text-emerald-800 dark:text-emerald-200 p-3.5 text-xs font-black flex items-center gap-2" data-od-ready>
                <svg class="w-4 h-4 shrink-0 text-emerald-600 dark:text-emerald-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                <span>الوثيقة جاهزة للإصدار.</span>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 pt-2 border-t" :class="darkMode ? 'border-slate-800' : 'border-slate-100'">
                <button type="button" data-od-action="issue" @click="issue()" :disabled="busy || !documentType || reasons.length > 0"
                        class="inline-flex items-center gap-2 px-6 py-2.5 rounded-xl bg-gradient-to-r from-[#2b78a5] to-[#14268d] text-white text-xs font-black shadow-md shadow-blue-900/20 transition-all hover:opacity-95 disabled:opacity-45 disabled:shadow-none">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                    <span x-text="busy ? 'جارٍ الإصدار...' : 'إصدار الوثيقة'"></span>
                </button>
            </div>

            {{-- Issued Result Card --}}
            <div x-show="issued" class="rounded-xl border border-blue-300 dark:border-blue-800 bg-blue-50 dark:bg-blue-950/35 text-blue-900 dark:text-blue-100 p-4 text-xs font-bold space-y-3" data-od-result>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <span class="inline-flex h-6 w-6 items-center justify-center rounded-full bg-blue-600 text-white text-xs">✓</span>
                        <span>تم الإصدار. الرقم التسلسلي:</span>
                        <span class="font-mono px-2.5 py-0.5 rounded-lg bg-white dark:bg-slate-900 border border-blue-200 dark:border-blue-700 text-blue-800 dark:text-blue-200 font-black" x-text="issued ? issued.serial_label : ''"></span>
                    </div>
                </div>
                <div x-show="issued && issued.status === 'PENDING_CENTRAL'" class="text-amber-700 dark:text-amber-300">بانتظار الاعتماد المركزي قبل أن تصبح الوثيقة سارية.</div>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" data-od-action="print-issued" x-show="issued && issued.status === 'VALID' && !issuedPrinted" @click="printIssued()" :disabled="busy"
                            class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-[#14268d] text-white text-xs font-black shadow-sm hover:opacity-95 disabled:opacity-50">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" /></svg>
                        <span>عرض الوثيقة للطباعة</span>
                    </button>
                    @if($odCanArchive)
                    <button type="button" @click="openInArchive(issued ? issued.serial_label : '')"
                            class="px-3.5 py-2 rounded-xl border border-blue-300 dark:border-blue-700 bg-white/80 dark:bg-slate-900/60 text-xs font-bold">
                        فتح في الأرشيف
                    </button>
                    @endif
                </div>
                <div x-show="issuedPrinted" class="text-[11.5px] text-slate-600 dark:text-slate-300">طُبعت الوثيقة. لطباعتها مرة أخرى استخدم الأرشيف وأدخل السبب.</div>
            </div>
        </div>

        <div x-show="message" class="rounded-xl border border-rose-200 bg-rose-50 dark:bg-rose-950/30 dark:border-rose-800 px-3.5 py-2.5 text-xs font-bold text-rose-700 dark:text-rose-300" data-od-message x-text="message"></div>
    </div>
    @endif

    {{-- =====================================================================
         TAB 2: إصدار بالجملة
         ===================================================================== --}}
    @if($odCanIssue)
    {{-- Bulk issue: the server queues the batch (up to 200 students of one type) and the scheduled job issues it within a minute. --}}
    <div x-show="activeTab === 'batch'" class="p-6 md:p-7 rounded-[20px] border space-y-5" data-od-batch :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="pb-4 border-b" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <h3 class="text-lg md:text-xl font-black tracking-tight" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">إصدار بالجملة</h3>
            <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">اختر النوع والعام والمرحلة ثم حدّد الطلاب. الحد الأقصى 200 طالب في الدفعة الواحدة. تُعالج الدفعة خلال دقيقة، ويُرفض كل طالب لا تنطبق عليه شروط الإصدار مع بيان السبب.</p>
        </div>

        <div class="rounded-2xl border p-4 md:p-5 space-y-4" :class="darkMode ? 'bg-slate-950/40 border-slate-800' : 'bg-slate-50/70 border-slate-200/80'">
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                <label class="text-xs font-bold space-y-1.5">
                    <span class="block text-slate-600 dark:text-slate-300">نوع الوثيقة</span>
                    <select x-model="batch.type" data-od-batch-type class="w-full px-3 py-2.5 rounded-xl border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                        <option value="">اختر النوع</option>
                        <template x-for="t in types" :key="t.code"><option :value="t.code" x-text="t.name"></option></template>
                    </select>
                </label>

                <label class="text-xs font-bold space-y-1.5" x-show="!isReportCard(batch.type)">
                    <span class="block text-slate-600 dark:text-slate-300">الدور</span>
                    <select x-model="batch.round" data-od-batch-round class="w-full px-3 py-2.5 rounded-xl border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                        <option value="FIRST">الدور الأول</option>
                        <option value="SECOND">الدور الثاني</option>
                        <option value="SPECIAL">الامتحان الخاص</option>
                        <option value="SUPPLEMENTARY">امتحان الملحق</option>
                    </select>
                </label>

                <label class="text-xs font-bold space-y-1.5">
                    <span class="block text-slate-600 dark:text-slate-300">العام الدراسي</span>
                    <select x-model="batch.year" data-od-batch-year class="w-full px-3 py-2.5 rounded-xl border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                        <option value="">اختر العام</option>
                        @foreach($odYears as $y)
                        <option value="{{ $y->id }}">{{ $y->name }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="text-xs font-bold space-y-1.5">
                    <span class="block text-slate-600 dark:text-slate-300">المرحلة الدراسية</span>
                    <select x-model="batch.level" data-od-batch-level class="w-full px-3 py-2.5 rounded-xl border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                        <option value="">اختر المرحلة</option>
                        @foreach($odLevels as $l)
                        <option value="{{ $l->id }}">{{ $l->name }}</option>
                        @endforeach
                    </select>
                </label>

                @if($odUser && $odUser->hasGlobalAccessScope())
                <label class="text-xs font-bold space-y-1.5">
                    <span class="block text-slate-600 dark:text-slate-300">الفرع</span>
                    <select x-model="batch.branch" data-od-batch-branch class="w-full px-3 py-2.5 rounded-xl border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                        <option value="">كل الفروع</option>
                        @foreach($odBranches as $b)
                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                        @endforeach
                    </select>
                </label>
                @endif
            </div>

            <div class="flex flex-wrap gap-2.5 pt-1">
                <button type="button" data-od-action="batch-load" @click="batchLoad()" :disabled="batch.busy || !batch.year || !batch.level"
                        class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl border text-xs font-black transition-all disabled:opacity-45"
                        :class="darkMode ? 'border-sky-700 bg-sky-950/40 text-sky-200 hover:bg-sky-900/50' : 'border-[#2b78a5]/40 bg-white text-[#14268d] hover:bg-sky-50'">
                    <span>عرض الطلاب</span>
                </button>
            </div>
        </div>

        <div x-show="batch.loaded" class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border px-4 py-3 text-xs font-bold"
                 :class="darkMode ? 'border-slate-800 bg-slate-950/50' : 'border-slate-200 bg-slate-50'">
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" data-od-action="batch-select-all" @click="batchSelectAll()" class="px-3 py-1.5 rounded-lg border text-[11px] font-black" :class="darkMode ? 'border-slate-700 bg-slate-900 text-slate-200 hover:bg-slate-800' : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-100'">تحديد الكل</button>
                    <button type="button" data-od-action="batch-clear" @click="batch.selected = []" class="px-3 py-1.5 rounded-lg border text-[11px] font-bold" :class="darkMode ? 'border-slate-700 bg-slate-900 text-slate-300 hover:bg-slate-800' : 'border-slate-300 bg-white text-slate-600 hover:bg-slate-100'">إلغاء التحديد</button>
                    <span data-od-batch-count class="px-2.5 py-1 rounded-full text-[11px] font-black" :class="darkMode ? 'bg-sky-950/60 text-sky-300' : 'bg-sky-100 text-[#14268d]'" x-text="'المحدد ' + batch.selected.length + ' من ' + batch.list.length + ' (الحد الأقصى 200)'"></span>
                    <span x-show="batch.total > batch.list.length" class="text-slate-500" x-text="'المعروض ' + batch.list.length + ' من ' + batch.total + ' طالب'"></span>
                </div>
                <button type="button" data-od-action="batch-submit" @click="batchSubmit()" :disabled="batch.busy || !batch.type || !batch.selected.length || batch.selected.length > 200"
                        class="px-5 py-2 rounded-xl bg-gradient-to-r from-[#2b78a5] to-[#14268d] text-white text-xs font-black shadow-sm hover:opacity-95 disabled:opacity-45">
                    إصدار للمحددين
                </button>
            </div>

            <div class="overflow-x-auto rounded-2xl border max-h-96 overflow-y-auto" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
                <table class="w-full text-xs text-right">
                    <thead class="sticky top-0 z-10" :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'">
                        <tr>
                            <th class="px-3.5 py-2.5 w-10"></th>
                            <th class="px-3.5 py-2.5 font-black">الطالب</th>
                            <th class="px-3.5 py-2.5 font-black">الرقم الأكاديمي</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="s in batch.list" :key="s.student_id">
                            <tr class="border-t transition-colors" :class="darkMode ? 'border-slate-800 hover:bg-slate-800/40' : 'border-[#e8ebf2] hover:bg-sky-50/40'">
                                <td class="px-3.5 py-2"><input type="checkbox" :value="s.student_id" x-model.number="batch.selected" :disabled="!batch.selected.includes(s.student_id) && batch.selected.length >= 200" class="rounded"></td>
                                <td class="px-3.5 py-2 font-bold" x-text="s.full_name"></td>
                                <td class="px-3.5 py-2 font-mono text-slate-500 dark:text-slate-400" x-text="s.academic_number || '—'"></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
        </div>

        <div x-show="batch.status" class="rounded-xl border border-blue-300 dark:border-blue-800 bg-blue-50 dark:bg-blue-950/30 text-blue-900 dark:text-blue-100 p-4 text-xs font-bold space-y-3" data-od-batch-status>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="font-black" x-text="batchStatusLine()"></div>
                <button type="button" data-od-action="batch-refresh" @click="batchRefresh()" :disabled="batch.busy" class="px-4 py-1.5 rounded-lg border border-blue-400 bg-white/80 dark:bg-slate-900/70 text-[11px] font-black disabled:opacity-50">تحديث</button>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3" x-show="batch.status && (batch.status.documents.length || batch.status.failed.length)">
                <div x-show="batch.status && batch.status.documents.length" class="rounded-xl border border-emerald-200 dark:border-emerald-800 bg-white/80 dark:bg-slate-900/60 p-3 space-y-1">
                    <div class="text-emerald-700 dark:text-emerald-400 font-black mb-1">وثائق صادرة</div>
                    <ul class="space-y-1 text-[11.5px]">
                        <template x-for="d in (batch.status ? batch.status.documents : [])" :key="'ok' + d.student_id">
                            <li class="flex items-center justify-between gap-2 py-0.5">
                                <span x-text="batchName(d.student_id) + ': صدرت الوثيقة ' + (d.serial_label || '')"></span>
                                @if($odUser && $odUser->hasPermission('documents.reprint'))
                                <button type="button" data-od-action="batch-print" @click="batchPrint(d)" class="shrink-0 px-3 py-1 rounded-lg text-[11px] font-black"
                                        :class="batch.printed.includes(d.document_id) ? 'border border-slate-300 text-slate-600 dark:border-slate-700 dark:text-slate-300' : 'bg-[#14268d] text-white hover:opacity-90'"
                                        x-text="batch.printed.includes(d.document_id) ? 'طُبعت' : 'طباعة'"></button>
                                @endif
                            </li>
                        </template>
                    </ul>
                </div>
                <div x-show="batch.status && batch.status.failed.length" class="rounded-xl border border-rose-200 dark:border-rose-800 bg-white/80 dark:bg-slate-900/60 p-3 space-y-1 text-rose-800 dark:text-rose-300">
                    <div class="font-black mb-1">طلاب لم تصدر لهم الوثيقة</div>
                    <ul class="space-y-1 text-[11.5px]">
                        <template x-for="f in (batch.status ? batch.status.failed : [])" :key="'no' + f.student_id">
                            <li x-text="batchName(f.student_id) + ': رُفض. ' + (f.message || '')"></li>
                        </template>
                    </ul>
                </div>
            </div>
        </div>
        <div x-show="batch.message" class="rounded-xl border border-rose-200 bg-rose-50 dark:bg-rose-950/30 dark:border-rose-800 px-3.5 py-2.5 text-xs font-bold text-rose-700 dark:text-rose-300" data-od-batch-message x-text="batch.message"></div>
    </div>
    @endif

    {{-- =====================================================================
         TAB 3: كشوف تشغيلية للطباعة
         ===================================================================== --}}
    @if($odCanIssue)
    {{-- K-1: operational sheets are PRINT ONLY: no serial, no archive row; every print is written to the audit log. --}}
    <div x-show="activeTab === 'sheets'" class="p-6 md:p-7 rounded-[20px] border space-y-5" data-od-sheets :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="pb-4 border-b" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <h3 class="text-lg md:text-xl font-black tracking-tight" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">كشوف تشغيلية للطباعة</h3>
            <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">قائمة أرقام الجلوس وكشف رصد الدرجات: طباعة فقط من البيانات الحالية، دون رقم تسلسلي ودون أرشفة، وتُسجَّل كل طباعة في سجل التدقيق.</p>
        </div>

        <div class="rounded-2xl border p-4 md:p-5 space-y-4" :class="darkMode ? 'bg-slate-950/40 border-slate-800' : 'bg-slate-50/70 border-slate-200/80'">
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <label class="text-xs font-bold space-y-1.5">
                    <span class="block text-slate-600 dark:text-slate-300">العام الدراسي</span>
                    <select x-model="sheets.year" data-od-sheet-year class="w-full px-3 py-2.5 rounded-xl border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                        <option value="">اختر العام</option>
                        @foreach($odYears as $y)
                        <option value="{{ $y->id }}">{{ $y->name }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="text-xs font-bold space-y-1.5">
                    <span class="block text-slate-600 dark:text-slate-300">المرحلة الدراسية</span>
                    <select x-model="sheets.level" data-od-sheet-level class="w-full px-3 py-2.5 rounded-xl border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                        <option value="">اختر المرحلة</option>
                        @foreach($odLevels as $l)
                        <option value="{{ $l->id }}">{{ $l->name }}</option>
                        @endforeach
                    </select>
                </label>

                @if($odUser && $odUser->hasGlobalAccessScope())
                <label class="text-xs font-bold space-y-1.5" data-od-sheet-central>
                    <span class="block text-slate-600 dark:text-slate-300">الفرع</span>
                    <select x-model="sheets.branch" data-od-sheet-branch class="w-full px-3 py-2.5 rounded-xl border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                        <option value="">اختر الفرع</option>
                        @foreach($odBranches as $b)
                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                        @endforeach
                    </select>
                </label>
                @if($odUser->hasPermission('documents.issue_central'))
                <label class="text-xs font-bold space-y-1.5">
                    <span class="block text-slate-600 dark:text-slate-300">نوع القائمة</span>
                    <select x-model="sheets.scope" data-od-sheet-scope class="w-full px-3 py-2.5 rounded-xl border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                        <option value="BRANCH">قائمة الفرع</option>
                        <option value="CENTRAL">قائمة الدبلوم المركزية</option>
                    </select>
                </label>
                @endif
                @endif
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 pt-2">
                <div class="rounded-xl border p-4 flex flex-col justify-between gap-3" :class="darkMode ? 'bg-slate-900 border-slate-800' : 'bg-white border-slate-200'">
                    <div>
                        <div class="text-sm font-black" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">كشف أسماء الطلبة</div>
                        <p class="text-[11.5px] text-slate-500 dark:text-slate-400 mt-0.5">الطلبة المقيدون في العام والمرحلة، مرتبون بالاسم، بتوقيع مدير المعهد.</p>
                    </div>
                    <div>
                        <button type="button" data-od-action="print-student-names" @click="printStudentNames()" :disabled="!sheets.year || !sheets.level || (sheets.branchRequired && !sheets.branch)"
                                class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-gradient-to-r from-[#2b78a5] to-[#14268d] text-white text-xs font-black shadow-sm hover:opacity-95 disabled:opacity-45">
                            <span>طباعة كشف الأسماء</span>
                        </button>
                    </div>
                </div>

                <div class="rounded-xl border p-4 flex flex-col justify-between gap-3" :class="darkMode ? 'bg-slate-900 border-slate-800' : 'bg-white border-slate-200'">
                    <div>
                        <div class="text-sm font-black" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">كشوف الدرجات</div>
                        <p class="text-[11.5px] text-slate-500 dark:text-slate-400 mt-0.5">درجات طلبة الفرع في المرحلة، مرتبون أبجدياً، من الكشوف المعتمدة.</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <select x-model="sheets.termSheet" data-od-term-sheet class="px-3 py-2 rounded-xl border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                            <option value="S1">الفصل الأول (السنة 1 و2)</option>
                            <option value="P1">الفترة الأولى (السنة 3)</option>
                            <option value="P1P2">الفترة الأولى والثانية (السنة 3)</option>
                        </select>
                        <button type="button" data-od-action="print-term-marks" @click="printTermMarks()" :disabled="!sheets.year || !sheets.level || (sheets.branchRequired && !sheets.branch)"
                                class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-gradient-to-r from-[#2b78a5] to-[#14268d] text-white text-xs font-black shadow-sm hover:opacity-95 disabled:opacity-45">
                            <span>طباعة</span>
                        </button>
                    </div>
                </div>

                <div class="rounded-xl border p-4 flex flex-col justify-between gap-3" :class="darkMode ? 'bg-slate-900 border-slate-800' : 'bg-white border-slate-200'">
                    <div>
                        <div class="text-sm font-black" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">قائمة أرقام الجلوس</div>
                        <p class="text-[11.5px] text-slate-500 dark:text-slate-400 mt-0.5">طباعة قائمة أرقام الجلوس المسجلة للعام والمرحلة المحددين دون إعادة توليد.</p>
                    </div>
                    <div>
                        <button type="button" data-od-action="print-seat-list" @click="printSeatList()" :disabled="!sheets.year || !sheets.level || (sheets.scope !== 'CENTRAL' && sheets.branchRequired && !sheets.branch)"
                                class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-gradient-to-r from-[#2b78a5] to-[#14268d] text-white text-xs font-black shadow-sm hover:opacity-95 disabled:opacity-45">
                            <span>طباعة قائمة أرقام الجلوس</span>
                        </button>
                    </div>
                </div>

                <div class="rounded-xl border p-4 flex flex-col justify-between gap-3" :class="darkMode ? 'bg-slate-900 border-slate-800' : 'bg-white border-slate-200'">
                    <div>
                        <div class="text-sm font-black" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">كشوف رصد الدرجات</div>
                        <p class="text-[11.5px] text-slate-500 dark:text-slate-400 mt-0.5">كشوف الرصد المفتوحة للمرحلة: كشف الرصد، وكشف المناداة للامتحانات، وكشف تفاصيل الأعمال للمدرس.</p>
                    </div>
                    <div>
                        <button type="button" data-od-action="load-mark-sheets" @click="loadMarkSheets()" :disabled="!sheets.year || !sheets.level"
                                class="inline-flex items-center gap-2 px-4 py-2 rounded-xl border text-xs font-black transition-colors disabled:opacity-45"
                                :class="darkMode ? 'border-sky-700 bg-sky-950/40 text-sky-200 hover:bg-sky-900/50' : 'border-[#2b78a5]/40 bg-sky-50 text-[#14268d] hover:bg-sky-100'">
                            <span>عرض كشوف الرصد</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div x-show="sheets.list.length" class="overflow-x-auto rounded-2xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <table class="w-full text-xs text-right">
                <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'">
                    <tr>
                        <th class="px-3.5 py-2.5 font-black">الكشف</th>
                        <th class="px-3.5 py-2.5 font-black text-left">طباعة</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="m in sheets.list" :key="m.id">
                        <tr class="border-t" :class="darkMode ? 'border-slate-800 hover:bg-slate-800/40' : 'border-[#e8ebf2] hover:bg-slate-50'">
                            <td class="px-3.5 py-2.5 font-bold" x-text="sheetLabel(m)"></td>
                            <td class="px-3.5 py-2.5 text-left whitespace-nowrap space-x-1 space-x-reverse">
                                <button type="button" class="px-3.5 py-1.5 rounded-lg bg-[#2b78a5]/10 text-[#14268d] dark:bg-sky-900/40 dark:text-sky-300 border border-[#2b78a5]/25 text-[11px] font-black hover:bg-[#2b78a5] hover:text-white transition-colors" @click="printMarkSheet(m)">كشف الرصد</button>
                                <button type="button" x-show="isExamSheet(m)" data-od-action="print-roll-call" class="px-3.5 py-1.5 rounded-lg bg-[#2b78a5]/10 text-[#14268d] dark:bg-sky-900/40 dark:text-sky-300 border border-[#2b78a5]/25 text-[11px] font-black hover:bg-[#2b78a5] hover:text-white transition-colors" @click="printSheetKind('roll-call', m)">كشف المناداة</button>
                                <button type="button" x-show="!isExamSheet(m)" data-od-action="print-coursework-detail" class="px-3.5 py-1.5 rounded-lg bg-[#2b78a5]/10 text-[#14268d] dark:bg-sky-900/40 dark:text-sky-300 border border-[#2b78a5]/25 text-[11px] font-black hover:bg-[#2b78a5] hover:text-white transition-colors" @click="printSheetKind('coursework-detail', m)">تفاصيل الأعمال</button>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
        <div x-show="sheets.message" class="rounded-xl border border-rose-200 bg-rose-50 dark:bg-rose-950/30 dark:border-rose-800 px-3.5 py-2.5 text-xs font-bold text-rose-700 dark:text-rose-300" x-text="sheets.message"></div>
    </div>
    @endif

    {{-- =====================================================================
         TAB 4: أرشيف الوثائق الصادرة
         ===================================================================== --}}
    @if($odCanArchive)
    <div x-show="activeTab === 'archive'" class="p-6 md:p-7 rounded-[20px] border space-y-5" data-od-archive :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="pb-4 border-b" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <h3 class="text-lg md:text-xl font-black tracking-tight" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">أرشيف الوثائق الصادرة</h3>
            <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">ابحث بالاسم أو رقم القيد أو رقم الوثيقة، ثم اضغط «طباعة». الوثيقة الصادرة لا تُعدَّل ولا تُحذف، وإعادة طباعتها تحتاج إلى سبب.</p>
        </div>

        <div x-show="staleCount > 0" class="rounded-xl border border-amber-300 dark:border-amber-800 bg-amber-50 dark:bg-amber-950/30 text-amber-900 dark:text-amber-200 p-3.5 text-xs font-bold flex flex-wrap items-center justify-between gap-2" data-od-stale-banner>
            <span><span class="font-black" x-text="staleCount"></span> وثيقة سارية تغيّرت نتائجها بعد إصدارها؛ يُنصح بإعادة إصدارها.</span>
            <button type="button" class="px-3 py-1 rounded-lg border border-amber-400 bg-white/80 dark:bg-slate-900/60 text-[11px] font-black" @click="filters.stale = !filters.stale; loadArchive(1)" x-text="filters.stale ? 'عرض الكل' : 'عرض هذه الوثائق'"></button>
        </div>

        @if($odUser && $odUser->hasPermission('documents.approve_central'))
        <div class="rounded-xl border border-emerald-300 dark:border-emerald-800 bg-emerald-50 dark:bg-emerald-950/30 text-emerald-900 dark:text-emerald-200 p-3.5 text-xs font-bold flex flex-wrap items-center justify-between gap-3" data-od-pending-approval>
            <span>وثائق بانتظار اعتمادك المركزي (كشف سنوات النقل وغيره مما يتطلب اعتماداً مركزياً).</span>
            <button type="button" data-od-action="show-pending" @click="filters.status = 'PENDING_CENTRAL'; filters.stale = false; loadArchive(1)" class="px-3.5 py-1.5 rounded-lg border border-emerald-400 bg-white/80 dark:bg-slate-900/60 text-[11px] font-black">عرض القائمة</button>
        </div>
        @endif

        {{-- Search: one box (serial, name or academic number) and the few lists that matter; the rest under «خيارات أخرى». --}}
        <div class="rounded-2xl border p-4 space-y-3" :class="darkMode ? 'bg-slate-950/40 border-slate-800' : 'bg-slate-50/70 border-slate-200/80'">
            <div class="flex flex-wrap items-end gap-2">
                <label class="text-xs font-bold space-y-1 flex-1 min-w-[220px]">
                    <span class="block text-slate-600 dark:text-slate-300">بحث</span>
                    <input type="search" x-model="filters.q" @keydown.enter.prevent="loadArchive(1)" data-od-filter-q placeholder="اسم الطالب أو رقم القيد أو رقم الوثيقة"
                           class="w-full px-3 py-2.5 rounded-xl border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                </label>
                <label class="text-xs font-bold space-y-1 w-full sm:w-56" x-show="types.length">
                    <span class="block text-slate-600 dark:text-slate-300">نوع الوثيقة</span>
                    <select x-model="filters.type" @change="loadArchive(1)" data-od-filter-type class="w-full px-3 py-2.5 rounded-xl border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                        <option value="">كل الأنواع</option>
                        <template x-for="t in types" :key="'f' + t.code"><option :value="t.code" x-text="t.name"></option></template>
                    </select>
                </label>
                <button type="button" data-od-action="archive-search" @click="loadArchive(1)" :disabled="archiveBusy"
                        class="px-6 py-2.5 rounded-xl bg-gradient-to-r from-[#2b78a5] to-[#14268d] text-white text-xs font-black shadow-sm hover:opacity-95 disabled:opacity-50">بحث</button>
                <button type="button" @click="archiveMore = !archiveMore" class="px-3 py-2.5 text-xs font-bold text-[#14268d] dark:text-sky-300 hover:underline" x-text="archiveMore ? 'إخفاء الخيارات' : 'خيارات أخرى'"></button>
            </div>
            <div x-show="archiveMore || filters.status || filters.year || filters.branch" class="flex flex-wrap items-end gap-2">
                <label class="text-xs font-bold space-y-1 w-full sm:w-48">
                    <span class="block text-slate-600 dark:text-slate-300">الحالة</span>
                    <select x-model="filters.status" @change="loadArchive(1)" class="w-full px-3 py-2 rounded-xl border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                        <option value="">كل الحالات</option>
                        <option value="VALID">سارية</option>
                        <option value="PENDING_CENTRAL">بانتظار الاعتماد المركزي</option>
                        <option value="REVOKED">ملغاة</option>
                        <option value="REISSUED">أُعيد إصدارها</option>
                    </select>
                </label>
                <label class="text-xs font-bold space-y-1 w-full sm:w-48">
                    <span class="block text-slate-600 dark:text-slate-300">العام الدراسي</span>
                    <select x-model="filters.year" @change="loadArchive(1)" data-od-filter-year class="w-full px-3 py-2 rounded-xl border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                        <option value="">كل الأعوام</option>
                        @foreach($odYears as $y)
                        <option value="{{ $y->id }}">{{ $y->name }}</option>
                        @endforeach
                    </select>
                </label>
                @if($odUser && $odUser->hasGlobalAccessScope())
                <label class="text-xs font-bold space-y-1 w-full sm:w-56">
                    <span class="block text-slate-600 dark:text-slate-300">الفرع</span>
                    <select x-model="filters.branch" @change="loadArchive(1)" data-od-filter-branch class="w-full px-3 py-2 rounded-xl border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                        <option value="">كل الفروع</option>
                        @foreach($odBranches as $b)
                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                        @endforeach
                    </select>
                </label>
                @endif
                <button type="button" @click="resetArchiveFilters()" :disabled="archiveBusy" class="px-3 py-2 text-xs font-bold text-slate-500 hover:underline disabled:opacity-50">مسح البحث</button>
            </div>
        </div>

        <div x-show="action" class="rounded-2xl border-2 p-4 space-y-3" data-od-reason-dialog
             :class="action && action.kind === 'revoke' ? 'border-rose-300 bg-rose-50/70 dark:border-rose-800 dark:bg-rose-950/30' : 'border-[#2b78a5]/40 bg-sky-50/70 dark:border-sky-800 dark:bg-sky-950/30'">
            <div class="text-sm font-black" x-text="action ? ((action.kind === 'revoke' ? 'إلغاء الوثيقة ' : (action.kind === 'reprint' ? 'إعادة طباعة الوثيقة ' : 'إعادة إصدار الوثيقة ')) + action.doc.serial_label + ' (' + (action.doc.student_name || '') + ')') : ''"></div>
            <label class="text-xs font-bold space-y-1.5 block">
                <span x-text="action && action.kind === 'revoke' ? 'سبب الإلغاء (10 أحرف على الأقل)' : (action && action.kind === 'reprint' ? 'طُبعت هذه الوثيقة من قبل. اكتب سبب إعادة طباعتها (5 أحرف على الأقل)' : 'سبب إعادة الإصدار')"></span>
                <textarea :value="action ? action.reason : ''" @input="if (action) { action.reason = $event.target.value }" rows="2" class="w-full px-3 py-2 rounded-xl border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'"></textarea>
            </label>
            <div class="flex gap-2">
                <button type="button" data-od-action="confirm-reason" @click="confirmAction()" :disabled="archiveBusy" class="px-5 py-2 rounded-xl text-white text-xs font-black disabled:opacity-50" :class="action && action.kind === 'revoke' ? 'bg-rose-600 hover:bg-rose-700' : 'bg-[#14268d] hover:opacity-95'">تأكيد</button>
                <button type="button" @click="action = null" class="px-4 py-2 rounded-xl border text-xs font-bold" :class="darkMode ? 'border-slate-700 bg-slate-900 text-slate-300' : 'border-slate-300 bg-white text-slate-700'">تراجع</button>
            </div>
        </div>
        <div x-show="archiveMessage" class="rounded-xl border border-rose-200 bg-rose-50 dark:bg-rose-950/30 dark:border-rose-800 px-3.5 py-2.5 text-xs font-bold text-rose-700 dark:text-rose-300" data-od-archive-message x-text="archiveMessage"></div>

        {{-- Archive list: student, document, date, and the print button first. --}}
        <div class="flex items-center justify-between text-xs font-bold text-slate-500" x-show="archive.length">
            <span x-text="'عدد الوثائق: ' + archiveTotal"></span>
            <span x-show="archiveBusy">جارٍ التحميل…</span>
        </div>
        <div class="overflow-x-auto rounded-2xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <table class="w-full text-xs text-right" data-od-archive-table>
                <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'">
                    <tr>
                        <th class="px-3.5 py-3 font-black">الطالب</th>
                        <th class="px-3.5 py-3 font-black">الوثيقة</th>
                        <th class="px-3.5 py-3 font-black">تاريخ الإصدار</th>
                        <th class="px-3.5 py-3 font-black text-left"></th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="d in archive" :key="d.id">
                        <tr class="border-t transition-colors align-top" :class="darkMode ? 'border-slate-800 hover:bg-slate-800/40' : 'border-[#e8ebf2] hover:bg-slate-50/70'">
                            <td class="px-3.5 py-3">
                                <div class="font-black text-[13px]" :class="darkMode ? 'text-slate-100' : 'text-slate-900'" x-text="d.student_name"></div>
                                <div class="text-[11px] text-slate-500 mt-0.5" x-show="d.academic_number" x-text="'رقم القيد: ' + d.academic_number"></div>
                            </td>
                            <td class="px-3.5 py-3">
                                <div class="font-bold" x-text="d.document_type_name"></div>
                                <div class="mt-1 flex flex-wrap items-center gap-1.5">
                                    <span class="font-mono text-[11px] text-slate-500" x-text="d.serial_label"></span>
                                    <span x-show="d.status !== 'VALID'" class="inline-flex items-center px-2 py-0.5 rounded-full text-[10.5px] font-black border" :class="statusBadgeClass(d.status)" x-text="statusLabel(d.status)"></span>
                                    <span x-show="d.source_changed_at" class="text-amber-700 dark:text-amber-400 font-black text-[10.5px]">تغيّرت النتائج بعد الإصدار</span>
                                </div>
                            </td>
                            <td class="px-3.5 py-3 whitespace-nowrap">
                                <div class="font-bold" x-text="dayText(d.issued_at)"></div>
                                <div class="text-[11px] text-slate-500 mt-0.5" x-text="Number(d.print_count) > 0 ? ('طُبعت ' + d.print_count + (Number(d.print_count) === 1 ? ' مرة' : ' مرات')) : 'لم تُطبع بعد'"></div>
                            </td>
                            <td class="px-3.5 py-3 text-left whitespace-nowrap">
                                <div class="inline-flex flex-wrap justify-end gap-1.5">
                                    @if($odUser && $odUser->hasPermission('documents.reprint'))
                                    <button type="button" x-show="d.status === 'VALID'" @click="reprint(d)" data-od-action="reprint" class="px-4 py-1.5 rounded-lg bg-[#14268d] text-white text-[11.5px] font-black hover:opacity-90" x-text="Number(d.print_count) > 0 ? 'إعادة طباعة' : 'طباعة'"></button>
                                    @endif
                                    @if($odUser && $odUser->hasPermission('documents.approve_central'))
                                    <button type="button" x-show="d.status === 'PENDING_CENTRAL'" @click="approve(d)" class="px-3 py-1.5 rounded-lg border border-emerald-400 bg-emerald-50 dark:bg-emerald-950/40 text-emerald-700 dark:text-emerald-300 text-[11px] font-black hover:bg-emerald-600 hover:text-white transition-colors">اعتماد مركزي</button>
                                    @endif
                                    @if($odUser && $odUser->hasPermission('documents.reissue'))
                                    <button type="button" x-show="d.status === 'VALID'" @click="askReason(d, 'reissue')" class="px-3 py-1.5 rounded-lg border text-[11px] font-bold" :class="darkMode ? 'border-slate-700 text-slate-300 hover:bg-slate-800' : 'border-slate-300 text-slate-700 hover:bg-slate-100'">إعادة إصدار</button>
                                    @endif
                                    @if($odUser && $odUser->hasPermission('documents.revoke'))
                                    <button type="button" x-show="d.status === 'VALID' || d.status === 'PENDING_CENTRAL'" @click="askReason(d, 'revoke')" class="px-3 py-1.5 rounded-lg border border-rose-300 text-rose-700 dark:text-rose-300 text-[11px] font-bold hover:bg-rose-600 hover:text-white transition-colors">إلغاء</button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    </template>
                    <tr x-show="!archive.length && !archiveBusy"><td colspan="4" class="px-3 py-8 text-center text-slate-500 font-bold">لا توجد وثائق مطابقة.</td></tr>
                </tbody>
            </table>
        </div>

        <div x-show="archiveLast > 1" class="flex items-center justify-between gap-3 text-xs font-bold" data-od-archive-pager>
            <button type="button" @click="loadArchive(archivePage - 1)" :disabled="archivePage <= 1 || archiveBusy" class="px-3.5 py-1.5 rounded-xl border disabled:opacity-50" :class="darkMode ? 'border-slate-700 bg-slate-900' : 'border-slate-300 bg-white'">السابق</button>
            <span>صفحة <span x-text="archivePage"></span> من <span x-text="archiveLast"></span></span>
            <button type="button" @click="loadArchive(archivePage + 1)" :disabled="archivePage >= archiveLast || archiveBusy" class="px-3.5 py-1.5 rounded-xl border disabled:opacity-50" :class="darkMode ? 'border-slate-700 bg-slate-900' : 'border-slate-300 bg-white'">التالي</button>
        </div>

    </div>
    @endif

    {{-- =====================================================================
         TAB 5: قوالب الوثائق والموقّعون
         ===================================================================== --}}
    @if($odCanTemplates)
    <div x-show="activeTab === 'templates'" class="p-6 md:p-7 rounded-[20px] border space-y-5" data-od-templates :class="darkMode ? 'bg-slate-900/90 border-slate-800' : 'bg-white border-[#e8ebf2] shadow-[0_12px_24px_rgba(15,23,42,0.05)]'">
        <div class="pb-4 border-b" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <h3 class="text-lg md:text-xl font-black tracking-tight" :class="darkMode ? 'text-slate-100' : 'text-slate-900'">قوالب الوثائق والموقّعون</h3>
            <p class="text-xs text-slate-500 dark:text-slate-400 font-medium mt-0.5">نصوص الترويسة والعناوين تُعدَّل في مسودة جديدة ثم تُنشر؛ القالب المنشور لا يُعدَّل بل يُسحب عند نشر إصدار أحدث، والوثائق الصادرة سابقاً تحتفظ بقالبها. مسميات الموقّعين وأسماؤهم تُعدَّل من إعدادات الموقّعين.</p>
        </div>

        <div class="rounded-2xl border p-4" :class="darkMode ? 'bg-slate-950/40 border-slate-800' : 'bg-slate-50/70 border-slate-200/80'">
            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                <label class="text-xs font-bold space-y-1.5 md:col-span-2">
                    <span class="block text-slate-600 dark:text-slate-300">نوع الوثيقة</span>
                    <select x-model="tpl.type" @change="loadTemplates()" data-od-tpl-type class="w-full px-3 py-2.5 rounded-xl border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                        <option value="">اختر النوع</option>
                        <template x-for="t in tplTypes" :key="t.code"><option :value="t.code" x-text="t.name"></option></template>
                    </select>
                </label>
            </div>
        </div>

        <div x-show="tpl.list.length" class="overflow-x-auto rounded-2xl border" :class="darkMode ? 'border-slate-800' : 'border-[#e8ebf2]'">
            <table class="w-full text-xs text-right" data-od-tpl-table>
                <thead :class="darkMode ? 'bg-slate-800 text-slate-300' : 'bg-slate-50 text-slate-600'">
                    <tr>
                        <th class="px-3.5 py-2.5 font-black">الإصدار</th>
                        <th class="px-3.5 py-2.5 font-black">الحالة</th>
                        <th class="px-3.5 py-2.5 font-black">العام</th>
                        <th class="px-3.5 py-2.5 font-black">استُخدم في</th>
                        <th class="px-3.5 py-2.5 font-black text-left">إجراءات</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="t in tpl.list" :key="t.id">
                        <tr class="border-t" :class="darkMode ? 'border-slate-800 hover:bg-slate-800/40' : 'border-[#e8ebf2] hover:bg-slate-50'">
                            <td class="px-3.5 py-2.5 font-mono font-bold" x-text="t.version"></td>
                            <td class="px-3.5 py-2.5">
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-black border" :class="tplStatusBadgeClass(t.status)" x-text="tplStatus(t.status)"></span>
                            </td>
                            <td class="px-3.5 py-2.5" x-text="t.academic_year_id ? 'عام محدد' : 'الافتراضي لكل الأعوام'"></td>
                            <td class="px-3.5 py-2.5" x-text="t.used_count + ' وثيقة'"></td>
                            <td class="px-3.5 py-2.5 text-left space-x-reverse space-x-1.5 whitespace-nowrap">
                                <button type="button" class="px-2.5 py-1 rounded-lg border text-[11px] font-bold" :class="darkMode ? 'border-slate-700 hover:bg-slate-800' : 'border-slate-300 hover:bg-slate-100'" @click="tplSelect(t)">عرض</button>
                                <button type="button" x-show="t.status === 'DRAFT'" data-od-action="tpl-publish" @click="tplPublish(t)" class="px-2.5 py-1 rounded-lg border border-emerald-400 text-emerald-700 dark:text-emerald-300 text-[11px] font-black hover:bg-emerald-600 hover:text-white transition-colors">نشر</button>
                                <button type="button" data-od-action="tpl-preview" @click="tplPreview(t)" class="px-2.5 py-1 rounded-lg border border-[#2b78a5]/30 text-[#14268d] dark:text-sky-300 text-[11px] font-bold hover:bg-[#2b78a5] hover:text-white transition-colors">معاينة</button>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
        <div x-show="tpl.type && !tpl.list.length" class="text-xs font-bold text-slate-500">لا توجد قوالب لهذا النوع.</div>

        <div x-show="tpl.current" class="rounded-2xl border p-5 space-y-5" data-od-tpl-editor :class="darkMode ? 'border-slate-800 bg-slate-950/40' : 'border-slate-200 bg-slate-50/50'">
            <div class="flex flex-wrap items-center justify-between gap-2 pb-3 border-b" :class="darkMode ? 'border-slate-800' : 'border-slate-200'">
                <div class="text-sm font-black" x-text="tpl.current ? ('الإصدار ' + tpl.current.version + ' - ' + tplStatus(tpl.current.status)) : ''"></div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <label class="text-xs font-bold space-y-1.5"><span>الدولة</span><input type="text" x-model="tpl.form.gov_line" maxlength="80" class="w-full px-3 py-2 rounded-xl border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'"></label>
                <label class="text-xs font-bold space-y-1.5"><span>الوزارة</span><input type="text" x-model="tpl.form.ministry_line" maxlength="120" class="w-full px-3 py-2 rounded-xl border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'"></label>
                <label class="text-xs font-bold space-y-1.5"><span>الإدارة</span><input type="text" x-model="tpl.form.department_line" maxlength="120" class="w-full px-3 py-2 rounded-xl border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'"></label>
                <label class="text-xs font-bold space-y-1.5"><span>سطر المعهد (يقبل {branch_name} فقط)</span><input type="text" x-model="tpl.form.institute_line_template" maxlength="160" class="w-full px-3 py-2 rounded-xl border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'"></label>
                <label class="text-xs font-bold space-y-1.5 md:col-span-2"><span>عنوان الوثيقة (المتغيرات: {level} {year_hijri} {year_gregorian} {branch_name} {enrollment_type})</span><input type="text" x-model="tpl.form.title" maxlength="160" class="w-full px-3 py-2 rounded-xl border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'"></label>
                <label class="text-xs font-bold space-y-1.5 md:col-span-2"><span>نص التذييل</span><input type="text" x-model="tpl.form.footer_text" maxlength="400" class="w-full px-3 py-2 rounded-xl border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'"></label>
                <label class="text-xs font-bold space-y-1.5"><span>تسمية الجهة</span>
                    <select x-model="tpl.form.unit_word" class="w-full px-3 py-2 rounded-xl border text-xs font-bold" :class="darkMode ? 'bg-slate-900 border-slate-700 text-slate-100' : 'bg-white border-slate-300 text-slate-900'">
                        <option value="">دون تحديد</option><option value="قسم">قسم</option><option value="وحدة">وحدة</option>
                    </select></label>
                <label class="text-xs font-bold flex items-center gap-2 mt-5"><input type="checkbox" x-model="tpl.form.show_logos" class="rounded w-4 h-4"><span>إظهار الشعارات</span></label>
            </div>

            <div class="space-y-2.5 pt-2 border-t" :class="darkMode ? 'border-slate-800' : 'border-slate-200'" data-od-tpl-slots>
                <div class="text-xs font-black">الموقّعون في هذا القالب (من إعدادات الموقّعين)</div>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <template x-for="s in (tpl.current ? tpl.current.signatory_slots : [])" :key="s.slot_key">
                        <div class="rounded-xl border p-3 text-xs space-y-1" :class="darkMode ? 'bg-slate-900 border-slate-800' : 'bg-white border-slate-200'">
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-black" x-text="s.label || s.title"></span>
                                <span x-show="s.required && !s.defined" class="px-2 py-0.5 rounded-full bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-300 text-[10px] font-black">يمنع الإصدار حتى تُستكمل البيانات</span>
                                <span x-show="!s.required || s.defined" class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300 text-[10px] font-black">مكتمل</span>
                            </div>
                            <div class="text-slate-600 dark:text-slate-400" x-text="s.title ? ('المسمى: ' + s.title) : 'المسمى غير معرّف'"></div>
                            <div class="text-slate-600 dark:text-slate-400" x-text="s.name ? ('الاسم: ' + s.name) : 'الاسم غير مُدخل'"></div>
                        </div>
                    </template>
                </div>
            </div>

            <div class="flex flex-wrap gap-2">
                <button type="button" data-od-action="tpl-new-draft" @click="tplNewDraft()" :disabled="tpl.busy" class="px-5 py-2 rounded-xl bg-gradient-to-r from-[#2b78a5] to-[#14268d] text-white text-xs font-black shadow-sm hover:opacity-95 disabled:opacity-50">حفظ كمسودة جديدة (إصدار جديد)</button>
            </div>
        </div>
        <div x-show="tpl.message" class="rounded-xl border border-rose-200 bg-rose-50 dark:bg-rose-950/30 dark:border-rose-800 px-3.5 py-2.5 text-xs font-bold text-rose-700 dark:text-rose-300" data-od-tpl-message x-text="tpl.message"></div>
    </div>
    @endif
</div>
