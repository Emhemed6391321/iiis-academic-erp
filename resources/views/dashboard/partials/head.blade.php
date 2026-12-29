    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @include('partials.page-state')
    <title>البوابة الإلكترونية للمعهد التخصصي للدراسات الإسلامية (IIIS Enterprise ERP)</title>
    
    <!-- Precompiled Bulletproof Static CSS (Loads immediately with zero FOUC) -->
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ @filemtime(public_path('css/app.css')) ?: '1' }}">
    
    <!-- PWA Web App Manifest & Mobile Integration -->
    <link rel="manifest" href="/manifest.json">
    <meta name="theme-color" content="{{ \App\Services\AppearanceService::current()['dark'] }}">
    
    <!-- Offline Attendance Engine (IndexedDB + PWA Sync) -->
    <script src="{{ asset('js/offline-attendance.js') }}?v={{ @filemtime(public_path('js/offline-attendance.js')) ?: '1' }}"></script>
    <script>
        // the dashboard never scrolls as a whole (only <main> does); a browser still scrolls the page from code when a field inside
        // a service frame takes focus, which pushed the header out and left an empty strip below, so the page is put back at once
        window.addEventListener('scroll', function () { if (window.scrollY || window.scrollX) { window.scrollTo(0, 0); } }, { passive: true });
    </script>
    
    <!-- Tailwind CSS with Dark Mode Support (Local + CDN Fallback) -->
    <script src="{{ asset('js/tailwind.min.js') }}" onerror="this.onerror=null;this.src='https://cdn.tailwindcss.com'"></script>
    <script src="{{ asset('js/tailwind-theme.js') }}?v={{ @filemtime(public_path('js/tailwind-theme.js')) ?: '1' }}"></script>
    
    <!-- Leaflet.js for Live Interactive Map -->
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin=""/>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>

    <!-- SheetJS for Live Client-Side Excel (.xlsx) Parsing & Generation -->
    <script src="https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js"></script>

    <!-- 002 registration wizard (before the dashboard script: academicApp() mixes it in). Fail-closed fallback if the file is missing. -->
    <script src="{{ asset('js/registration-wizard.js') }}?v={{ @filemtime(public_path('js/registration-wizard.js')) ?: '1' }}"></script>
    <script>
        window.registrationWizardMixin = window.registrationWizardMixin || function () {
            var no = function () { return false; };
            return {
                regWizard: { missing: true, loadError: '', drafts: [], warnings: [], errors: {}, draftsOpen: false, draftId: null, savedAt: '', stale: false, saving: false },
                regSteps: function () { return []; }, regTabIndex: function () { return 1; }, regMaxUnlocked: function () { return 1; },
                regStepComplete: no, regCanApprove: no, regMissingList: function () { return []; }, regGoStep: no, regKeyGuard: no,
                regNext: no, regPrev: no, regInit: no, regResolve: no, regSaveDraft: no, regLoadDrafts: no, regResume: no, regDiscardDraft: no,
                docSlotsForModal: function (m) { return this.docSlotsFor(m.form); },
                missingRequiredDocsFor: function (m) { return this.missingRequiredDocs(m); },
                regSubmit: function () { this.showToast('تعذر تحميل معالج التسجيل، حدّث الصفحة.'); }
            };
        };
        window.registrationRequirementsEditor = window.registrationRequirementsEditor || function () { return { ed: { loaded: false, req: null, errors: [], message: 'تعذر تحميل المحرر، حدّث الصفحة.', core: [], coreCatalog: [] } }; };
    </script>

    <!-- 002 US6 central approval queue (T069), mixed into the dashboard by scripts.blade.php. Fail-closed stub if the file is missing. -->
    <script src="{{ asset('js/central-requests.js') }}?v={{ @filemtime(public_path('js/central-requests.js')) ?: '1' }}"></script>
    <script>
        window.centralRequestsMixin = window.centralRequestsMixin || function () {
            return {
                centralQ: { loading: false, message: 'تعذر تحميل قائمة الاعتماد المركزي، حدّث الصفحة.', rows: [], count: 0, types: [], filters: { type: '', status: '', branch_id: '', from: '', to: '', q: '' }, detail: null, notes: '', deciding: false },
                centralQuery: function () { return ''; }, centralLoadTypes: function () {}, centralLoad: function () {}, centralReset: function () {},
                centralOpen: function () {}, centralClose: function () {}, centralDecide: function () {}, centralPrint: function () {},
                centralPrintHtml: function () { return ''; }, centralTypeLabel: function (code) { return code; }
            };
        };
    </script>

    <!-- 003 academic structure & rules screens (years, catalogue, periods, rule sets, rule editor), mixed into the dashboard by scripts.blade.php. Fail-closed stub if the file is missing. -->
    <script src="{{ asset('js/nav-tools.js') }}?v={{ @filemtime(public_path('js/nav-tools.js')) ?: '1' }}"></script>
    <style>
        /* Sidebar appearance (client request 2026-11-10): same colours and identity, clearer groups and items. */
        aside .custom-scrollbar > div > div[class*="tracking-wider"],
        aside .custom-scrollbar > div[data-nav-recent] > div:first-child,
        [data-studies-hub-body] > div > div:first-child {
            position: relative; padding-inline-start: 14px; color: var(--primary); letter-spacing: 0; font-size: 11.5px;
        }
        aside .custom-scrollbar > div > div[class*="tracking-wider"]::before,
        aside .custom-scrollbar > div[data-nav-recent] > div:first-child::before,
        [data-studies-hub-body] > div > div:first-child::before {
            content: ''; position: absolute; inset-inline-start: 2px; top: 2px; bottom: 2px; width: 3px; border-radius: 3px;
            background: linear-gradient(180deg, var(--primary), var(--primary-dark));
        }
        .dark aside .custom-scrollbar > div > div[class*="tracking-wider"],
        .dark aside .custom-scrollbar > div[data-nav-recent] > div:first-child,
        .dark [data-studies-hub-body] > div > div:first-child { color: rgb(var(--primary-light-rgb, 124 192 230)); }
        aside .custom-scrollbar > div + div { padding-top: 14px; border-top: 1px dashed rgba(148, 163, 184, .28); }
        aside .custom-scrollbar button, [data-studies-hub-body] button, [data-studies-hub-body] a {
            border-radius: 12px; transition: background-color .15s ease, color .15s ease, transform .15s ease, box-shadow .15s ease;
        }
        aside .custom-scrollbar button:not([disabled]):hover, [data-studies-hub-body] button:hover, [data-studies-hub-body] a:hover { transform: translateX(-2px); }
        aside .custom-scrollbar button > svg, aside .custom-scrollbar button > div > svg,
        [data-studies-hub-body] button > svg, [data-studies-hub-body] a > svg {
            width: 26px; height: 26px; padding: 4.5px; border-radius: 9px; color: var(--primary); background: rgb(var(--primary-rgb) / .11); flex-shrink: 0;
        }
        .dark aside .custom-scrollbar button > svg, .dark aside .custom-scrollbar button > div > svg,
        .dark [data-studies-hub-body] button > svg, .dark [data-studies-hub-body] a > svg { color: rgb(var(--primary-light-rgb, 124 192 230)); background: rgb(var(--primary-light-rgb, 124 192 230) / .12); }
        aside .custom-scrollbar button[class*="from-"] > svg, [data-studies-hub-body] button[class*="from-"] > svg { color: #fff; background: rgba(255, 255, 255, .2); }
        [data-nav-recent] button { background: rgb(var(--primary-rgb) / .08); color: var(--primary-dark); }
        [data-nav-recent] button:hover { background: rgb(var(--primary-rgb) / .17); }
        .dark [data-nav-recent] button { background: rgb(var(--primary-light-rgb, 124 192 230) / .1); color: rgb(var(--shade-200, 207 231 245)); }
    </style>
    <script src="{{ asset('js/academic-structure.js') }}?v={{ @filemtime(public_path('js/academic-structure.js')) ?: '1' }}"></script>
    <script>
        window.academicStructureMixin = window.academicStructureMixin || function () {
            var no = function () { return false; };
            return {
                ac: { err: { years: 'تعذر تحميل شاشات الهيكل الأكاديمي، حدّث الصفحة.' }, busy: {}, notice: {}, years: [], periods: [], subjects: [], sections: [], reviewItems: [], branches: [], ruleSets: [], studyYears: [],
                      newYear: {}, relabel: {}, closing: {}, activating: {}, deleting: { blockers: [] }, newSubject: {}, subjectEdit: {}, yearName: {}, newSection: {}, resolve: {}, subjectFilter: {},
                      periodDraft: {}, extForm: {}, revokeForm: {}, copyForm: {}, availability: {}, newVersion: {}, withdrawForm: {}, publishing: {}, ruleSheets: { outdated: 0, to_correct: [] }, validation: { errors: [], warnings: [] }, compare: {},
                      ed: { validation: { errors: [], warnings: [] }, rows: [], levels: {}, cellErrors: {}, generalErrors: [], policyErrors: [], subjectsForLevel: {}, confirmDelete: null },
                      sim: { impact: {}, cases: [], differences: [], result: null, compareResult: null }, ledger: { rows: [], years: [], branches: [], filters: {}, meta: { current_page: 1, last_page: 1, total: 0 }, studentRows: null, review: null }, courseLink: { courses: [] } },
                acOpen: function () { this.showToast('تعذر تحميل شاشات الهيكل الأكاديمي، حدّث الصفحة.'); },
                acEditable: no, acYearClosed: no, acVersions: function () { return []; }, acInForce: function () { return null; }, acOtherVersions: function () { return []; }, acFrozenBehind: function () { return null; }, acMarksToCorrect: function () { return 0; }, acImpactLines: function () { return []; }, acStamp: function () { return ''; }, acLevelKeys: function () { return []; }, acRowsView: function () { return []; },
                acBands: function () { return []; }, acPolicySections: function () { return []; }, acRuleColumns: function () { return []; }, acTermFields: function () { return []; },
                acFilteredSubjects: function () { return []; }, acPeriodKeys: function () { return []; }, acLevelScopes: function () { return []; },
                acPolicyTabErrors: function () { return []; }, acTermsError: function () { return []; }, acLiveErrorsFor: function () { return []; },
                acCellError: function () { return ''; }, acRowHasErrors: no, acRowDirty: no, acDirtyCount: function () { return 0; }, acPolicyDirty: no,
                acP: function () { return ''; }, acExpectedTotal: function () { return ''; }, acCentralHas: no, acAvailableSubjects: function () { return []; },
                acPeriodLabel: function (k) { return k; }, acReasonLabel: function (k) { return k; }, acScopeLabel: function (k) { return k; }, acLifecycleLabel: function (k) { return k; }, acStatusLabel: function (k) { return k; },
                acTypeLabel: function (k) { return k; }, acPathLabel: function (k) { return k; }, acShowValue: function (v) { return v; }, acChangeLabel: function (k) { return k; },
                acRounds: function () { return []; }, acRoundLabel: function (k) { return k; }, acEnrollStatuses: function () { return []; }, acEnrollStatusLabel: function (k) { return k; },
                acEnrollSourceLabel: function (k) { return k; }, acOutcomeLabel: function (k) { return k; }, acSimSubjects: function () { return []; }, acSimChanged: no, acSimDiffLabel: function (k) { return k; },
                acLedgerStudent: function () { return ''; }, acCourseSubject: function () { return ''; },
                acPrintUrl: function () { return '#'; }, acYearName: function () { return ''; }, acBranchName: function () { return ''; }, acBp: function () { return ''; }
            };
        };
    </script>

    <!-- Alpine.js Plugins & Core (Local + CDN Fallback) -->
    <script defer src="{{ asset('js/alpine-collapse.min.js') }}" onerror="this.onerror=null;this.src='https://cdn.jsdelivr.net/npm/@alpinejs/collapse@3.14.1/dist/cdn.min.js'"></script>
    <script defer src="{{ asset('js/alpine.min.js') }}" onerror="this.onerror=null;this.src='https://cdn.jsdelivr.net/npm/alpinejs@3.14.1/dist/cdn.min.js'"></script>
    
    <style>
        :root {
            --white: #ffffff;
            --bg-body: #f6f7fb;
            --bg-card: #ffffff;
            --text-main: #1f2937;
            --text-secondary: #6b7280;
            --success: #10b981;
            --warning: #f59e0b;
            --danger: #ef4444;
            --info: #3b82f6;
            --border-color: #e8ebf2;
            --shadow-soft: 0 12px 24px rgba(15, 23, 42, 0.06);
            --shadow-hover: 0 18px 32px rgba(15, 23, 42, 0.10);
            --radius-main: 20px;
            --radius-sm: 12px;
            --transition: all 0.3s ease;
        }

        body, button, input, select, textarea, table, kbd {
            font-family: var(--app-font-family) !important;
        }

        .dark {
            --white: #ffffff;
            --bg-body: #0b1120;
            --bg-card: #151f32;
            --text-main: #f3f4f6;
            --text-secondary: #94a3b8;
            --border-color: #1e293b;
            --shadow-soft: 0 12px 24px rgba(0, 0, 0, 0.25);
            --shadow-hover: 0 18px 32px rgba(0, 0, 0, 0.35);
        }

        [x-cloak] { display: none !important; }
        .transition-sidebar { transition: width 0.25s cubic-bezier(0.4, 0, 0.2, 1), transform 0.25s cubic-bezier(0.4, 0, 0.2, 1); }

        /* ── RESPONSIVE HYBRID SIDEBAR ARCHITECTURE (Desktop In-Flow + Mobile Drawer) ── */
        html, body {
            height: 100%;
            max-height: 100vh;
            overflow: hidden;
            margin: 0;
            padding: 0;
        }
        body {
            display: flex;
            flex-direction: column;
            height: 100vh;
            width: 100%;
            overflow: hidden;
            overflow: clip;
        }
        /* only <main> scrolls: clip (unlike hidden) cannot be scrolled from code, e.g. by a focused field inside a service frame */
        .layout-wrapper { overflow: clip !important; }
        body > header {
            flex-shrink: 0;
            width: 100%;
            z-index: 30;
        }
        .layout-wrapper {
            flex: 1 1 0%;
            min-height: 0;
            display: flex !important;
            flex-direction: row !important;
            overflow: hidden;
            width: 100%;
            position: relative;
        }

        /* Desktop and tablet (>= 768px): Permanent in-flow sidebar */
        @media (min-width: 768px) {
            .sidebar-container {
                position: relative !important;
                top: auto !important;
                bottom: auto !important;
                right: auto !important;
                transform: none !important;
                height: 100% !important;
                flex-shrink: 0 !important;
                display: flex !important;
                box-shadow: none !important;
                background-color: #ffffff !important;
            }
            .dark .sidebar-container {
                background-color: #151f32 !important;
            }
            .layout-wrapper > main {
                flex: 1 1 0% !important;
                min-width: 0 !important;
                height: 100% !important;
                overflow-y: auto !important;
            }
        }

        /* Phone (< 768px): Off-canvas sliding drawer */
        @media (max-width: 767px) {
            .sidebar-container {
                position: fixed !important;
                top: 0 !important;
                bottom: 0 !important;
                right: 0 !important;
                height: 100vh !important;
                width: 18rem !important; /* 288px */
                max-width: 85vw !important;
                z-index: 50 !important;
                box-shadow: -10px 0 35px -5px rgba(0, 0, 0, 0.3) !important;
                background-color: #ffffff !important;
            }
            .dark .sidebar-container {
                background-color: #151f32 !important;
            }
            .layout-wrapper > main {
                width: 100% !important;
                flex: 1 1 100% !important;
                min-width: 0 !important;
                height: 100% !important;
                overflow-y: auto !important;
            }
        }

        /* Smooth Custom Drawer Scrollbar */
        .custom-scrollbar {
            scrollbar-width: thin;
            scrollbar-color: rgba(100, 116, 139, 0.55) transparent;
        }
        .custom-scrollbar::-webkit-scrollbar {
            width: 8px;
            height: 8px;
        }
        .custom-scrollbar::-webkit-scrollbar-track {
            background: transparent;
        }
        .custom-scrollbar::-webkit-scrollbar-thumb {
            background: rgba(100, 116, 139, 0.5);
            border-radius: 9999px;
        }
        .custom-scrollbar::-webkit-scrollbar-thumb:hover {
            background: rgba(100, 116, 139, 0.8);
        }
        /* ────────────────────────────────────────────────────────────────────────── */


        /* Leaflet Map Custom Styling */
        .leaflet-popup-content-wrapper {
            background: #ffffff;
            color: #0f172a;
            border-radius: 16px;
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.2), 0 8px 10px -6px rgba(0, 0, 0, 0.1);
            font-family: var(--app-font-family);
            direction: rtl;
            text-align: right;
            border: 1px solid #e2e8f0;
            padding: 4px;
        }
        .dark .leaflet-popup-content-wrapper {
            background: #0f172a;
            color: #f1f5f9;
            border: 1px solid #334155;
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.5);
        }
        .leaflet-popup-tip {
            background: #ffffff;
        }
        .dark .leaflet-popup-tip {
            background: #0f172a;
        }
        .branch-pin {
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            border: 2.5px solid #ffffff;
            box-shadow: 0 4px 12px rgba(0,0,0,0.35);
            font-weight: bold;
            color: #ffffff;
            transition: transform 0.2s ease;
        }
        .branch-pin:hover {
            transform: scale(1.2);
        }

        
        /* Custom Scrollbar */
        ::-webkit-scrollbar { width: 6px; height: 6px; }
        ::-webkit-scrollbar-track { background: transparent; }
        ::-webkit-scrollbar-thumb { background: rgba(148, 163, 184, 0.3); border-radius: 4px; }
        ::-webkit-scrollbar-thumb:hover { background: rgba(148, 163, 184, 0.5); }

        /* Enterprise Utility Classes */
        .enterprise-card {
            background-color: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: var(--radius-main);
            box-shadow: var(--shadow-soft);
            transition: var(--transition);
        }
        .enterprise-card:hover {
            box-shadow: var(--shadow-hover);
        }

        .enterprise-card-sm {
            background-color: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: var(--radius-sm);
            box-shadow: var(--shadow-soft);
            transition: var(--transition);
        }

        .enterprise-btn-primary {
            background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            color: #ffffff;
            border-radius: var(--radius-sm);
            box-shadow: 0 4px 12px rgb(var(--primary-rgb) / 0.25);
            transition: var(--transition);
        }
        .enterprise-btn-primary:hover {
            box-shadow: 0 6px 18px rgb(var(--primary-rgb) / 0.35);
            transform: translateY(-1px);
        }

        .enterprise-badge {
            border-radius: var(--radius-sm);
            font-weight: 600;
            padding: 0.25rem 0.65rem;
            font-size: 0.75rem;
            display: inline-flex;
            align-items: center;
            gap: 0.375rem;
        }
    </style>

    <!-- Consolidated Print & Document Stylesheet -->
    <style>
        .luxury-card-front {
            background: linear-gradient(135deg, #09152e 0%, #0f2b5c 50%, #174276 100%) !important;
            border: 2px solid #d4af37 !important;
            box-shadow: 0 10px 25px -5px rgba(15, 43, 92, 0.4);
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }
        
        .luxury-card-back {
            background: linear-gradient(135deg, #f8fafc 0%, #f1f5f9 100%) !important;
            border: 1.5px solid #cbd5e1 !important;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }
        
        .gold-border { border-color: #d4af37; }
        .gold-text { color: #d4af37; }

        @media print {
            .no-print { display: none !important; }
            body { 
                -webkit-print-color-adjust: exact !important; 
                print-color-adjust: exact !important; 
            }
            /* a printed screen is its section alone, on as many pages as it needs: the shell is one screen high and clips */
            @page { size: A4; margin: 10mm; }
            @page wide { size: A4 landscape; margin: 10mm; }
            body:has(main > .print-wide:not([style*="display: none"])) { page: wide; }
            body > :not(.layout-wrapper):not(iframe), .sidebar-container { display: none !important; }
            body { background: #fff !important; }
            body, .layout-wrapper, .layout-wrapper > main { display: block !important; height: auto !important; overflow: visible !important; padding: 0 !important; }
            .layout-wrapper > main .overflow-hidden, .layout-wrapper > main .overflow-x-auto { overflow: visible !important; }
            tr, .print-keep { break-inside: avoid; }
            .print-tight th, .print-tight td { padding: 3px 6px !important; }
            .print-tight td:nth-child(2) { min-width: 52mm; }
            /* the tables and boxes of a printed screen take the colours of the documents */
            .print-house :not(th, .house-sheet, .house-sheet *) { background: transparent !important; color: #0f172a !important; border-color: #bae6fd !important; border-radius: 0 !important; box-shadow: none !important; }
            .print-house :is(h3, h4):not(.house-sheet *) { color: #075985 !important; }
            .print-house table:not(.house-sheet *) { border-collapse: collapse !important; }
            .print-house th { background: #0284c7 !important; color: #fff !important; border: 0.8px solid #0284c7 !important; text-align: center !important; }
            .print-house td:not(.house-sheet *) { border: 0.8px solid #bae6fd !important; padding: 3px 5px !important; }
            .print-house tbody tr:nth-of-type(even):not(.house-sheet *) > td { background: #f0f9ff !important; }
            .print-house .print-keep { border-top: 2px solid #0284c7 !important; }
            .print-house .print-icon { display: none !important; }
            /* stray blank lines between the sections take no room above the letterhead */
            .layout-wrapper > main { line-height: 0; }
            .layout-wrapper > main > * { line-height: 1.5; }
        }
    </style>
    @include('documents._scoped_css')
    @include('partials.appearance')
    {{-- Light or dark is each user's own choice, kept in this browser; colours, font and text size are the system's. --}}
    <script>
        (function () {
            try {
                var mode = localStorage.getItem('institute_theme_mode') || 'light';
                var dark = mode === 'dark' || (mode === 'auto' && window.matchMedia('(prefers-color-scheme: dark)').matches);
                document.documentElement.classList.toggle('dark', dark);
                // the colours, font and size each browser used to keep for itself
                ['institute_font', 'institute_theme_color', 'institute_ui_density'].forEach(function (key) { localStorage.removeItem(key); });
            } catch (e) { /* private mode: light */ }
        })();
    </script>
</head>
