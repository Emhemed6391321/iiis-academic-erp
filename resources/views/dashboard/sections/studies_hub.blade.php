{{-- Client decision 2026-11-10: every studies-and-exams service is reached from ONE sidebar button that opens this page.
     The service groups are still declared in partials/sidebar.blade.php (each release adds its own, marked data-*-sidebar-group);
     the script below moves them here before the page is drawn, so a release never has to edit this file. --}}
<div x-show="currentSection === 'studies_hub'" x-cloak data-studies-hub class="se space-y-6">
    <header class="se-head">
        <div>
            <h2>قسم الدراسة والامتحانات</h2>
            <p>الخدمات مرتّبة بتسلسل العام الدراسي. تظهر لك الخدمات التي لك صلاحيتها فقط</p>
        </div>
        <div class="se-head-actions">
            <button type="button" data-studies-guide-open @click="currentSection = 'studies_guide'" class="se-btn">دليل القسم</button>
        </div>
    </header>

    {{-- A holder of «دخول قسم الدراسة والامتحانات» (TestGate::mayEnter) who has not typed the password yet sees where to type it. --}}
    @if(\App\Support\Modules\TestGate::mayEnter() && ! \App\Support\Modules\TestGate::unlocked())
    <div data-studies-hub-locked class="se-note se-note--warn flex flex-wrap items-center justify-between gap-3">
        <span>خدمات القسم مقفلة بكلمة سر. أدخلها لعرض ما لك صلاحيته.</span>
        <a href="{{ route('test-gate.show') }}" class="se-btn se-btn--primary se-btn--sm">إدخال كلمة السر</a>
    </div>
    @endif

    <div data-studies-hub-body class="space-y-6"></div>
</div>
<style>
    /* The page reads like the index of a register: one numbered line per stage of the year, its services beside it. */
    [data-studies-hub-body] .sh-label { margin: 0 0 8px; font-size: 13px; font-weight: 500; color: var(--se-ink2); }
    [data-studies-hub-body] .sh-group { display: grid; grid-template-columns: minmax(220px, 300px) 1fr; gap: 12px 32px; padding: 20px 24px; }
    [data-studies-hub-body] .sh-group + .sh-group { border-top: 1px solid var(--se-line); }
    /* the heading comes from the sidebar, where it hides when the sidebar is folded: here it always shows */
    [data-studies-hub-body] .sh-head { display: grid !important; grid-template-columns: 36px 1fr; column-gap: 8px; align-content: start; margin: 0; padding: 0; letter-spacing: 0; text-transform: none; }
    [data-studies-hub-body] .sh-num { grid-row: 1 / span 2; font-size: 20px; font-weight: 500; line-height: 1.2; color: var(--se-ink3); font-variant-numeric: tabular-nums; }
    [data-studies-hub-body] .sh-head > span:not(.sh-num) { font-size: 16px; font-weight: 600; line-height: 1.5; color: var(--se-ink); }
    [data-studies-hub-body] .sh-desc { grid-column: 2; margin: 4px 0 0; font-size: 13px; font-weight: 400; line-height: 1.7; color: var(--se-ink2); }
    [data-studies-hub-body] .sh-group > .space-y-1 { display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 2px 8px; align-content: start; }
    [data-studies-hub-body] .sh-group > .space-y-1 > * { margin-top: 0 !important; }
    [data-studies-hub-body] .sh-group a, [data-studies-hub-body] .sh-group button {
        justify-content: flex-start !important; gap: 8px; min-height: 36px; padding: 0 8px !important; border-radius: 8px;
        background: none; box-shadow: none; font-size: 14px; font-weight: 400; color: var(--se-ink); transition: background-color .15s ease;
    }
    [data-studies-hub-body] .sh-group a:hover, [data-studies-hub-body] .sh-group button:hover { background: var(--se-raised); }
    [data-studies-hub-body] .sh-group a:focus-visible, [data-studies-hub-body] .sh-group button:focus-visible { outline: 2px solid var(--se-accent); outline-offset: -2px; }
    [data-studies-hub-body] .sh-group a > *, [data-studies-hub-body] .sh-group button > * { margin: 0 !important; }
    [data-studies-hub-body] .sh-group svg { width: 18px !important; height: 18px !important; color: var(--se-ink3); }
    [data-studies-hub-body] .sh-group svg path { stroke-width: 1.5; }
    [data-studies-hub-body] span.truncate { display: inline !important; }
    @media (max-width: 900px) { [data-studies-hub-body] .sh-group { grid-template-columns: 1fr; padding: 16px; } }
</style>
<script>
    (function () {
        var body = document.querySelector('[data-studies-hub-body]');
        var groups = Array.prototype.filter.call(document.querySelectorAll('aside div'), function (el) {
            return Array.prototype.some.call(el.attributes, function (a) { return /^data-[a-z]+-sidebar-group$/.test(a.name); });
        });

        // step: the stage of the academic year the group belongs to; a group with no step is a supporting service
        var meta = {
            'academic-structure-rules': { order: 1, step: '01', desc: 'الأعوام وفترات التقييم والمقررات وقواعد كل عام' },
            'marks-entry':              { order: 2, step: '02', desc: 'أرقام الجلوس والأرقام السرية، كشوف الرصد واعتمادها، وطلبات فك الاعتماد' },
            'results-rollover':         { order: 3, step: '03', desc: 'احتساب النتائج والدور الثاني، إعلانها واعتمادها، التظلمات، والترفيع' },
            'official-documents':       { order: 4, step: '04', desc: 'وثائق الطلبة، بطاقة الفصل الأول وبطاقة الفترة الأولى والثانية، الكشوف والقوائم المطبوعة، والأرشيف' },
            'reports':                  { order: 5, step: '05', desc: 'نسب النجاح، قوائم الناجحين والراسبين، متابعة الرصد، والتقرير الدوري' },
            'curriculum':               { order: 6, step: '',   desc: 'المناهج والمقررات والمراحل والشُعب' },
            'historical-import':        { order: 7, step: '',   desc: 'استيراد سجلات ودرجات الأعوام السابقة ومراجعتها' }
        };

        function groupKey(el) {
            for (var i = 0; i < el.attributes.length; i++) {
                if (/^data-[a-z]+-sidebar-group$/.test(el.attributes[i].name)) {
                    return el.attributes[i].value || '';
                }
            }
            return '';
        }

        var staged = [];
        var support = [];

        groups.forEach(function (el, idx) {
            var cfg = meta[groupKey(el)] || { order: 100 + idx, step: '', desc: '' };
            el.classList.add('sh-group');

            var heading = el.firstElementChild;
            if (heading) {
                heading.className = 'sh-head';
                var num = document.createElement('span');
                num.className = 'sh-num';
                num.textContent = cfg.step;
                heading.insertBefore(num, heading.firstChild);
                if (cfg.desc) {
                    var desc = document.createElement('p');
                    desc.className = 'sh-desc';
                    desc.textContent = cfg.desc;
                    heading.appendChild(desc);
                }
            }

            (cfg.step ? staged : support).push({ el: el, order: cfg.order });
        });

        function renderList(title, list) {
            if (!list.length) return;
            list.sort(function (a, b) { return a.order - b.order; });
            var wrap = document.createElement('section');
            if (title) {
                var label = document.createElement('h3');
                label.className = 'sh-label';
                label.textContent = title;
                wrap.appendChild(label);
            }
            var panel = document.createElement('div');
            panel.className = 'se-panel';
            list.forEach(function (item) { panel.appendChild(item.el); });
            wrap.appendChild(panel);
            body.appendChild(wrap);
        }

        renderList('', staged);
        renderList('خدمات مساندة', support);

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
