{{-- Shared look of the studies-and-exams service pages (client request 2026-11-10): the system's colours and font, a modern
     card/table style, and an "inside the dashboard" mode when the page is shown in the dashboard frame. Included last in <head>,
     so it refines each page's own styles; plain selectors keep a page's specific classes (cell states, badges) in charge. --}}
@include('partials.appearance')
@include('partials.page-state')
<style data-service-page>
    /* 2.25.0: a register look. One colour (navy) for the main action, thin lines instead of shadows, the title on a double rule
       like the head of an official form. */
    body { font-family: var(--app-font-family); background: #f5f7fa; color: #111827; }
    .page { max-width: 1280px; padding: 24px; }
    .bar { background: none; border: 0; border-bottom: 3px double #c9d1dc; border-radius: 0; padding: 0 0 12px; margin-bottom: 16px; box-shadow: none; }
    h1 { font-size: 22px; font-weight: 600; color: #111827; }
    h2 { font-weight: 600; color: #111827; }
    .card { border: 1px solid #e3e8ef; border-radius: 12px; padding: 16px; box-shadow: none; }
    .filters label { color: #4b5565; font-weight: 500; }
    select, input[type=text], input[type=number], input[type=date], input[type=search], textarea {
        border: 1px solid #cbd5e1; border-radius: 8px; padding: 7px 10px; transition: border-color .15s ease, box-shadow .15s ease;
    }
    select:focus, input:focus, textarea:focus { outline: none; border-color: var(--primary-dark); box-shadow: 0 0 0 3px rgb(var(--primary-dark-rgb) / .14); }
    button.btn { border: 1px solid var(--primary-dark); border-radius: 8px; padding: 8px 16px; font-weight: 600; background: var(--primary-dark); box-shadow: none;
        transition: background-color .15s ease, border-color .15s ease; }
    button.btn:not(:disabled):hover { background: var(--primary-hover); border-color: var(--primary-hover); }
    button.btn:focus-visible, a:focus-visible { outline: 2px solid var(--primary-dark); outline-offset: 2px; }
    button.btn.sec { background: #fff; color: #111827; border: 1px solid #cbd5e1; }
    button.btn.sec:not(:disabled):hover { background: #f1f4f8; border-color: #cbd5e1; }
    button.btn.alt:not(:disabled):hover, button.btn.secondary:not(:disabled):hover { background: #f1f4f8; }
    .msg { border-radius: 8px; }
    a.link, a.small { color: var(--primary-dark); font-weight: 500; text-decoration: none; }
    a.link:hover, a.small:hover { text-decoration: underline; }
    .wrap { border-radius: 10px; }
    table { border-collapse: separate; border-spacing: 0; border: 1px solid #e3e8ef; border-radius: 10px; overflow: hidden; }
    th { background: #f1f4f8; color: #4b5565; font-weight: 600; }
    th, td { border: 0; border-bottom: 1px solid #e9edf3; padding: 9px 10px; }
    td { font-variant-numeric: tabular-nums; }
    :where(tbody tr:hover) > td { background: #f5f7fa; }
    body { zoom: var(--ui-scale, 1); }
    @media print { body { zoom: 1; } }
    html.in-frame body { background: transparent; }
    html.in-frame .page { max-width: none; padding: 4px 2px; }
    html.in-frame .bar a[href="/"] { display: none; }
</style>
<script>
    (function () {
        var framed = window.self !== window.top;
        if (!framed) {
            // a service page always sits beside the system sidebar: opened on its own (link, new tab, reload) it moves into the dashboard
            document.documentElement.style.visibility = 'hidden';
            location.replace('/?section=service_frame&open=' + encodeURIComponent(location.pathname + location.search));
            return;
        }
        document.documentElement.classList.add('in-frame');
        document.addEventListener('DOMContentLoaded', function () {
            try {
                window.parent.postMessage({ type: 'iiis-service-page', title: document.title, path: location.pathname + location.search }, location.origin);
            } catch (e) { /* the page still works on its own */ }
        });
    })();
</script>
