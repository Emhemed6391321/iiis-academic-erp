{{-- 010: shell of every teachers department page. A page extends it and fills:
       @section('title', '...')            the page title (also the title of the dashboard frame)
       @section('actions') ... @endsection buttons beside the title (optional)
       @section('content') ... @endsection the page; its root carries x-data="pageName()" and starts with @include('teachers._messages')
       @push('scripts') <script>...</script> @endpush
     $active is the key of the open tab in teachers._nav. --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title')</title>
    <style>
        [x-cloak] { display: none !important; }
        * { box-sizing: border-box; }
        body { margin: 0; line-height: 1.6; font-size: 14px; }
        .page { margin: 0 auto; }
        .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; }
        .bar .actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        h1, h2, h3 { margin: 0; }
        h2 { font-size: 16px; margin-bottom: 10px; }
        h3 { font-size: 14px; font-weight: 600; margin-bottom: 6px; }
        a { color: var(--primary-dark); }

        /* tabs of the department */
        .t-nav { display: flex; gap: 2px; overflow-x: auto; overflow-y: hidden; scrollbar-width: none; box-shadow: inset 0 -1px #e3e8ef; margin-bottom: 16px; }
        .t-nav a { padding: 8px 12px; color: #4b5565; text-decoration: none; white-space: nowrap; border-bottom: 2px solid transparent; }
        .t-nav a:hover { color: #111827; }
        .t-nav a[aria-current] { color: var(--primary-dark); font-weight: 600; border-bottom-color: var(--primary-dark); }

        /* only the page title keeps the double rule of partials/service-page */
        .page > * .bar:not(.card) { border: 0; padding: 0; margin-bottom: 10px; }

        .card { background: #fff; margin-bottom: 14px; }
        .filters, .form-row { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; }
        .grid2, .grid3 { display: grid; gap: 12px 16px; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); }
        .grid3 { grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); }
        .wide { grid-column: 1 / -1; }
        label { display: flex; flex-direction: column; gap: 4px; font-size: 13px; color: #4b5565; font-weight: 500; }
        label.check { flex-direction: row; align-items: center; gap: 6px; }
        label .req { color: #b42318; }
        select, input[type=text], input[type=number], input[type=date], input[type=month], input[type=time], input[type=email], input[type=tel], input[type=search], input[type=file], textarea {
            font-family: inherit; font-size: 14px; background: #fff; color: #111827; width: 100%; border: 1px solid #cbd5e1; border-radius: 8px; padding: 7px 10px;
        }
        .filters label { width: auto; min-width: 150px; }
        textarea { min-height: 72px; resize: vertical; }
        :focus-visible { outline: 2px solid var(--primary-dark); outline-offset: 1px; }
        input:disabled, select:disabled, textarea:disabled { background: #f1f4f8; color: #6b7487; }

        .btn { display: inline-block; font-family: inherit; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; padding: 7px 14px; border-radius: 8px; border: 1px solid var(--primary-dark); background: var(--primary-dark); color: #fff; }
        a.btn:hover { background: var(--primary-hover); }
        .btn.sec, button.btn.sec { background: #fff; color: var(--primary-dark); border-color: #cbd5e1; }
        .btn.sec:not(:disabled):hover, button.btn.sec:not(:disabled):hover { background: #f1f4f8; border-color: #9aa5b5; }
        .btn.bad, button.btn.bad { background: #fff; color: #b42318; border-color: #e6b8b3; }
        .btn.bad:not(:disabled):hover, button.btn.bad:not(:disabled):hover { background: #fef3f2; border-color: #b42318; }
        .btn.sm, button.btn.sm { padding: 3px 10px; font-size: 13px; font-weight: 500; }
        .btn:disabled { opacity: .5; cursor: not-allowed; }
        .row-actions { display: flex; flex-wrap: wrap; gap: 6px; }

        .wrap { overflow-x: auto; }
        table { width: 100%; background: #fff; }
        th, td { text-align: right; font-size: 14px; vertical-align: middle; }
        th { white-space: nowrap; }
        .num { text-align: center; font-variant-numeric: tabular-nums; }
        .ltr { direction: ltr; unicode-bidi: isolate; }
        td.ltr, dd.ltr, div.ltr { text-align: right; }
        table.week .ltr { text-align: center; }
        /* plaintext: a cell of digits reads left to right (minus on its side), one of Arabic words stays right to left */
        td.num { direction: ltr; unicode-bidi: plaintext; }
        tr:last-child td { border-bottom: 0; }

        .tag { display: inline-block; font-size: 12.5px; padding: 0 8px; border-radius: 4px; border: 1px solid #cbd5e1; background: #f8fafc; color: #4b5565; white-space: nowrap; }
        .tag.ok { border-color: #b7dfc4; background: #f0fdf4; color: #166534; }
        .tag.warn { border-color: #ecd9a8; background: #fffaeb; color: #8a4b08; }
        .tag.bad { border-color: #eec3be; background: #fef3f2; color: #b42318; }
        .tag.info { border-color: rgb(var(--shade-d-200, 195 203 239)); background: rgb(var(--shade-d-50, 243 245 253)); color: var(--primary-dark); }

        /* figures: a plain ruled strip, no tinted boxes */
        .figures { display: flex; flex-wrap: wrap; border: 1px solid #e3e8ef; border-radius: 12px; background: #fff; margin-bottom: 14px; }
        .figures > * { flex: 1 1 130px; padding: 12px 16px; border-inline-start: 1px solid #e3e8ef; color: inherit; text-decoration: none; }
        .figures > *:first-child { border-inline-start: 0; }
        .figures b { display: block; font-size: 22px; font-weight: 600; font-variant-numeric: tabular-nums; line-height: 1.3; }
        .figures span { color: #4b5565; font-size: 13px; }

        .msg { padding: 9px 12px; border-radius: 8px; margin-bottom: 12px; border: 1px solid; }
        .msg.err { background: #fef3f2; border-color: #eec3be; color: #b42318; }
        .msg.okm { background: #f0fdf4; border-color: #b7dfc4; color: #166534; }
        .msg.info { background: rgb(var(--shade-d-50, 243 245 253)); border-color: rgb(var(--shade-d-200, 195 203 239)); color: var(--primary-dark); }
        .msg.warn { background: #fffaeb; border-color: #ecd9a8; color: #8a4b08; }
        .small { font-size: 12.5px; color: #6b7487; }
        .empty { text-align: center; color: #6b7487; padding: 24px 8px; }
        .pager { display: flex; gap: 8px; align-items: center; justify-content: space-between; margin-top: 10px; }
        dl.facts { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 10px 16px; margin: 0; }
        dl.facts dt { color: #6b7487; font-size: 12.5px; }
        dl.facts dd { margin: 0; font-weight: 500; overflow-wrap: anywhere; }

        /* sub-tabs inside a page */
        .subtabs { display: flex; gap: 2px; flex-wrap: wrap; border-bottom: 1px solid #e3e8ef; margin-bottom: 14px; }
        .subtabs button { font-family: inherit; font-size: 14px; background: none; border: 0; border-bottom: 2px solid transparent; padding: 7px 12px; margin-bottom: -1px; color: #4b5565; cursor: pointer; }
        .subtabs button[aria-selected=true] { color: var(--primary-dark); font-weight: 600; border-bottom-color: var(--primary-dark); }

        /* a form over the page: <dialog x-ref="..."> opened with showModal() */
        dialog { border: 1px solid #cbd5e1; border-radius: 12px; padding: 18px; width: min(620px, calc(100vw - 24px)); max-height: calc(100vh - 32px); overflow: auto; color: #111827; font-family: inherit; }
        dialog::backdrop { background: rgba(17, 24, 39, .45); }
        dialog .foot { display: flex; gap: 8px; justify-content: flex-start; margin-top: 16px; }

        /* weekly grid */
        table.week { table-layout: fixed; min-width: 760px; }
        table.week th, table.week td { border: 0; border-bottom: 1px solid #e3e8ef; border-inline-start: 1px solid #e3e8ef; text-align: center; padding: 6px; }
        table.week th:first-child, table.week td:first-child { width: 110px; border-inline-start: 0; }
        table.week td { height: 62px; vertical-align: middle; }
        .lesson b { display: block; font-weight: 600; }
        .lesson span { display: block; font-size: 12.5px; color: #4b5565; }
        .lesson .tag { display: inline-block; }
        .slot-add { width: 100%; height: 100%; min-height: 44px; border: 1px dashed #cbd5e1; border-radius: 8px; background: none; color: #6b7487; font-family: inherit; cursor: pointer; }
        .slot-add:hover { border-color: var(--primary-dark); color: var(--primary-dark); background: rgb(var(--shade-d-50, 248 249 254)); }
        @media (max-width: 640px) { .page { padding: 12px; } .filters label { flex: 1 1 100%; } .figures { gap: 1px; background: #e3e8ef; overflow: hidden; } .figures > * { flex: 1 1 40%; border: 0; background: #fff; } }
        @media (prefers-reduced-motion: reduce) { * { transition: none !important; } }
        @media print { .t-nav, .bar .actions, .no-print { display: none !important; } }
    </style>
    @include('partials.service-page')
    @stack('head')
</head>
<body>
<div class="page">
    @include($nav ?? 'teachers._nav')
    <div class="bar">
        <h1>@yield('title')</h1>
        <div class="actions">@yield('actions') <a href="/" class="small">العودة إلى لوحة التحكم</a></div>
    </div>
    <noscript><div class="msg err">يلزم تفعيل جافاسكربت لاستعمال هذه الصفحة.</div></noscript>
    @yield('content')
</div>
<script src="/js/teachers.js?v={{ filemtime(public_path('js/teachers.js')) }}"></script>
@stack('scripts')
<script defer src="{{ asset('js/alpine.min.js') }}"></script>
</body>
</html>
