{{-- Client request 2026-11-10: the service pages (mark sheets, results...) open inside the dashboard, next to the system sidebar.
     The page itself stays a normal address; public/js/nav-tools.js puts it in this frame and keeps the title in step. --}}
<div x-show="currentSection === 'service_frame'" x-cloak data-service-frame-section>
    {{-- 2.25.0: the page inside the frame shows its own title on the double rule, so the title here is for screen readers only --}}
    <div class="flex items-center justify-between gap-3 mb-2">
        <h2 class="sr-only" x-text="$store.frame ? $store.frame.title : ''"></h2>
        <a :href="$store.frame ? $store.frame.url : '/'" target="_blank" rel="noopener" class="ms-auto text-xs font-medium hover:underline" :class="darkMode ? 'text-sky-300' : 'text-primary-dark'">فتح في تبويب جديد</a>
    </div>
    <iframe data-service-frame title="خدمة قسم الدراسة والامتحانات" allowfullscreen
            x-effect="if ($store.frame && $store.frame.url !== $store.frame.shown) { $el.src = $store.frame.url || 'about:blank' }"
            class="w-full" :class="darkMode ? 'rounded-xl p-4 bg-[#f5f7fa]' : ''" style="height: calc(100vh - 150px); min-height: 520px; border: 0;"></iframe>
    {{-- the service pages are light only: in dark mode they sit on a light sheet so their text stays readable --}}
</div>
