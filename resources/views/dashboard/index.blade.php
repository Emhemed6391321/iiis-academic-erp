<!DOCTYPE html>
<html lang="ar" dir="rtl" x-data="academicApp()" x-init="initApp()" x-cloak :class="{ 'dark': darkMode }">
<head>
    @include('dashboard.partials.head')
</head>
<body :style="'font-family: ' + currentFontFamily + ' !important;'" 
      class="h-screen flex flex-col antialiased selection:bg-[#2b78a5] selection:text-white transition-colors duration-200 overflow-hidden"
      :class="[
          'theme-' + selectedThemeColor,
          darkMode ? 'bg-[#0b1120] text-slate-100' : 'bg-[#f6f7fb] text-[#1f2937]'
      ]"
      @keydown.window.prevent.ctrl.k="toggleSearchModal()">

    <!-- الشريط العلوي (Top Header) -->
    @include('dashboard.partials.header')

    <!-- مساحة العمل الرئيسية مع الشريط الجانبي (Main Layout) -->
    <div class="layout-wrapper flex-1 flex overflow-hidden min-h-0">
        
        <!-- الشريط الجانبي (Sidebar) -->
        @include('dashboard.partials.sidebar')

        <!-- مساحة العمل المركزية (Main Workspace) -->
        <main class="flex-1 min-w-0 overflow-y-auto p-4 sm:p-6 lg:p-8 space-y-6">

            {{-- 1. الرئيسية --}}
            @include('dashboard.sections.dashboard')
            @include('dashboard.partials.studies_style')
            @include('dashboard.sections.studies_hub')
            @include('dashboard.sections.studies_guide')
            @include('dashboard.sections.service_frame')
            {{-- The guide's data (about 400 KB) is a separate file the browser keeps, not part of every page load. The view has no Blade code, so its markup is printed as is. --}}
            @php($sopPath = resource_path('views/dashboard/sections/procedures.blade.php'))
            @php($sopView = file_get_contents($sopPath))
            {!! substr($sopView, 0, strpos($sopView, '<script>')) !!}
            <script src="{{ route('sop-directory.js', ['v' => filemtime($sopPath)]) }}"></script>
            @if(auth()->user() && auth()->user()->hasGlobalAccessScope())
                @include('dashboard.sections.matrix')
            @endif

            {{-- 2. شؤون الطلاب والتعليم --}}
            @include('dashboard.sections.students')
            @include('dashboard.sections.student_file')
            {{-- مؤقت: إضافة طلاب السنتين الثانية والثالثة من ملف (المدير العام فقط) --}}
            @if(auth()->user() && auth()->user()->isSuperAdmin())
                @include('dashboard.sections.continuing_import')
            @endif
            @include('dashboard.sections.student_workflow')
            @include('dashboard.sections.excuses')
            @include('dashboard.sections.attendance')
            @include('dashboard.sections.study_and_exams')
            @include('dashboard.sections.grading')
            @include('dashboard.sections.transcripts')
            @include('dashboard.sections.batch_print')

            {{-- 3. الهيكل الأكاديمي والمناهج --}}
            @include('dashboard.sections.academic_structure')
            @include('dashboard.sections.curriculum')

            {{-- 003: الأعوام والقواعد (not rendered at all for users without an academic permission; never under study_and_exams) --}}
            @if(auth()->user() && auth()->user()->hasPermission('academic_years.manage|periods.manage|catalog.manage|rules.view|rules.edit|rules.publish|enrollments.view'))
                @if(auth()->user()->hasPermission('academic_years.manage|windows.view'))
                    @include('dashboard.sections.academic_years')
                @endif
                @if(auth()->user()->hasPermission('periods.manage|windows.view'))
                    @include('dashboard.sections.assessment_periods')
                @endif
                @if(auth()->user()->hasPermission('catalog.manage|rules.view'))
                    @include('dashboard.sections.subject_catalog')
                @endif
                @if(auth()->user()->hasPermission('rules.view'))
                    @include('dashboard.sections.rule_sets')
                    @include('dashboard.sections.rule_editor')
                    @include('dashboard.sections.rule_simulator')
                @endif
                @if(auth()->user()->hasPermission('enrollments.view'))
                    @include('dashboard.sections.enrollments_ledger')
                @endif
            @endif

            {{-- 007: استيراد السجلات التاريخية (central staff holding import.view, module open) --}}
            @if(auth()->user() && auth()->user()->hasGlobalAccessScope() && auth()->user()->hasPermission('import.view') && \App\Support\Modules\FeatureSwitch::isOpen('historical_import'))
                @include('dashboard.sections.import')
            @endif
            {{-- 006: الوثائق الرسمية (hidden unless the user may issue and the module is open) --}}
            @if(auth()->user() && auth()->user()->hasPermission('documents.issue_branch|documents.issue_central|documents.archive.view|documents.templates.manage') && \App\Support\Modules\FeatureSwitch::isOpen('official_documents'))
                @include('dashboard.sections.official_documents')
                @include('dashboard.sections.official_documents_script')
            @endif
            {{-- 008: التقارير والإحصائيات (not rendered at all while the reports_statistics module is closed or without a report permission) --}}
            @if(auth()->user() && \App\Support\Modules\FeatureSwitch::isOpen('reports_statistics') && auth()->user()->hasPermission(\App\Services\Reports\ReportRegistry::VIEW_PERMISSIONS))
                @include('dashboard.sections.reports')
            @endif

            {{-- 4. الفروع --}}
            @include('dashboard.sections.branches_directory')
            @include('dashboard.sections.branch_requests')
            @include('dashboard.sections.branch_contracts')

            {{-- 5. الجودة والاعتمادات والرقابة --}}
            @include('dashboard.sections.approvals')
            @include('dashboard.sections.data_quality')
            @if(auth()->user() && auth()->user()->hasGlobalAccessScope())
                @include('dashboard.sections.audit')
                @include('dashboard.sections.error_monitoring')

                {{-- 6. إدارة النظام والمستخدمين والحوكمة --}}
                @include('dashboard.sections.users')
                @include('dashboard.sections.admin_settings')
                @include('dashboard.sections.org_structure')
                @include('dashboard.sections.settings')
                @include('dashboard.sections.themes')
            @endif

            {{-- 7. التحديثات والدعم --}}
            @include('dashboard.sections.updates')
            @if(auth()->user() && auth()->user()->hasGlobalAccessScope())
                @include('dashboard.sections.bug_reports')
            @endif
            @include('dashboard.sections.profile')

        </main>
    </div>

    <!-- النوافذ المنبثقة والنصوص البرمجية (Modals & Scripts) -->
    @include('dashboard.modals.all_modals')
    @include('dashboard.modals.scripts_loader')

</body>
</html>