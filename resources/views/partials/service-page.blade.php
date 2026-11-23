{{-- Shared look of the studies-and-exams service pages (client request 2026-11-10): the system's colours and font, a modern
     card/table style, and an "inside the dashboard" mode when the page is shown in the dashboard frame. Included last in <head>,
     so it refines each page's own styles; plain selectors keep a page's specific classes (cell states, badges) in charge. --}}
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@400;500;600;700&display=swap" rel="stylesheet">
@include('partials.page-state')
<style data-service-page>
    body { font-family: 'IBM Plex Sans Arabic', Cairo, Tahoma, Arial, sans-serif; background: #f6f7fb; color: #0f172a; }
    .page { max-width: 1280px; padding: 22px; }
    .bar { background: #fff; border: 1px solid #e8ebf2; border-radius: 18px; padding: 14px 18px; box-shadow: 0 10px 22px rgba(15, 23, 42, .05); }
    h1 { font-size: 21px; font-weight: 800; color: #14268d; }
    h2 { font-weight: 800; color: #14268d; display: flex; align-items: center; gap: 8px; }
    h2::before { content: ''; width: 4px; height: 16px; border-radius: 3px; background: linear-gradient(180deg, #2b78a5, #14268d); flex-shrink: 0; }
    .card { border: 1px solid #e8ebf2; border-radius: 18px; padding: 16px 18px; box-shadow: 0 10px 22px rgba(15, 23, 42, .05); }
    .filters label { color: #475569; font-weight: 600; }
    select, input[type=text], input[type=number], input[type=date], input[type=search], textarea {
        border: 1px solid #cbd5e1; border-radius: 10px; padding: 7px 10px; transition: border-color .15s ease, box-shadow .15s ease;
    }
    select:focus, input:focus, textarea:focus { outline: none; border-color: #2b78a5; box-shadow: 0 0 0 3px rgba(43, 120, 165, .18); }
    button.btn { border: 0; border-radius: 12px; padding: 8px 16px; font-weight: 700; background: linear-gradient(90deg, #2b78a5, #14268d);
        box-shadow: 0 6px 14px rgba(20, 38, 141, .18); transition: opacity .15s ease, transform .15s ease; }
    button.btn:not(:disabled):hover { opacity: .92; transform: translateY(-1px); }
    button.btn.sec { background: #fff; color: #14268d; border: 1px solid #cbd5e1; box-shadow: none; }
    .msg { border-radius: 12px; }
    a.link, a.small { color: #2b78a5; font-weight: 700; text-decoration: none; }
    .wrap { border-radius: 14px; }
    table { border-collapse: separate; border-spacing: 0; border: 1px solid #e8ebf2; border-radius: 14px; overflow: hidden; }
    th { background: #f1f5f9; color: #334155; font-weight: 700; }
    th, td { border: 0; border-bottom: 1px solid #eef1f6; padding: 9px 10px; }
    :where(tbody tr:nth-child(even)) > td { background: #fafbfd; }
    :where(tbody tr:hover) > td { background: #eef6fb; }
    html.in-frame body { background: transparent; }
    html.in-frame .page { max-width: none; padding: 4px 2px; }
    html.in-frame .bar a[href="/"] { display: none; }
</style>
<script>
    (function () {
        var framed = window.self !== window.top;
        if (!framed) { return; }
        document.documentElement.classList.add('in-frame');
        document.addEventListener('DOMContentLoaded', function () {
            try {
                window.parent.postMessage({ type: 'iiis-service-page', title: document.title, path: location.pathname + location.search }, location.origin);
            } catch (e) { /* the page still works on its own */ }
        });
    })();
</script>
