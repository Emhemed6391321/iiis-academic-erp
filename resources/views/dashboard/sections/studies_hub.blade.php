{{-- Client decision 2026-11-10: every studies-and-exams service is reached from ONE sidebar button that opens this page.
     The service groups are still declared in partials/sidebar.blade.php (each release adds its own, marked data-*-sidebar-group);
     the script below moves them here before the page is drawn, so a release never has to edit this file. --}}
<div x-show="currentSection === 'studies_hub'" x-cloak data-studies-hub class="space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 class="text-xl font-black text-slate-900 dark:text-white">قسم الدراسة والامتحانات</h2>
            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">اختر الخدمة المطلوبة. تظهر لك الخدمات التي تملك صلاحيتها فقط.</p>
        </div>
        <button type="button" data-studies-guide-open @click="currentSection = 'studies_guide'" class="px-4 py-2 rounded-xl text-xs font-black text-white bg-gradient-to-r from-[#0ea5e9] to-[#0369a1]">دليل القسم الكامل</button>
    </div>
    {{-- A holder of «دخول قسم الدراسة والامتحانات» (TestGate::mayEnter) who has not typed the password yet sees where to type it. --}}
    @if(\App\Support\Modules\TestGate::mayEnter() && ! \App\Support\Modules\TestGate::unlocked())
    <div data-studies-hub-locked class="flex flex-wrap items-center justify-between gap-3 p-4 rounded-2xl border border-amber-300 bg-amber-50 text-amber-900 dark:bg-amber-950/30 dark:border-amber-800 dark:text-amber-200">
        <span class="text-xs font-bold">خدمات القسم مقفلة بكلمة سر. أدخلها لعرض ما لك صلاحيته.</span>
        <a href="{{ route('test-gate.show') }}" class="px-4 py-2 rounded-xl text-xs font-black text-white bg-gradient-to-r from-[#2b78a5] to-[#14268d]">إدخال كلمة السر</a>
    </div>
    @endif
    <div data-studies-hub-body></div>
</div>
<style>
    [data-studies-hub-body] { display: grid; grid-template-columns: repeat(auto-fill, minmax(270px, 1fr)); gap: 16px; align-items: start; }
    [data-studies-hub-body] > div { border: 1px solid #e2e8f0; border-radius: 18px; padding: 14px; background: #ffffff; }
    .dark [data-studies-hub-body] > div { border-color: #1e293b; background: #0f172a; }
    [data-studies-hub-body] > div > div:first-child { display: block !important; font-size: 13px; color: #2b78a5; padding-inline: 4px; }
    [data-studies-hub-body] span.truncate { display: inline !important; }
    [data-studies-hub-body] button, [data-studies-hub-body] a { justify-content: flex-start !important; padding-inline: 12px !important; }
</style>
<script>
    (function () {
        var body = document.querySelector('[data-studies-hub-body]');
        var groups = Array.prototype.filter.call(document.querySelectorAll('aside div'), function (el) {
            return Array.prototype.some.call(el.attributes, function (a) { return /^data-[a-z]+-sidebar-group$/.test(a.name); });
        });
        groups.forEach(function (el) { body.appendChild(el); });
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
