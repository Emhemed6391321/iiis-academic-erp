{{-- Client decision 2026-11-10: every studies-and-exams service is reached from ONE sidebar button that opens this page.
     The service groups are still declared in partials/sidebar.blade.php (each release adds its own, marked data-*-sidebar-group);
     the script below moves them here before the page is drawn, so a release never has to edit this file. --}}
<div x-show="currentSection === 'studies_hub'" x-cloak data-studies-hub class="space-y-6">
    {{-- Page Hero Header --}}
    <div class="relative overflow-hidden rounded-[22px] border p-5 md:p-6 transition-all"
         :class="darkMode ? 'bg-slate-900/90 border-slate-800 shadow-[0_14px_30px_rgba(0,0,0,0.28)]' : 'bg-white border-[#e8ebf2] shadow-[0_12px_28px_rgba(15,23,42,0.05)]'">
        <div class="pointer-events-none absolute -top-20 -left-20 h-56 w-56 rounded-full bg-gradient-to-br from-[#2b78a5]/15 to-transparent blur-3xl"></div>
        <div class="pointer-events-none absolute -bottom-20 -right-20 h-56 w-56 rounded-full bg-gradient-to-tl from-[#14268d]/10 to-transparent blur-3xl"></div>

        <div class="relative z-10 flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
            <div class="flex items-start gap-3.5">
                <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-gradient-to-br from-[#2b78a5] to-[#14268d] text-white shadow-md shadow-blue-900/20">
                    <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253" />
                    </svg>
                </div>
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="inline-flex items-center rounded-md border px-2 py-0.5 text-[10px] font-black"
                              :class="darkMode ? 'border-sky-800/70 bg-sky-950/60 text-sky-300' : 'border-sky-200 bg-sky-50 text-[#14268d]'">
                            بوابة الخدمات الأكاديمية
                        </span>
                    </div>
                    <h2 class="mt-1 text-xl md:text-2xl font-black tracking-tight text-slate-900 dark:text-white">قسم الدراسة والامتحانات</h2>
                    <p class="mt-1 text-xs md:text-[13px] font-medium text-slate-500 dark:text-slate-400">
                        اختر الخدمة المطلوبة وفق تسلسل العمل الدراسي. تظهر لك الخدمات التي تملك صلاحيتها فقط.
                    </p>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2 self-start md:self-center">
                <button type="button" data-studies-guide-open @click="currentSection = 'studies_guide'"
                        class="inline-flex items-center gap-2 rounded-xl bg-gradient-to-r from-[#2b78a5] to-[#14268d] px-4 py-2.5 text-xs font-black text-white shadow-md shadow-blue-900/20 transition-all hover:opacity-95 hover:-translate-y-0.5">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253" />
                    </svg>
                    <span>دليل القسم الكامل</span>
                </button>
            </div>
        </div>

        {{-- Academic workflow summary strip --}}
        <div class="sh-flow relative z-10 mt-4 flex flex-wrap items-center gap-1.5 border-t pt-4"
             :class="darkMode ? 'border-slate-800/80' : 'border-slate-100'">
            <span class="sh-step"><span>01</span> الإعداد والقواعد</span>
            <span class="sh-arrow" aria-hidden="true">←</span>
            <span class="sh-step"><span>02</span> الرصد والاعتماد</span>
            <span class="sh-arrow" aria-hidden="true">←</span>
            <span class="sh-step"><span>03</span> النتائج والترفيع</span>
            <span class="sh-arrow" aria-hidden="true">←</span>
            <span class="sh-step sh-step--accent"><span>04</span> الوثائق الرسمية</span>
            <span class="sh-arrow" aria-hidden="true">←</span>
            <span class="sh-step"><span>05</span> التقارير والإحصائيات</span>
        </div>
    </div>

    {{-- A holder of «دخول قسم الدراسة والامتحانات» (TestGate::mayEnter) who has not typed the password yet sees where to type it. --}}
    @if(\App\Support\Modules\TestGate::mayEnter() && ! \App\Support\Modules\TestGate::unlocked())
    <div data-studies-hub-locked class="flex flex-wrap items-center justify-between gap-3 p-4 rounded-2xl border border-amber-300 bg-amber-50 text-amber-900 dark:bg-amber-950/30 dark:border-amber-800 dark:text-amber-200">
        <span class="text-xs font-bold">خدمات القسم مقفلة بكلمة سر. أدخلها لعرض ما لك صلاحيته.</span>
        <a href="{{ route('test-gate.show') }}" class="px-4 py-2 rounded-xl text-xs font-black text-white bg-gradient-to-r from-[#2b78a5] to-[#14268d]">إدخال كلمة السر</a>
    </div>
    @endif

    <div data-studies-hub-body class="space-y-6"></div>
</div>
<style>
    [data-studies-hub] .sh-step {
        display: inline-flex; align-items: center; gap: 6px;
        padding: 4px 10px; border-radius: 999px; font-size: 11px; font-weight: 800;
        background: #f1f5f9; color: #334155; border: 1px solid #e2e8f0;
    }
    [data-studies-hub] .sh-step > span {
        display: inline-flex; align-items: center; justify-content: center;
        min-width: 20px; height: 18px; padding: 0 4px; border-radius: 999px;
        background: rgba(43, 120, 165, .14); color: #14268d; font-size: 10px; font-weight: 900;
    }
    [data-studies-hub] .sh-step--accent {
        background: rgba(43, 120, 165, .10); color: #14268d; border-color: rgba(43, 120, 165, .30);
    }
    .dark [data-studies-hub] .sh-step { background: #1e293b; color: #cbd5e1; border-color: #334155; }
    .dark [data-studies-hub] .sh-step > span { background: rgba(124, 192, 230, .18); color: #7cc0e6; }
    .dark [data-studies-hub] .sh-step--accent { background: rgba(43, 120, 165, .22); color: #bae6fd; border-color: rgba(124, 192, 230, .35); }
    [data-studies-hub] .sh-arrow { color: #94a3b8; font-size: 12px; font-weight: 800; }

    [data-studies-hub-body] .sh-section-label {
        display: flex; align-items: center; gap: 8px;
        margin-bottom: 12px; padding-inline: 2px;
        font-size: 12px; font-weight: 900; color: #475569;
    }
    .dark [data-studies-hub-body] .sh-section-label { color: #94a3b8; }
    [data-studies-hub-body] .sh-section-dot {
        width: 8px; height: 8px; border-radius: 999px;
        background: linear-gradient(135deg, #2b78a5, #14268d); flex-shrink: 0;
    }

    [data-studies-hub-body] .sh-grid-primary {
        display: grid; grid-template-columns: repeat(auto-fit, minmax(290px, 1fr)); gap: 16px; align-items: stretch;
    }
    [data-studies-hub-body] .sh-grid-compact {
        display: grid; grid-template-columns: repeat(auto-fit, minmax(255px, 1fr)); gap: 16px; align-items: stretch;
    }

    [data-studies-hub-body] .sh-card {
        display: flex; flex-direction: column;
        border: 1px solid #e2e8f0; border-radius: 20px; padding: 16px;
        background: #ffffff;
        box-shadow: 0 10px 24px rgba(15, 23, 42, .04);
        transition: border-color .2s ease, box-shadow .2s ease, transform .2s ease;
    }
    [data-studies-hub-body] .sh-card:hover {
        border-color: rgba(43, 120, 165, .45);
        box-shadow: 0 14px 30px rgba(20, 38, 141, .08);
    }
    .dark [data-studies-hub-body] .sh-card {
        border-color: #1e293b; background: #0f172a;
        box-shadow: 0 10px 24px rgba(0, 0, 0, .25);
    }
    .dark [data-studies-hub-body] .sh-card:hover { border-color: rgba(124, 192, 230, .4); }

    [data-studies-hub-body] .sh-card--featured {
        border-color: rgba(43, 120, 165, .38);
        background: linear-gradient(180deg, rgba(43, 120, 165, .05) 0%, #ffffff 48%);
        border-top: 3px solid #2b78a5;
    }
    .dark [data-studies-hub-body] .sh-card--featured {
        border-color: rgba(124, 192, 230, .32);
        background: linear-gradient(180deg, rgba(43, 120, 165, .14) 0%, #0f172a 55%);
        border-top: 3px solid #38bdf8;
    }

    /* Keep original sidebar group heading visible even when sidebar is collapsed */
    [data-studies-hub-body] .sh-card > div:first-child {
        display: flex !important; align-items: center; justify-content: space-between; gap: 8px;
        position: relative; padding-inline-start: 12px; padding-inline-end: 2px;
        margin-bottom: 6px !important; font-size: 13.5px !important; font-weight: 900;
        color: #14268d; letter-spacing: 0;
    }
    [data-studies-hub-body] .sh-card > div:first-child::before {
        content: ''; position: absolute; inset-inline-start: 0; top: 2px; bottom: 2px;
        width: 3.5px; border-radius: 4px;
        background: linear-gradient(180deg, #2b78a5, #14268d);
    }
    .dark [data-studies-hub-body] .sh-card > div:first-child { color: #93c5fd; }

    [data-studies-hub-body] .sh-card-meta {
        display: inline-flex; align-items: center; gap: 6px; flex-shrink: 0;
    }
    [data-studies-hub-body] .sh-step-pill {
        font-size: 10px; font-weight: 900; padding: 2px 7px; border-radius: 999px;
        background: rgba(43, 120, 165, .12); color: #14268d;
    }
    .dark [data-studies-hub-body] .sh-step-pill { background: rgba(124, 192, 230, .18); color: #bae6fd; }
    [data-studies-hub-body] .sh-count-pill {
        font-size: 10px; font-weight: 800; padding: 2px 7px; border-radius: 999px;
        background: #f1f5f9; color: #64748b;
    }
    .dark [data-studies-hub-body] .sh-count-pill { background: #1e293b; color: #94a3b8; }

    [data-studies-hub-body] .sh-card-desc {
        font-size: 11.5px; line-height: 1.65; color: #64748b;
        margin: 0 0 12px; padding-bottom: 10px; border-bottom: 1px dashed rgba(148, 163, 184, .32);
    }
    .dark [data-studies-hub-body] .sh-card-desc { color: #94a3b8; border-bottom-color: rgba(148, 163, 184, .18); }

    [data-studies-hub-body] .sh-card > .space-y-1 {
        display: flex; flex-direction: column; gap: 6px; margin-top: 0;
    }
    [data-studies-hub-body] .sh-card > .space-y-1 > * { margin-top: 0 !important; }
    [data-studies-hub-body] .sh-grid-compact .sh-card > .space-y-1 { margin-top: auto; }
    [data-studies-hub-body] span.truncate { display: inline !important; }
    [data-studies-hub-body] button, [data-studies-hub-body] a {
        justify-content: flex-start !important; padding-inline: 12px !important; padding-block: 8px !important;
        border: 1px solid transparent;
    }
    [data-studies-hub-body] button:hover, [data-studies-hub-body] a:hover {
        border-color: rgba(43, 120, 165, .22);
    }
    [data-studies-hub-body] .sh-card--featured button {
        background: linear-gradient(135deg, #2b78a5, #14268d); color: #ffffff !important;
        box-shadow: 0 8px 18px rgba(20, 38, 141, .18);
    }
    [data-studies-hub-body] .sh-card--featured button:hover {
        opacity: .96; border-color: transparent;
    }
    [data-studies-hub-body] .sh-card--featured button > svg {
        color: #ffffff !important; background: rgba(255, 255, 255, .18) !important;
    }
</style>
<script>
    (function () {
        var body = document.querySelector('[data-studies-hub-body]');
        var groups = Array.prototype.filter.call(document.querySelectorAll('aside div'), function (el) {
            return Array.prototype.some.call(el.attributes, function (a) { return /^data-[a-z]+-sidebar-group$/.test(a.name); });
        });

        var meta = {
            'academic-structure-rules': { bucket: 'primary', order: 1, step: '01', desc: 'تهيئة الأعوام الدراسية، فترات التقييم، المقررات، وحزم القواعد والقيود السنوية.' },
            'marks-entry':              { bucket: 'primary', order: 2, step: '02', desc: 'أرقام الجلوس والأرقام السرية، فتح كشوف الرصد، الاعتماد، وطلبات فك الاعتماد.' },
            'results-rollover':         { bucket: 'primary', order: 3, step: '03', desc: 'احتساب النتائج، الدور الثاني، الإعلان والاعتماد المركزي، التظلمات، والترفيع.' },
            'official-documents':       { bucket: 'compact', order: 4, step: '04', featured: true, desc: 'إصدار الوثائق الفردية والجماعية، بطاقة الفصل الأول وبطاقة الفترة الأولى والثانية، الكشوف التشغيلية، الأرشيف، والقوالب.' },
            'reports':                  { bucket: 'compact', order: 5, step: '05', desc: 'النظرة العامة، نسب النجاح، كشوف الناجحين والراسبين، والتقارير الدورية.' },
            'curriculum':               { bucket: 'compact', order: 6, step: '',   desc: 'إدارة المناهج والمقررات الدراسية والمراحل والشُعب والأقسام العلمية.' },
            'historical-import':        { bucket: 'compact', order: 7, step: '',   desc: 'استيراد ومراجعة السجلات والدرجات التاريخية للأعوام الدراسية السابقة.' }
        };

        function groupKey(el) {
            for (var i = 0; i < el.attributes.length; i++) {
                if (/^data-[a-z]+-sidebar-group$/.test(el.attributes[i].name)) {
                    return el.attributes[i].value || '';
                }
            }
            return '';
        }

        function countLabel(n) {
            if (n === 1) return 'خدمة واحدة';
            if (n === 2) return 'خدمتان';
            if (n >= 3 && n <= 10) return n + ' خدمات';
            return n + ' خدمة';
        }

        var primary = [];
        var compact = [];

        groups.forEach(function (el, idx) {
            var key = groupKey(el);
            var cfg = meta[key] || null;
            var itemsCount = el.querySelectorAll('button, a').length;
            var bucket = cfg ? cfg.bucket : (itemsCount >= 3 ? 'primary' : 'compact');
            var order = cfg ? cfg.order : (100 + idx);

            el.classList.add('sh-card');
            if (cfg && cfg.featured) { el.classList.add('sh-card--featured'); }

            var heading = el.firstElementChild;
            if (heading) {
                var badges = document.createElement('span');
                badges.className = 'sh-card-meta';
                if (cfg && cfg.step) {
                    var stepEl = document.createElement('span');
                    stepEl.className = 'sh-step-pill';
                    stepEl.textContent = cfg.step;
                    badges.appendChild(stepEl);
                }
                if (itemsCount > 0) {
                    var countEl = document.createElement('span');
                    countEl.className = 'sh-count-pill';
                    countEl.textContent = countLabel(itemsCount);
                    badges.appendChild(countEl);
                }
                heading.appendChild(badges);

                if (cfg && cfg.desc) {
                    var descEl = document.createElement('p');
                    descEl.className = 'sh-card-desc';
                    descEl.textContent = cfg.desc;
                    heading.insertAdjacentElement('afterend', descEl);
                }
            }

            (bucket === 'primary' ? primary : compact).push({ el: el, order: order });
        });

        primary.sort(function (a, b) { return a.order - b.order; });
        compact.sort(function (a, b) { return a.order - b.order; });

        function renderSection(title, gridClass, list) {
            if (!list.length) return;
            var wrap = document.createElement('section');
            wrap.className = 'sh-section';
            var label = document.createElement('div');
            label.className = 'sh-section-label';
            var dot = document.createElement('span');
            dot.className = 'sh-section-dot';
            var text = document.createElement('span');
            text.textContent = title;
            label.appendChild(dot);
            label.appendChild(text);
            wrap.appendChild(label);

            var grid = document.createElement('div');
            grid.className = gridClass;
            list.forEach(function (item) { grid.appendChild(item.el); });
            wrap.appendChild(grid);
            body.appendChild(wrap);
        }

        renderSection('العمليات الأساسية لمسار العام الدراسي', 'sh-grid-primary', primary);
        renderSection('الوثائق الرسمية والتقارير والخدمات المساندة', 'sh-grid-compact', compact);

        // The department button shows when the user has a service, or holds the department permission and still has to type the password.
        var mayEnter = @json(\App\Support\Modules\TestGate::mayEnter());
        if (groups.length === 0 && !mayEnter) { return; }
        var nav = document.querySelector('[data-studies-hub-nav]');
        if (nav) { nav.style.display = ''; }
        if (groups.length === 0) { return; }
        // The old «قريباً» buttons of the department go too; a group left with no button goes with them.
        Array.prototype.forEach.call(document.querySelectorAll('[data-studies-legacy-nav]'), function (legacy) {
            var group = legacy.parentElement && legacy.parentElement.parentElement;
            legacy.remove();
            if (group && group.closest('aside') && !group.querySelector('button')) { group.remove(); }
        });

        // Coming back from one of the service pages lands on this page, not on the general dashboard.
        var from = '';
        try { from = new URL(document.referrer).pathname; } catch (e) {}
        var cameFromService = /^\/(marks|results|rounds|releases|appeals|enrollment-changes|enrollment-status|rollover)(\/|$)/.test(from);
        // The dashboard reads its starting page from the address, so the return is a plain redirect.
        if (cameFromService && location.search.indexOf('section=') === -1) {
            location.replace('/?section=studies_hub');
        }
    })();
</script>
