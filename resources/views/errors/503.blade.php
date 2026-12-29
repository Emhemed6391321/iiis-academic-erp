{{-- Shown by Laravel while the site is closed for an update (deploy.ps1 runs `artisan down`). If the settings cannot be read, the page
     still opens with the default name, logo and colours. The pen of the institute's logo writes a line under it. --}}
@php
    try {
        $profile = \App\Services\AdminSettingsService::getInstituteProfile();
    } catch (\Throwable $e) {
        $profile = [];
    }
    $instituteName = ($profile['institute_name'] ?? '') ?: 'المعهد التخصصي للدراسات الإسلامية';
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>الموقع تحت الصيانة | {{ $instituteName }}</title>
@include('partials.appearance')
<style>
    * { box-sizing: border-box; }
    body { margin: 0; min-height: 100vh; min-height: 100dvh; display: grid; place-items: center; padding: 32px 20px; background: #fff; color: #374151; font-family: var(--app-font-family), Tahoma, sans-serif; text-align: center; }
    main { width: 100%; max-width: 440px; }
    .logo { display: block; width: 152px; height: 152px; margin: 0 auto; object-fit: contain; }
    .writing { display: block; width: 240px; height: 72px; margin: 12px auto 20px; overflow: visible; }
    .line { fill: none; stroke: var(--primary); stroke-width: 2.5; stroke-linecap: round; stroke-dasharray: 1; animation: write 6s ease-in-out infinite; }
    .pen { fill: var(--primary-dark); offset-path: path('M228 54C220 36 208 36 204 52S190 66 183 52S168 38 160 53S143 66 136 52S122 40 114 53S96 64 90 52S74 42 66 53S42 60 12 52'); offset-rotate: 0deg; animation: move 6s ease-in-out infinite; }
    h1 { margin: 0 0 12px; color: var(--primary-dark); font-size: 26px; font-weight: 700; line-height: 1.5; }
    p { margin: 0; font-size: 16px; line-height: 1.9; }
    .name { margin-top: 32px; padding-top: 16px; border-top: 1px solid #e5e7eb; color: #6b7280; font-size: 14px; }
    @keyframes write { 0% { stroke-dashoffset: 1; opacity: 1; } 62%, 84% { stroke-dashoffset: 0; opacity: 1; } 96%, 100% { stroke-dashoffset: 0; opacity: 0; } }
    @keyframes move { 0% { offset-distance: 0%; opacity: 0; } 5% { opacity: 1; } 62%, 78% { offset-distance: 100%; opacity: 1; } 90%, 100% { offset-distance: 100%; opacity: 0; } }
    @supports not (offset-path: path('M0 0')) { .pen { display: none; } }
    @media (prefers-reduced-motion: reduce) { .line, .pen { animation: none; } .pen { offset-distance: 100%; } }
</style>
</head>
<body>
<main>
    <img class="logo" src="{{ ($profile['logo_url'] ?? '') ?: '/images/logo.png' }}" alt="شعار المعهد" width="152" height="152" onerror="this.onerror=null;this.src='/images/document-logo.png'">
    <svg class="writing" viewBox="0 0 240 72" aria-hidden="true">
        <path class="line" pathLength="1" d="M228 54C220 36 208 36 204 52S190 66 183 52S168 38 160 53S143 66 136 52S122 40 114 53S96 64 90 52S74 42 66 53S42 60 12 52"/>
        <path class="pen" fill-rule="evenodd" d="M0 0L-10 -22Q-11 -28 -7 -36H7Q11 -28 10 -22ZM-.8 -8V-19.300A3 3 0 1 1 .8 -19.300V-8Z"/>
    </svg>
    <h1>الموقع تحت الصيانة مؤقتاً</h1>
    <p>نُجري تحديثاً على الموقع ونعود بعد قليل. اترك هذه الصفحة مفتوحة، وسيُفتح الموقع تلقائياً عند الانتهاء.</p>
    <p class="name">{{ $instituteName }}</p>
</main>
<script>
    // a failed request means the server is restarting: keep waiting
    setInterval(function () {
        fetch(location.href, { method: 'HEAD', cache: 'no-store' }).then(function (r) {
            if (r.status !== 503) location.replace(r.status === 405 ? '/' : location.pathname + location.search);
        }).catch(function () {});
    }, 15000);
</script>
</body>
</html>
