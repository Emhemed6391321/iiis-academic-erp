{{-- Client request 2026-11-10: the service pages (mark sheets, results...) open inside the dashboard, next to the system sidebar.
     The page itself stays a normal address; public/js/nav-tools.js puts it in this frame and keeps the title in step. --}}
<div x-show="currentSection === 'service_frame'" x-cloak data-service-frame-section class="space-y-3">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 class="text-lg font-black" :class="darkMode ? 'text-slate-100' : 'text-[#14268d]'" x-text="$store.frame ? $store.frame.title : ''"></h2>
        <a :href="$store.frame ? $store.frame.url : '/'" target="_blank" rel="noopener" class="text-xs font-bold text-[#2b78a5] hover:underline">فتح في نافذة مستقلة</a>
    </div>
    <iframe data-service-frame title="خدمة قسم الدراسة والامتحانات"
            :src="$store.frame && $store.frame.url ? $store.frame.url : 'about:blank'"
            class="w-full rounded-2xl border" :class="darkMode ? 'border-slate-800 bg-slate-900' : 'border-[#e8ebf2] bg-[#f6f7fb]'"
            style="height: calc(100vh - 190px); min-height: 520px;"></iframe>
</div>
