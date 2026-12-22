{{-- 003 UI: inline error/notice banner for one screen of public/js/academic-structure.js (ac.err[screen], ac.notice[screen]). Usage: @include('dashboard.partials.academic_notice', ['screen' => 'years']) --}}
<div data-ac-notice="{{ $screen }}" aria-live="polite" class="space-y-2">
    <div x-show="ac.err['{{ $screen }}']" x-cloak role="alert"
         class="px-4 py-3 rounded-lg text-xs font-medium border bg-rose-50 border-rose-200 text-rose-800 dark:bg-rose-950/40 dark:border-rose-800 dark:text-rose-200"
         x-text="ac.err['{{ $screen }}']"></div>
    <div x-show="!ac.err['{{ $screen }}'] && ac.notice['{{ $screen }}']" x-cloak
         class="px-4 py-3 rounded-lg text-xs font-medium border bg-emerald-50 border-emerald-200 text-emerald-800 dark:bg-emerald-950/40 dark:border-emerald-800 dark:text-emerald-200"
         x-text="ac.notice['{{ $screen }}']"></div>
</div>
