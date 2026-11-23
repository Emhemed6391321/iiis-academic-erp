{{-- "Back to the list" for a detail page (a sheet, a student's marks, a student's result). Goes back in the browser history when the
     user came from that list (so the list keeps its scroll and filters); otherwise opens the list, which restores its saved filters.
     @include('partials.back-link', ['href' => '/marks/sheets', 'label' => 'العودة إلى كشوف الرصد']) --}}
<a href="{{ $href }}" class="back-link" data-back-to="{{ $href }}">&#8594; {{ $label }}</a>
@once
<style>
    .back-link { display: inline-flex; align-items: center; gap: 4px; color: #0369a1; font-weight: 700; font-size: 13.5px; text-decoration: none; padding: 4px 10px; border: 1px solid #bae6fd; border-radius: 999px; background: #f0f9ff; }
    .back-link:hover { background: #e0f2fe; }
    @media print { .back-link { display: none; } }
</style>
<script>
    document.addEventListener('click', function (e) {
        var a = e.target.closest ? e.target.closest('a.back-link[data-back-to]') : null;
        if (!a || e.ctrlKey || e.metaKey || e.shiftKey) { return; }
        try {
            var ref = document.referrer ? new URL(document.referrer) : null;
            if (ref && ref.origin === location.origin && ref.pathname === a.getAttribute('data-back-to') && history.length > 1) {
                e.preventDefault(); history.back();
            }
        } catch (err) { /* plain link */ }
    });
</script>
@endonce
