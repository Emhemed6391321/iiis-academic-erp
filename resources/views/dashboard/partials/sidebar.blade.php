<!-- =========================================================================
     RESPONSIVE HYBRID SIDEBAR (IN-FLOW DESKTOP + OFF-CANVAS MOBILE DRAWER)
     نظام المعهد التخصصي للدراسات الإسلامية - IIIS Academic ERP
     ========================================================================= -->

<!-- 1. خلفية معتمة للهواتف والأجهزة اللوحية فقط (Mobile Backdrop) -->
<div x-show="mobileSidebarOpen" 
     x-cloak
     x-transition:enter="transition-opacity ease-linear duration-200"
     x-transition:enter-start="opacity-0"
     x-transition:enter-end="opacity-100"
     x-transition:leave="transition-opacity ease-linear duration-200"
     x-transition:leave-start="opacity-100"
     x-transition:leave-end="opacity-0"
     @click="closeMobileSidebar()"
     class="fixed inset-0 bg-slate-950/60 backdrop-blur-xs z-40 md:hidden"
     aria-hidden="true">
</div>

<!-- 2. الشريط الجانبي المصنف (In-Flow على الديسكتوب + Drawer منزلق للموبايل) -->
<aside class="sidebar-container transition-sidebar flex flex-col border-l select-none overflow-hidden z-50 md:z-30 shrink-0"
       :class="[
           sidebarCollapsed ? 'md:w-20' : 'md:w-72',
           mobileSidebarOpen ? 'translate-x-0 shadow-2xl' : 'translate-x-full md:translate-x-0',
           darkMode ? 'bg-[#151f32] border-slate-800 text-slate-300' : 'bg-white border-[#e8ebf2] text-slate-600'
       ]"
       @keydown.window.escape="closeMobileSidebar()"
       aria-label="القائمة الجانبية للنظام">
    
    <!-- رأس القائمة للهواتف (Mobile Header with Close Button) -->
    <div class="md:hidden flex items-center justify-between p-3.5 border-b flex-shrink-0"
         :class="darkMode ? 'border-slate-800 bg-slate-900/80 text-white' : 'border-[#e8ebf2] bg-slate-50 text-slate-800'">
        <div class="flex items-center gap-2 min-w-0">
            <div class="w-8 h-8 rounded-lg bg-white border border-slate-200 dark:border-slate-700 flex items-center justify-center p-0.5 overflow-hidden flex-shrink-0 shadow-sm">
                <img :src="adminSettings.logoPreviewUrl || adminSettings.profile.logo_url || '/images/logo.png'" 
                     class="w-full h-full object-contain" 
                     alt="شعار المعهد">
            </div>
            <div class="min-w-0">
                <span class="text-xs font-black truncate block">القائمة الرئيسية</span>
                <span class="text-[0.625rem] text-slate-400 font-mono">ERP v2.0</span>
            </div>
        </div>
        <button @click.stop="closeMobileSidebar()" 
                type="button"
                aria-label="إغلاق القائمة"
                class="p-1.5 rounded-xl border border-slate-200 dark:border-slate-700 text-slate-400 hover:text-slate-600 dark:hover:text-white transition-colors cursor-pointer">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
        </button>
    </div>

    <!-- رأس القائمة لسطح المكتب (Desktop Collapse Header) -->
    <div class="hidden md:flex items-center justify-between p-3 border-b flex-shrink-0"
         :class="darkMode ? 'border-slate-800/80 bg-slate-900/40' : 'border-slate-100 bg-slate-50/50'">
        <div x-show="!sidebarCollapsed" x-transition.opacity class="flex items-center gap-2 min-w-0">
            <span class="text-xs font-black text-slate-400 uppercase tracking-wider">لوحة التنقل السريع</span>
        </div>
        <button @click.stop="sidebarCollapsed = !sidebarCollapsed; localStorage.setItem('institute_sidebar_collapsed', sidebarCollapsed ? '1' : '0')"
                type="button"
                :title="sidebarCollapsed ? 'توسيع القائمة الجانبية' : 'طي القائمة الجانبية'"
                class="p-1.5 rounded-lg border text-slate-400 hover:text-slate-700 dark:hover:text-white transition-all cursor-pointer mx-auto"
                :class="darkMode ? 'border-slate-700/60 bg-slate-800/50 hover:bg-slate-800' : 'border-slate-200/80 bg-white hover:bg-slate-100 shadow-xs'">
            <svg class="w-4 h-4 transition-transform duration-200" :class="{ 'rotate-180': sidebarCollapsed }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 19l-7-7 7-7m8 14l-7-7 7-7" />
            </svg>
        </button>
    </div>

    <!-- محتوى الأقسام الـ 10 مع شريط تمرير ناعم ومخصص -->
    <div class="flex-1 overflow-y-auto custom-scrollbar p-3 space-y-4"
         @click="if (!isDesktopView() && $event.target.closest('button, a')) closeMobileSidebar()">
        
        {{-- Recently visited screens of this user (public/js/nav-tools.js). --}}
        <div data-nav-recent data-user="{{ auth()->id() }}" x-show="!sidebarCollapsed && $store.nav && $store.nav.visible().length" x-cloak>
            <div class="px-3 text-[0.6875rem] font-extrabold mb-2"><span>زرتها مؤخراً</span></div>
            <div class="grid grid-cols-2 gap-1.5">
                <template x-for="r in ($store.nav ? $store.nav.visible() : [])" :key="r.key">
                    <button type="button" @click="$store.nav.open(r)" :title="r.label" class="px-2.5 py-2 text-[0.6875rem] font-bold text-right leading-tight"><span class="block truncate" x-text="r.label"></span></button>
                </template>
            </div>
        </div>

        <!-- 1. الرئيسية -->
        <div>
            <div x-show="!sidebarCollapsed" class="px-3 text-[0.6875rem] font-extrabold uppercase tracking-wider text-slate-400 mb-2 flex items-center gap-2">
                <span>الرئيسية</span>
            </div>
            <div class="space-y-1">
                <button @click="currentSection = 'dashboard'; if (!kpis || Object.keys(kpis).length === 0) loadDashboard();"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'dashboard' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="لوحة المؤشرات">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">لوحة المؤشرات</span>
                </button>
            </div>
        </div>

        <!-- 2. شؤون الطلاب -->
        <div>
            <div x-show="!sidebarCollapsed" class="px-3 text-[0.6875rem] font-extrabold uppercase tracking-wider text-slate-400 mb-2">
                <span>شؤون الطلاب</span>
            </div>
            <div class="space-y-1">
                <!-- سجل الطلاب -->
                <button @click="currentSection = 'students'; if (!studentRegistry.loaded) loadRegistry(1);"
                        x-show="hasPermission('students.view')"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'students' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="سجل الطلاب">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">سجل الطلاب</span>
                </button>

                <!-- الحضور والغياب -->
                <button @click="currentSection = 'attendance'; loadAttendanceSheet()"
                        x-show="hasPermission('attendance.view')"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'attendance' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="الحضور والغياب">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">الحضور والغياب</span>
                </button>

                {{-- مؤقت: للمدير العام فقط --}}
                @if(auth()->user() && auth()->user()->isSuperAdmin())
                <button type="button" @click="currentSection = 'continuing_import'"
                        data-continuing-import-nav
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'continuing_import' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="إضافة طلاب السنتين الثانية والثالثة">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">إضافة طلاب الثانية والثالثة</span>
                </button>
                @endif

                <!-- زر ملف الطالب — يظهر عند تحديد طالب -->
                <button @click="currentSection = 'student_file'"
                        x-show="studentFile.student !== null && hasPermission('students.view')"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all relative"
                        :class="[
                            currentSection === 'student_file' ? (darkMode ? 'bg-primary-dark text-white shadow-lg shadow-primary/30' : 'bg-primary-dark text-white shadow-md') : (darkMode ? 'hover:bg-primary-dark/30 text-blue-300 border border-primary-dark/40' : 'hover:bg-blue-50 text-primary-dark border border-blue-200'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="ملف الطالب النشط">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H5a2 2 0 00-2 2v9a2 2 0 002 2h14a2 2 0 002-2V8a2 2 0 00-2-2h-5m-4 0V5a2 2 0 114 0v1m-4 0a2 2 0 104 0m-5 8a2 2 0 100-4 2 2 0 000 4zm0 0c1.306 0 2.417.835 2.83 2M9 14a3.001 3.001 0 00-2.83 2M15 11h3m-3 4h2" /></svg>
                    <div x-show="!sidebarCollapsed" class="flex flex-col items-start min-w-0">
                        <span class="truncate max-w-[170px]" x-text="studentFile.student ? studentFile.student.full_name : ''"></span>
                        <span class="text-[0.625rem] opacity-70">ملف الطالب النشط</span>
                    </div>
                </button>

                <!-- المناهج والمقررات -->
                {{-- Client decision 2026-11-10: the curriculum screen belongs to the studies-and-exams department page
                     (sections/studies_hub.blade.php moves every data-*-sidebar-group there). --}}
                {{-- 2.18.4: curriculum and structure are set by the general administration; a branch user does not see them. --}}
                @if(auth()->user() && auth()->user()->hasPermission('curriculum.view') && auth()->user()->hasGlobalAccessScope())
                <div data-curriculum-sidebar-group="curriculum">
                    <div x-show="!sidebarCollapsed" class="px-3 text-[0.6875rem] font-extrabold uppercase tracking-wider text-slate-400 mb-2">
                        <span>المناهج والمراحل</span>
                    </div>
                    <div class="space-y-1">
                <button @click="currentSection = 'curriculum'; loadCourses()"
                        x-show="hasPermission('curriculum.view')"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'curriculum' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="المناهج والمقررات">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">المناهج والمقررات</span>
                </button>
                <button @click="currentSection = 'academic_structure'; loadAcademicStructureData()"
                        x-show="hasPermission('curriculum.view')"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'academic_structure' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="المراحل والشُعب والأقسام">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">المراحل والشُعب والأقسام</span>
                </button>
                    </div>
                </div>
                @endif

                <!-- نواقص البيانات -->
                <button @click="currentSection = 'data_quality'; loadDataQualityAudit()"
                        x-show="hasPermission('students.view')"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'data_quality' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-primary-dark/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="نواقص البيانات">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01" />
                    </svg>
                    <span x-show="!sidebarCollapsed" class="truncate flex-1 text-right">نواقص البيانات</span>
                </button>

                <!-- طلبات الطلاب -->
                <button @click="currentSection = 'student_workflow'; loadWorkflowData()"
                        x-show="hasPermission('students.view')"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'student_workflow' ? (darkMode ? 'bg-gradient-to-r from-indigo-600 to-violet-700 text-white shadow-lg shadow-indigo-950/40' : 'bg-gradient-to-r from-indigo-600 to-violet-700 text-white shadow-md shadow-indigo-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="طلبات الطلاب">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                    </svg>
                    <span x-show="!sidebarCollapsed" class="truncate flex-1 text-right">طلبات الطلاب</span>
                    <span x-show="!sidebarCollapsed && workflowCounters.total_pending_workflow > 0"
                          class="px-1.5 py-0.5 text-[0.625rem] font-black rounded-full bg-rose-500 text-white"
                          x-text="workflowCounters.total_pending_workflow"></span>
                </button>
            </div>
        </div>

        {{-- 003 US10: «الأعوام والقواعد». Rendered only for users holding one of the academic permissions (hq_it_office holds none,
             so nothing is rendered for it). Deliberately a separate group: nothing here lives under the locked study_and_exams «قريباً» block. --}}
        {{-- One button for the whole studies-and-exams department (sections/studies_hub.blade.php shows it when the user has any service). --}}
        <div data-studies-hub-nav style="display:none">
            <button type="button" @click="currentSection = 'studies_hub'"
                    class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2.5 rounded-xl text-xs font-extrabold transition-all"
                    :class="[
                        currentSection === 'studies_hub' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md') : (darkMode ? 'text-slate-300 hover:bg-slate-800/60 hover:text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900'),
                        sidebarCollapsed ? '!justify-center px-0' : ''
                    ]"
                    title="قسم الدراسة والامتحانات">
                <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path></svg>
                <span x-show="!sidebarCollapsed" class="truncate">قسم الدراسة والامتحانات</span>
            </button>
        </div>

        {{-- 010: the teachers department. One link; its pages carry their own tabs and open inside the dashboard frame (public/js/nav-tools.js). --}}
        @php($teachersOpen = \App\Support\Modules\FeatureSwitch::isOpen('teachers_affairs'))
        @if(auth()->user() && ($teachersOpen || \App\Support\Modules\ModuleCode::mayEnter('teachers_affairs')) && auth()->user()->hasPermission('teachers.view|teachers.timetable.view|teachers.attendance|teachers.transfers.request|teachers.transfers.decide|teachers.reports|teachers.settings'))
        <div>
            <a href="{{ $teachersOpen ? '/teachers' : '/teachers-code' }}" data-teachers-nav
               class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2.5 rounded-xl text-xs font-extrabold transition-all"
               :class="[
                   currentSection === 'service_frame' && $store.frame && $store.frame.url.startsWith('/teachers') ? 'bg-primary-dark text-white' : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                   sidebarCollapsed ? '!justify-center px-0' : ''
               ]"
               title="قسم شؤون المعلمين">
                <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4h18M4 4v11a1 1 0 001 1h7M20 4v5M8 8h6M8 12h3M17 15a2.5 2.5 0 100-5 2.5 2.5 0 000 5zM12.5 21a4.5 4.5 0 019 0" /></svg>
                <span x-show="!sidebarCollapsed" class="truncate">قسم شؤون المعلمين</span>
            </a>
        </div>
        @endif

        {{-- 012: the paper textbook store; opens inside the dashboard frame like the teachers department. --}}
        @if(auth()->user() && \App\Support\Modules\FeatureSwitch::isOpen('textbook_store') && auth()->user()->hasPermission('books.view|books.central|books.branch'))
        <div>
            <a href="/books" data-books-nav
               class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2.5 rounded-xl text-xs font-extrabold transition-all"
               :class="[
                   currentSection === 'service_frame' && $store.frame && $store.frame.url.startsWith('/books') ? 'bg-primary-dark text-white' : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                   sidebarCollapsed ? '!justify-center px-0' : ''
               ]"
               title="مخزن الكتب المدرسية">
                <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 19V5h4v14H5zM9 19V8h4v11H9zM13.5 8.5l3.8-1 2.9 10.6-3.8 1L13.5 8.5zM3 21h18" /></svg>
                <span x-show="!sidebarCollapsed" class="truncate">مخزن الكتب المدرسية</span>
            </a>
        </div>
        @endif

        {{-- The stores of furniture and supplies, their permits and stocktaking; opens inside the dashboard frame. --}}
        @if(auth()->user() && \App\Support\Modules\FeatureSwitch::isOpen('warehouse') && auth()->user()->hasPermission('warehouse.view|warehouse.central|warehouse.branch'))
        <div>
            <a href="/warehouse" data-warehouse-nav
               class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2.5 rounded-xl text-xs font-extrabold transition-all"
               :class="[
                   currentSection === 'service_frame' && $store.frame && $store.frame.url.startsWith('/warehouse') ? 'bg-primary-dark text-white' : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                   sidebarCollapsed ? '!justify-center px-0' : ''
               ]"
               title="المخازن والجرد">
                <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 21V9l9-5 9 5v12M7 21v-8h10v8M7 17h10" /></svg>
                <span x-show="!sidebarCollapsed" class="truncate">المخازن والجرد</span>
            </a>
        </div>
        @endif

        {{-- The task boards of the staff; opens inside the dashboard frame. The number is the account's own open tasks. --}}
        @if(auth()->user() && \App\Support\Modules\FeatureSwitch::isOpen('task_boards') && auth()->user()->hasPermission('tasks.view|tasks.manage'))
        <div>
            <a href="/tasks" data-tasks-nav
               class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2.5 rounded-xl text-xs font-extrabold transition-all"
               :class="[
                   currentSection === 'service_frame' && $store.frame && $store.frame.url.startsWith('/tasks') ? 'bg-primary-dark text-white' : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                   sidebarCollapsed ? '!justify-center px-0' : ''
               ]"
               title="لوحة المهام">
                <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4h4v16H4zM10 4h4v10h-4zM16 4h4v13h-4z" /></svg>
                <span x-show="!sidebarCollapsed" class="truncate">لوحة المهام</span>
                @if($myOpenTasks = \App\Models\StaffTask::openFor(auth()->user()))<span x-show="!sidebarCollapsed" class="mr-auto" aria-label="مهام مفتوحة مسندة إليك">{{ $myOpenTasks }}</span>@endif
            </a>
        </div>
        @endif

        {{-- 013: the videos of the staff; opens inside the dashboard frame. --}}
        @if(auth()->user() && \App\Support\Modules\FeatureSwitch::isOpen('video_portal') && auth()->user()->hasPermission('videos.view|videos.manage'))
        <div>
            <a href="/videos" data-videos-nav
               class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2.5 rounded-xl text-xs font-extrabold transition-all"
               :class="[
                   currentSection === 'service_frame' && $store.frame && $store.frame.url.startsWith('/videos') ? 'bg-primary-dark text-white' : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                   sidebarCollapsed ? '!justify-center px-0' : ''
               ]"
               title="الفيديوهات">
                <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 5h16a1 1 0 011 1v12a1 1 0 01-1 1H4a1 1 0 01-1-1V6a1 1 0 011-1zM10 9v6l5-3-5-3z" /></svg>
                <span x-show="!sidebarCollapsed" class="truncate">الفيديوهات</span>
            </a>
        </div>
        @endif

        {{-- The digital books and approved notes; opens inside the dashboard frame. --}}
        @if(auth()->user() && \App\Support\Modules\FeatureSwitch::isOpen('digital_books') && auth()->user()->hasPermission('digital_books.view|digital_books.manage|digital_books.approve'))
        <div>
            <a href="/digital-books" data-digital-books-nav
               class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2.5 rounded-xl text-xs font-extrabold transition-all"
               :class="[
                   currentSection === 'service_frame' && $store.frame && $store.frame.url.startsWith('/digital-books') ? 'bg-primary-dark text-white' : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                   sidebarCollapsed ? '!justify-center px-0' : ''
               ]"
               title="المكتبة الرقمية">
                <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.5C10 5 7 4.5 3 5v13c4-.5 7 0 9 1.5 2-1.5 5-2 9-1.5V5c-4-.5-7 0-9 1.5zM12 6.5v13" /></svg>
                <span x-show="!sidebarCollapsed" class="truncate">المكتبة الرقمية</span>
            </a>
        </div>
        @endif

        @php($acSidebarUser = auth()->user())
        @if($acSidebarUser && \App\Support\Modules\TestGate::allows() && $acSidebarUser->hasPermission('academic_years.manage|periods.manage|catalog.manage|rules.view|rules.edit|rules.publish|enrollments.view'))
        <div data-ac-sidebar-group="academic-structure-rules" x-show="hasPermission('academic_years.manage|periods.manage|catalog.manage|rules.view|rules.edit|rules.publish|enrollments.view')">
            <div x-show="!sidebarCollapsed" class="px-3 text-[0.6875rem] font-extrabold uppercase tracking-wider text-slate-400 mb-2">
                <span>الأعوام والقواعد</span>
            </div>
            <div class="space-y-1">
                @foreach([
                    ['key' => 'years', 'section' => 'ac_years', 'perm' => 'academic_years.manage|windows.view', 'label' => 'الأعوام الدراسية', 'icon' => 'M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z'],
                    ['key' => 'periods', 'section' => 'ac_periods', 'perm' => 'periods.manage|windows.view', 'label' => 'فترات التقييم', 'icon' => 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z'],
                    ['key' => 'subjects', 'hq' => true, 'section' => 'ac_subjects', 'perm' => 'catalog.manage|rules.view', 'label' => 'المقررات والشُّعب', 'icon' => 'M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253'],
                    ['key' => 'rulesets', 'hq' => true, 'section' => 'ac_rulesets', 'perm' => 'rules.view', 'label' => 'قواعد الأعوام', 'icon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                    ['key' => 'simulator', 'hq' => true, 'section' => 'ac_simulator', 'perm' => 'rules.view', 'label' => 'محاكاة القواعد', 'icon' => 'M9.75 3.104v5.714a2.25 2.25 0 01-.659 1.591L5 14.5m4.75-11.396c-.251.023-.501.05-.75.082m.75-.082a24.301 24.301 0 014.5 0m0 0v5.714c0 .597.237 1.17.659 1.591L19.8 15.3M14.25 3.104c.251.023.501.05.75.082M19.8 15.3l-1.57.393A9.065 9.065 0 0112 15a9.065 9.065 0 00-6.23-.693L5 14.5m14.8.8l1.402 1.402c1.232 1.232.65 3.318-1.067 3.611A48.309 48.309 0 0112 21c-2.773 0-5.491-.235-8.135-.687-1.718-.293-2.3-2.379-1.067-3.61L5 14.5'],
                    ['key' => 'enrollments', 'section' => 'ac_enrollments', 'perm' => 'enrollments.view', 'label' => 'سجل القيد السنوي', 'icon' => 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z'],
                    ['key' => 'editor', 'hq' => true, 'section' => 'ac_editor', 'perm' => 'rules.view', 'label' => 'تعديل القواعد', 'icon' => 'M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z'],
                ] as $acItem)
                {{-- 2.18.4: catalog and rule screens (hq) belong to the general administration; a branch user reads its roster only. --}}
                @if($acSidebarUser->hasPermission($acItem['perm']) && (empty($acItem['hq']) || $acSidebarUser->hasGlobalAccessScope()))
                <button type="button" @click="acOpen('{{ $acItem['key'] }}')"
                        data-ac-nav="{{ $acItem['section'] }}"
                        x-show="hasPermission('{{ $acItem['perm'] }}')"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === '{{ $acItem['section'] }}' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="{{ $acItem['label'] }}">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $acItem['icon'] }}" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">{{ $acItem['label'] }}</span>
                </button>
                @endif
                @endforeach
            </div>
        </div>
        @endif

        {{-- 006: الوثائق الرسمية. Rendered only for an issuer while the module is open. --}}
        @if(auth()->user() && auth()->user()->hasPermission('documents.issue_branch|documents.issue_central|documents.archive.view|documents.templates.manage') && \App\Support\Modules\FeatureSwitch::isOpen('official_documents'))
        <div data-od-sidebar-group="official-documents">
            <div x-show="!sidebarCollapsed" class="px-3 text-[0.6875rem] font-extrabold uppercase tracking-wider text-slate-400 mb-2">
                <span>الوثائق والكشوف</span>
            </div>
            <div class="space-y-1">
                <button type="button" @click="currentSection = 'official_documents'" data-od-nav="official_documents"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'official_documents' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="الوثائق والكشوف">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">الوثائق والكشوف</span>
                </button>
            </div>
        </div>
        @endif

        <!-- 3. الدراسة والامتحانات والكنترول -->
        <div x-show="hasPermission('grades.view|reports.print_official')">
            <div x-show="!sidebarCollapsed" class="px-3 text-[0.6875rem] font-extrabold uppercase tracking-wider text-slate-400 mb-2">
                <span>الدراسة والامتحانات والكنترول</span>
            </div>
            <div class="space-y-1">
                <!-- قسم الدراسة والامتحانات -->
                <button @click="currentSection = 'study_and_exams'" data-studies-legacy-nav
                                                :aria-disabled="isModuleLocked('study_and_exams') ? 'true' : 'false'"
                        :title="isModuleLocked('study_and_exams') ? 'قسم الدراسة والامتحانات - قريباً ومقفل حالياً' : 'قسم الدراسة والامتحانات'"
                        x-show="hasPermission('grades.view')"
                        class="w-full flex items-center justify-between px-3 py-2 rounded-xl text-xs font-bold transition-all group"
                        :class="[
                            darkMode ? 'text-slate-300 hover:bg-slate-800/60 hover:text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900',
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="قسم الدراسة والامتحانات">
                    <div class="flex items-center space-x-3 space-x-reverse min-w-0">
                        <svg class="w-5 h-5 flex-shrink-0 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z" />
                        </svg>
                        <span x-show="!sidebarCollapsed" class="truncate">قسم الدراسة والامتحانات</span>
                    </div>
                    
                <span x-show="!sidebarCollapsed" class="ml-2 flex-shrink-0 text-[0.5625rem] font-black px-1.5 py-0.5 rounded-md bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300">قريباً</span>
                </button>

                <!-- الشهادات والوثائق والتحقق -->
                <button @click="currentSection = 'transcripts'" data-studies-legacy-nav
                                                :aria-disabled="isModuleLocked('transcripts') ? 'true' : 'false'"
                        :title="isModuleLocked('transcripts') ? 'الشهادات والوثائق - قريباً ومقفل حالياً' : 'الشهادات والوثائق'"
                        x-show="hasPermission('reports.print_official')"
                        class="w-full flex items-center justify-between px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700',
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="الشهادات والوثائق">
                    <div class="flex items-center space-x-3 space-x-reverse min-w-0">
                        <svg class="w-5 h-5 flex-shrink-0 text-slate-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1zm12 0h2a1 1 0 001-1V5a1 1 0 00-1-1h-2a1 1 0 00-1 1v2a1 1 0 001 1zM5 20h2a1 1 0 001-1v-2a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1z" /></svg>
                        <span x-show="!sidebarCollapsed" class="truncate">الشهادات والوثائق</span>
                    </div>
                    
                <span x-show="!sidebarCollapsed" class="ml-2 flex-shrink-0 text-[0.5625rem] font-black px-1.5 py-0.5 rounded-md bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300">قريباً</span>
                </button>

                <!-- الطباعة الرسمية والتصدير -->
                <button @click="currentSection = 'batch_print'" data-studies-legacy-nav
                                                :aria-disabled="isModuleLocked('batch_print') ? 'true' : 'false'"
                        :title="isModuleLocked('batch_print') ? 'الطباعة والتصدير - قريباً ومقفل حالياً' : 'الطباعة والتصدير'"
                        x-show="hasPermission('reports.print_official')"
                        class="w-full flex items-center justify-between px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700',
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="الطباعة والتصدير">
                    <div class="flex items-center space-x-3 space-x-reverse min-w-0">
                        <svg class="w-5 h-5 flex-shrink-0 text-slate-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" /></svg>
                        <span x-show="!sidebarCollapsed" class="truncate">الطباعة الرسمية والتصدير</span>
                    </div>
                    
                <span x-show="!sidebarCollapsed" class="ml-2 flex-shrink-0 text-[0.5625rem] font-black px-1.5 py-0.5 rounded-md bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300">قريباً</span>
                </button>
            </div>
        </div>

        {{-- 004: «رصد الدرجات والاعتماد». Rendered server-side only while the marks_entry module is open (closed = nothing at all,
             the module stays dark until the client opens it) and each link only for holders of its permission. The by-student screen is
             reached from a sheet (it needs an enrolment), so it has no link here. --}}
        <?php
            $mkUser = auth()->user();
            $mkLinks = [];
            if ($mkUser && \App\Support\Modules\FeatureSwitch::isOpen('marks_entry')) {
                foreach ([
                    ['key' => 'sheets', 'href' => '/marks/sheets', 'perm' => 'marks.view', 'label' => 'كشوف الرصد', 'icon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01'],
                    ['key' => 'central', 'href' => '/marks/central', 'perm' => 'marks.approve_central', 'label' => 'الاعتماد المركزي', 'icon' => 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z'],
                    ['key' => 'unlock-requests', 'href' => '/marks/unlock-requests', 'perm' => 'marks.unlock_request|marks.unlock_decide', 'label' => 'طلبات فك الاعتماد', 'icon' => 'M8 11V7a4 4 0 118 0m-4 8v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2z'],
                    ['key' => 'diploma', 'href' => '/marks/diploma', 'perm' => 'marks.enter_diploma', 'label' => 'درجات امتحان الدبلوم', 'icon' => 'M12 14l9-5-9-5-9 5 9 5zm0 0l6.16-3.422a12.083 12.083 0 01.665 6.479A11.952 11.952 0 0012 20.055a11.952 11.952 0 00-6.824-2.998 12.078 12.078 0 01.665-6.479L12 14z'],
                    ['key' => 'seats', 'href' => '/marks/seats', 'perm' => 'marks.seats_branch|marks.seats_central', 'label' => 'أرقام الجلوس', 'icon' => 'M7 20l4-16m2 16l4-16M6 9h14M4 15h14'],
                    ['key' => 'control', 'href' => '/marks/control', 'perm' => 'marks.seats_branch|marks.seats_central', 'label' => 'القاعات واللجان', 'icon' => 'M4 5h6v6H4zM14 5h6v6h-6zM4 15h6v4H4zM14 15h6v4h-6z'],
                    ['key' => 'confidential', 'href' => '/marks/confidential', 'perm' => 'marks.confidential_manage', 'label' => 'الأرقام السرية', 'icon' => 'M15 12a3 3 0 11-6 0 3 3 0 016 0z M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z'],
                    ['key' => 'legacy', 'href' => '/marks/legacy', 'perm' => 'marks.view', 'label' => 'الدرجات القديمة (للقراءة)', 'icon' => 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z'],
                ] as $mkItem) {
                    if ($mkUser->hasPermission($mkItem['perm'])) {
                        $mkLinks[] = $mkItem;
                    }
                }
            }
        ?>
        @if(count($mkLinks) > 0)
        <div data-marks-sidebar-group="marks-entry">
            <div x-show="!sidebarCollapsed" class="px-3 text-[0.6875rem] font-extrabold uppercase tracking-wider text-slate-400 mb-2">
                <span>رصد الدرجات والاعتماد</span>
            </div>
            <div class="space-y-1">
                @foreach($mkLinks as $mkItem)
                <a href="{{ $mkItem['href'] }}"
                   data-marks-nav="{{ $mkItem['key'] }}"
                   class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                   :class="[
                       darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700',
                       sidebarCollapsed ? '!justify-center px-0' : ''
                   ]"
                   title="{{ $mkItem['label'] }}">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $mkItem['icon'] }}" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">{{ $mkItem['label'] }}</span>
                </a>
                @endforeach
            </div>
        </div>
        @endif

        {{-- 005: «النتائج». Server-side only while results_rollover is open (closed = nothing at all), and each link only for holders of its page's permission.
             Every page of the module is linked here, each by the permission of its own route. --}}
        <?php
            $rsUser = auth()->user();
            $rsLinks = [];
            if ($rsUser && \App\Support\Modules\FeatureSwitch::isOpen('results_rollover')) {
                foreach ([
                    ['key' => 'results', 'href' => '/results', 'perm' => 'results.view', 'label' => 'النتائج', 'icon' => 'M9 12l2 2 4-4M7.835 4.697a3.42 3.42 0 001.946-.806 3.42 3.42 0 014.438 0 3.42 3.42 0 001.946.806 3.42 3.42 0 013.138 3.138 3.42 3.42 0 00.806 1.946 3.42 3.42 0 010 4.438 3.42 3.42 0 00-.806 1.946 3.42 3.42 0 01-3.138 3.138 3.42 3.42 0 00-1.946.806 3.42 3.42 0 01-4.438 0 3.42 3.42 0 00-1.946-.806 3.42 3.42 0 01-3.138-3.138 3.42 3.42 0 00-.806-1.946 3.42 3.42 0 010-4.438 3.42 3.42 0 00.806-1.946 3.42 3.42 0 013.138-3.138z'],
                    ['key' => 'recompute', 'href' => '/results/recompute', 'perm' => 'results.recompute_request|results.recompute_approve', 'label' => 'إعادة الاحتساب', 'icon' => 'M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15'],
                    ['key' => 'rounds', 'href' => '/rounds', 'perm' => 'results.compute', 'label' => 'الدور الثاني', 'icon' => 'M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15'],
                    ['key' => 'releases', 'href' => '/releases', 'perm' => 'results.view', 'label' => 'إعلان النتائج', 'icon' => 'M11 5.882V19.24a1.76 1.76 0 01-3.417.592l-2.147-6.15M18 13a3 3 0 100-6M5.436 13.683A4.001 4.001 0 017 6h1.832c4.1 0 7.625-1.234 9.168-3v14c-1.543-1.766-5.067-3-9.168-3H7a3.988 3.988 0 01-1.564-.317z'],
                    ['key' => 'central-board', 'href' => '/releases/central-board', 'perm' => 'results.approve_release', 'label' => 'الاعتماد المركزي للنتائج', 'icon' => 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z'],
                    ['key' => 'appeals', 'href' => '/appeals', 'perm' => 'appeals.file|appeals.review|appeals.decide', 'label' => 'التظلمات', 'icon' => 'M3 6l3 1m0 0l-3 9a5.002 5.002 0 006.001 0M6 7l3 9M6 7l6-2m6 2l3-1m-3 1l-3 9a5.002 5.002 0 006.001 0M18 7l3 9m-3-9l-6-2m0-2v2m0 16V5m0 16H9m3 0h3'],
                    ['key' => 'rollover', 'href' => '/rollover', 'perm' => 'rollover.plan|enrollment_changes.request', 'label' => $rsUser->hasPermission('rollover.plan') ? 'الترفيع السنوي وتجديد الانتساب' : 'تجديد الانتساب', 'icon' => 'M13 7h8m0 0v8m0-8l-8 8-4-4-6 6'],
                    ['key' => 'enrollment-changes', 'href' => '/enrollment-changes', 'perm' => 'enrollment_changes.request|enrollment_changes.decide|enrollment_changes.apply_suspension|admin_requests.decide.exceptional_year', 'label' => 'تغيير القيد', 'icon' => 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z'],
                    ['key' => 'enrollment-status', 'href' => '/enrollment-status', 'perm' => 'enrollments.change_status', 'label' => 'الحالة السنوية', 'icon' => 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z'],
                ] as $rsItem) {
                    if ($rsUser->hasPermission($rsItem['perm'])) {
                        $rsLinks[] = $rsItem;
                    }
                }
            }
        ?>
        @if(count($rsLinks) > 0)
        <div data-results-sidebar-group="results-rollover">
            <div x-show="!sidebarCollapsed" class="px-3 text-[0.6875rem] font-extrabold uppercase tracking-wider text-slate-400 mb-2">
                <span>النتائج والترفيع</span>
            </div>
            <div class="space-y-1">
                @foreach($rsLinks as $rsItem)
                <a href="{{ $rsItem['href'] }}"
                   data-results-nav="{{ $rsItem['key'] }}"
                   class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                   :class="[
                       darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700',
                       sidebarCollapsed ? '!justify-center px-0' : ''
                   ]"
                   title="{{ $rsItem['label'] }}">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $rsItem['icon'] }}" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">{{ $rsItem['label'] }}</span>
                </a>
                @endforeach
            </div>
        </div>
        @endif

        {{-- 007: «استيراد السجلات التاريخية». Central staff only (never rendered for a branch user) and only while the historical_import module is open;
             the module stays closed by default, so nothing is rendered until the client opens it. --}}
        @if(auth()->user() && auth()->user()->hasGlobalAccessScope() && auth()->user()->hasPermission('import.view') && \App\Support\Modules\FeatureSwitch::isOpen('historical_import'))
        <div data-import-sidebar-group="historical-import">
            <div x-show="!sidebarCollapsed" class="px-3 text-[0.6875rem] font-extrabold uppercase tracking-wider text-slate-400 mb-2">
                <span>استيراد السجلات التاريخية</span>
            </div>
            <div class="space-y-1">
                <button type="button" @click="currentSection = 'import_hub'"
                        data-import-nav="import_hub"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'import_hub' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="استيراد السجلات">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">استيراد السجلات</span>
                </button>
            </div>
        </div>
        @endif

        {{-- 008: «التقارير والإحصائيات». Server-side only while reports_statistics is open (closed = nothing at all) and for holders of a report permission. --}}
        @if(auth()->user() && \App\Support\Modules\FeatureSwitch::isOpen('reports_statistics') && auth()->user()->hasPermission(\App\Services\Reports\ReportRegistry::VIEW_PERMISSIONS))
        <div data-reports-sidebar-group="reports">
            <div x-show="!sidebarCollapsed" class="px-3 text-[0.6875rem] font-extrabold uppercase tracking-wider text-slate-400 mb-2">
                <span>التقارير والإحصائيات</span>
            </div>
            <div class="space-y-1">
                <button type="button" @click="currentSection = 'reports'" data-reports-nav="reports"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'reports' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="التقارير والإحصائيات">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">التقارير والإحصائيات</span>
                </button>
            </div>
        </div>
        @endif

        <!-- 4. الفروع -->
        <div x-show="hasPermission('branches.view|branches.requests')">
            <div x-show="!sidebarCollapsed" class="px-3 text-[0.6875rem] font-extrabold uppercase tracking-wider text-slate-400 mb-2">
                <span>الفروع</span>
            </div>
            <div class="space-y-1">
                <button @click="currentSection = 'branches_directory'; if (branchesList.length === 0) { loadBranchOperations(); setTimeout(() => initBranchesMap(), 250); }"
                        x-show="hasPermission('branches.view')"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'branches_directory' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="دليل الفروع">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">دليل الفروع</span>
                </button>

                @if(auth()->user() && auth()->user()->hasGlobalAccessScope())
                <button @click="openNewBranchModal()"
                        x-show="hasPermission('branches.manage')"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all text-emerald-600 dark:text-emerald-400 hover:bg-emerald-500/10 border border-emerald-500/25 bg-emerald-500/5"
                        :class="sidebarCollapsed ? '!justify-center px-0' : ''"
                        title="إضافة فرع">
                    <svg class="w-5 h-5 flex-shrink-0 text-emerald-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate font-black">إضافة فرع</span>
                </button>
                @endif

                <button @click="currentSection = 'branch_requests'; if (branchRequestsList.length === 0) loadBranchOperations();"
                        x-show="hasPermission('branches.view|branches.requests')"
                        class="w-full flex items-center justify-between px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'branch_requests' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="طلبات الصيانة">
                    <div class="flex items-center space-x-3 space-x-reverse min-w-0">
                        <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" /><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
                        <span x-show="!sidebarCollapsed" class="truncate">طلبات الصيانة</span>
                    </div>
                    <span x-show="!sidebarCollapsed && branchOverview.pending_requests > 0" 
                          class="px-2 py-0.5 rounded-full text-[0.625rem] font-bold bg-amber-500/20 text-amber-300"
                          x-text="branchOverview.pending_requests"></span>
                </button>

                <button @click="currentSection = 'branch_contracts'"
                        x-show="hasPermission('branches.view')"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'branch_contracts' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="عقود المقرات">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">عقود المقرات</span>
                </button>
            </div>
        </div>

        <!-- 5. الإدارة والنظام (حصري للإدارة المركزية والعامة) -->
        @if(auth()->user() && auth()->user()->hasGlobalAccessScope())
        <div x-show="hasPermission('users.view|MANAGE_ROLES|audit.view|admin_settings.view|windows.view')">
            <div x-show="!sidebarCollapsed" class="px-3 text-[0.6875rem] font-extrabold uppercase tracking-wider text-slate-400 mb-2">
                <span>الإدارة والنظام</span>
            </div>
            <div class="space-y-1">
                <button @click="currentSection = 'users'; if (usersList.length === 0) loadUsers();"
                        x-show="hasPermission('users.view|users.manage')"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'users' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="إدارة المستخدمين">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">إدارة المستخدمين</span>
                </button>

                <button @click="currentSection = 'matrix'; if (Object.keys(matrixData).length === 0) loadMatrix();"
                        x-show="hasPermission('MANAGE_ROLES')"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'matrix' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="مصفوفة الصلاحيات">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">مصفوفة الصلاحيات</span>
                </button>

                <button @click="currentSection = 'audit'; if (!gradeLogsList || gradeLogsList.length === 0) loadAuditLogs();"
                        x-show="hasPermission('audit.view')"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'audit' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="سجل التدقيق">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">سجل التدقيق</span>
                </button>

                <button @click="currentSection = 'themes'"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'themes' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="المظهر والخطوط">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21a4 4 0 01-4-4V5a2 2 0 012-2h4a2 2 0 012 2v12a4 4 0 01-4 4zm0 0h12a2 2 0 002-2v-4a2 2 0 00-2-2h-2.343M11 7.343l1.657-1.657a2 2 0 012.828 0l2.829 2.829a2 2 0 010 2.828l-8.486 8.485M7 17h.01" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">المظهر والخطوط</span>
                </button>

                <!-- الإعدادات الإدارية -->
                <button @click="currentSection = 'admin_settings'; loadAdminSettingsMaster()"
                        x-show="hasPermission('admin_settings.view|admin_settings.manage')"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2.5 rounded-xl text-xs font-bold transition-all relative group"
                        :class="[
                            currentSection === 'admin_settings' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-primary-dark/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="الإعدادات الإدارية">
                    <span class="p-1 rounded-lg transition-colors flex-shrink-0" :class="currentSection === 'admin_settings' ? 'bg-white/20 text-white' : (darkMode ? 'bg-slate-800 text-blue-400' : 'bg-blue-50 text-primary')">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4" />
                        </svg>
                    </span>
                    <span x-show="!sidebarCollapsed" class="truncate font-black">الإعدادات الإدارية</span>
                    <span x-show="!sidebarCollapsed" :class="currentSection === 'admin_settings' && '!bg-white/20 !text-white !border-white/30'" class="mr-auto px-1.5 py-0.5 rounded text-[0.625rem] font-mono bg-amber-400/20 text-amber-700 dark:text-amber-300 border border-amber-400/30">مركزي</span>
                </button>

                <!-- الإعدادات والتقويم الدراسي -->
                <button @click="currentSection = 'settings'; settingsTab = '{{ (\App\Support\Modules\TestGate::allows() && auth()->user()?->hasPermission('academic_years.manage')) ? 'calendar' : 'years' }}'; loadSettingsData()"
                        x-show="hasPermission('windows.view|windows.manage')"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all"
                        :class="[
                            currentSection === 'settings' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-blue-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="التقويم والسنة الدراسية">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" /><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
                    <span x-show="!sidebarCollapsed" class="truncate">التقويم والسنة الدراسية</span>
                </button>
            </div>
        </div>
        @endif

        <!-- 6. التوثيق والدليل وسجل التحديثات -->
        <div>
            <div x-show="!sidebarCollapsed" class="px-3 text-[0.6875rem] font-extrabold uppercase tracking-wider text-slate-400 mb-2">
                <span>المساعدة</span>
            </div>
            <div class="space-y-1">
                <!-- دليل الإجراءات -->
                <button @click="currentSection = 'procedures'"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all relative group"
                        :class="[
                            currentSection === 'procedures' ? (darkMode ? 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-lg shadow-blue-950/40' : 'bg-gradient-to-r from-primary to-primary-dark text-white shadow-md shadow-primary-dark/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="دليل الإجراءات">
                    <span class="p-1 rounded-lg transition-colors flex-shrink-0" :class="currentSection === 'procedures' ? 'bg-white/20 text-white' : (darkMode ? 'bg-slate-800 text-blue-400' : 'bg-blue-50 text-primary')">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253" />
                        </svg>
                    </span>
                    <span x-show="!sidebarCollapsed" class="truncate font-black">دليل الإجراءات</span>
                    <span x-show="!sidebarCollapsed" :class="currentSection === 'procedures' && '!bg-white/20 !text-white !border-white/30'" class="mr-auto px-1.5 py-0.5 rounded text-[0.625rem] font-mono bg-primary/20 text-primary-dark dark:text-blue-300 border border-primary/30">دليل</span>
                </button>

                <!-- التحديثات -->
                <button @click="currentSection = 'updates'"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all relative group"
                        :class="[
                            currentSection === 'updates' ? (darkMode ? 'bg-gradient-to-r from-sky-600 to-blue-700 text-white shadow-lg shadow-sky-950/40' : 'bg-gradient-to-r from-sky-600 to-blue-700 text-white shadow-md shadow-sky-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="سجل التحديثات">
                    <span class="p-1 rounded-lg transition-colors flex-shrink-0" :class="currentSection === 'updates' ? 'bg-white/20 text-white' : (darkMode ? 'bg-slate-800 text-sky-400' : 'bg-sky-50 text-sky-600')">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z" />
                        </svg>
                    </span>
                    <span x-show="!sidebarCollapsed" class="truncate font-black">سجل التحديثات</span>
                    <span x-show="!sidebarCollapsed" :class="currentSection === 'updates' && '!bg-white/20 !text-white !border-white/30'" class="mr-auto px-1.5 py-0.5 rounded text-[0.625rem] font-mono bg-sky-500/20 text-sky-700 dark:text-sky-300 border border-sky-500/30" title="آخر إصدار منشور">v{{ \App\Models\SystemChangelog::latestPublishedVersion() }}</span>
                </button>

                <!-- بلاغات الأخطاء (حصري للإدارة المركزية والعامة) -->
                @if(auth()->user() && auth()->user()->hasGlobalAccessScope())
                <button @click="currentSection = 'bug-reports'"
                        class="w-full flex items-center space-x-3 space-x-reverse px-3 py-2 rounded-xl text-xs font-bold transition-all relative group"
                        :class="[
                            currentSection === 'bug-reports' ? (darkMode ? 'bg-gradient-to-r from-rose-600 to-pink-700 text-white shadow-lg shadow-rose-950/40' : 'bg-gradient-to-r from-rose-600 to-pink-700 text-white shadow-md shadow-rose-900/20') : (darkMode ? 'hover:bg-slate-800 text-slate-300' : 'hover:bg-[#f6f7fb] text-slate-700'),
                            sidebarCollapsed ? '!justify-center px-0' : ''
                        ]"
                        title="بلاغات الأخطاء">
                    <span class="p-1 rounded-lg transition-colors flex-shrink-0" :class="currentSection === 'bug-reports' ? 'bg-white/20 text-white' : (darkMode ? 'bg-slate-800 text-rose-400' : 'bg-rose-50 text-rose-600')">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                        </svg>
                    </span>
                    <span x-show="!sidebarCollapsed" class="truncate font-black">بلاغات الأخطاء</span>
                    <template x-if="bugReportsNavBadge > 0">
                        <span x-show="!sidebarCollapsed"
                              :class="currentSection === 'bug-reports' && '!bg-white/20 !text-white !border-white/30'" class="mr-auto px-1.5 py-0.5 rounded text-[0.625rem] font-mono bg-rose-500/20 text-rose-700 dark:text-rose-300 border border-rose-500/30 animate-pulse"
                              x-text="bugReportsNavBadge">
                        </span>
                    </template>
                </button>
                @endif
            </div>
        </div>

    </div>

    <!-- 3. تذييل القائمة (Sidebar Footer: User Card & Profile Link) -->
    <div class="p-3 border-t flex-shrink-0"
         :class="darkMode ? 'border-slate-800 bg-slate-900/80' : 'border-slate-100 bg-slate-50/70'">
        <div class="flex items-center" :class="sidebarCollapsed ? 'flex-col gap-2' : 'justify-between'">
            <button @click="currentSection = 'profile'" 
                    class="flex items-center space-x-3 space-x-reverse min-w-0 text-right hover:opacity-80 transition-opacity"
                    :title="authUserName">
                <div class="w-9 h-9 rounded-xl flex items-center justify-center font-bold text-white text-sm shadow flex-shrink-0"
                     :class="darkMode ? 'bg-blue-600' : 'bg-primary'">
                    {{ mb_substr(auth()->user()->name ?? 'م', 0, 1) }}
                </div>
                <div x-show="!sidebarCollapsed" class="min-w-0">
                    <p class="text-xs font-bold truncate" :class="darkMode ? 'text-white' : 'text-slate-800'">
                        {{ auth()->user()->name ?? 'مستخدم النظام' }}
                    </p>
                    <div class="flex items-center gap-1.5 mt-0.5">
                        <span class="relative flex h-2 w-2">
                            <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                            <span class="relative inline-flex rounded-full h-2 w-2 bg-emerald-500"></span>
                        </span>
                        <span class="text-[0.625rem] text-slate-400 font-medium">متصل الآن</span>
                    </div>
                </div>
            </button>

            <div class="flex items-center gap-1.5">
                <!-- زر سريع للملف الشخصي -->
                <button @click="currentSection = 'profile'"
                        x-show="!sidebarCollapsed"
                        title="الملف الشخصي"
                        class="p-2 rounded-xl border transition-colors"
                        :class="darkMode ? 'border-slate-700 text-slate-400 hover:text-white hover:bg-slate-800' : 'border-slate-200 text-slate-500 hover:text-slate-800 hover:bg-white'">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" /><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                    </svg>
                </button>

                <!-- زر تسجيل الخروج الآمن المباشر -->
                <form method="POST" action="/logout" class="m-0 inline-flex">
                    @csrf
                    <button type="submit"
                            title="تسجيل الخروج"
                            class="p-2 rounded-xl border border-rose-200 dark:border-rose-900/50 text-rose-500 hover:text-white hover:bg-rose-600 transition-all cursor-pointer shadow-xs">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
                        </svg>
                    </button>
                </form>
            </div>
        </div>
    </div>
</aside>
