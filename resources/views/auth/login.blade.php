{{-- The arch is the arch of the institute's logo: a doorway with the logo standing in it (on a phone the form itself stands in it). The
     pen that writes under the name is the one of the maintenance page (errors/503). Plain CSS and one small script, so the page opens at
     once on a slow connection. Colours and font come from «المظهر والخطوط» (partials.appearance); the name is in Amiri, which carries
     the vowel marks. After a refused sign-in the page opens without its entrance, and «reduced motion» stops every movement. --}}
@php
    // one tile of the star pattern: an eight-pointed star touching its neighbours, with a small one inside it
    $tile = fn (string $color) => 'url("data:image/svg+xml,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="80" height="80" fill="none" stroke="' . $color . '"><path d="M80 40L68.3 51.7V68.3H51.7L40 80L28.3 68.3H11.7V51.7L0 40L11.7 28.3V11.7H28.3L40 0L51.7 11.7H68.3V28.3ZM56.6 46.9L49.7 49.7L46.9 56.6L40 53.8L33.1 56.6L30.3 49.7L23.4 46.9L26.2 40L23.4 33.1L30.3 30.3L33.1 23.4L40 26.2L46.9 23.4L49.7 30.3L56.6 33.1L53.8 40Z"/></svg>') . '")';
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>تسجيل الدخول | {{ $instituteProfile['institute_name'] }}</title>
@include('partials.appearance')
@if ($turnstileKey)
<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
@endif
<style>
    *, *::before, *::after { box-sizing: border-box; }
    body { margin: 0; min-height: 100vh; min-height: 100dvh; display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); background: #fff; color: #1f2937; font-family: var(--app-font-family); font-size: 1rem; line-height: 1.7; --gold: #e2c26a; --ease: cubic-bezier(.2, .8, .2, 1); }
    h1, h2, p { margin: 0; }

    .side { position: relative; display: flex; flex-direction: column; justify-content: space-between; overflow: hidden; background: radial-gradient(circle at 50% 88%, rgb(var(--primary-rgb) / .75), transparent 62%) var(--primary-dark); color: #fff; text-align: center; }
    .stars, .lamp, .lamp i { position: absolute; top: 0; left: 0; }
    .stars { width: 100%; height: 100%; background: {!! $tile('#fff') !!}; opacity: .13; }
    /* the lamp is a round window moving over a gold copy of the pattern; the copy moves back by the same distance, so it stays in place */
    .lamp { width: 560px; height: 560px; margin: -120px; overflow: hidden; -webkit-mask-image: radial-gradient(closest-side, #000, transparent); mask-image: radial-gradient(closest-side, #000, transparent); animation: lamp 26s ease-in-out infinite; }
    .lamp i { width: 100vw; height: 100vh; margin: 120px; background: {!! $tile('#e2c26a') !!}; opacity: .95; animation: lamp-back 26s ease-in-out infinite; }
    .follow .lamp, .follow .lamp i { animation: none; transition: transform .6s ease-out; }
    .follow .lamp { transform: translate(var(--x), var(--y)); }
    .follow .lamp i { transform: translate(calc(-1 * var(--x)), calc(-1 * var(--y))); }

    .names { position: relative; padding: 48px 24px 0; }
    .names h2 { font-family: 'Amiri', var(--app-font-family); font-size: clamp(1.75rem, 2.9vw, 2.75rem); font-weight: 700; line-height: 1.75; }
    .names p { color: rgb(255 255 255 / .85); }
    .writing { display: block; width: 200px; height: 60px; margin: -14px auto 8px; overflow: visible; }
    .writing .ink { fill: none; stroke: var(--gold); stroke-width: 2.5; stroke-linecap: round; stroke-dasharray: 1; }
    .writing .pen { fill: #fff; opacity: 0; offset-path: path('M228 54C220 36 208 36 204 52S190 66 183 52S168 38 160 53S143 66 136 52S122 40 114 53S96 64 90 52S74 42 66 53S42 60 12 52'); offset-rotate: 0deg; }
    .door { position: relative; width: min(38vh, 60%); min-width: 180px; aspect-ratio: 1; margin: 0 auto; flex: none; }
    .door svg { position: absolute; inset: 0; width: 100%; height: 100%; overflow: visible; }
    .door .line { fill: none; stroke: #fff; stroke-width: 1.6; stroke-dasharray: 1; opacity: .3; animation: glow 5s ease-in-out infinite; }
    .door .line:first-of-type { stroke: var(--gold); stroke-width: 3; }
    /* multiply: the white square a logo file comes on does not show outside the arch */
    .door img { position: relative; display: block; width: 100%; height: 100%; object-fit: contain; object-position: bottom; mix-blend-mode: multiply; }

    .form { position: relative; display: flex; flex-direction: column; padding: 32px; background: linear-gradient(to top right, rgb(255 255 255 / .72), #fff 45%), {!! $tile('#94a3b8') !!} 0 100% #fff; }
    main { width: 100%; max-width: 400px; margin: auto; }
    h1 { margin-bottom: 32px; color: var(--primary-dark); font-size: 1.875rem; font-weight: 600; line-height: 1.5; }
    .note { margin-bottom: 24px; padding: 12px 16px; border: 1px solid; border-radius: 8px; font-size: .9375rem; }
    .note.error { border-color: #fecaca; background: #fef2f2; color: #991b1b; animation: shake .45s; }
    .note.done { border-color: #bbf7d0; background: #f0fdf4; color: #166534; }
    .field { margin-bottom: 20px; }
    label { display: block; margin-bottom: 8px; font-size: .9375rem; font-weight: 500; transition: color .2s; }
    .field:focus-within label { color: var(--primary); }
    .box { position: relative; }
    .box input { width: 100%; height: 52px; padding: 0 16px; border: 1px solid #9ca3af; border-radius: 10px; background: #fff; color: #111827; font: inherit; text-align: right; transition: border-color .2s, box-shadow .2s; }
    .box input:hover { border-color: #6b7280; }
    .box input:focus { border-color: var(--primary); outline: 0; box-shadow: 0 0 0 4px rgb(var(--primary-rgb) / .18); }
    .box input[name=password] { padding-left: 80px; }
    .box button { position: absolute; left: 6px; top: 6px; height: 40px; padding: 0 12px; border: 0; border-radius: 6px; background: none; color: var(--primary-dark); font: inherit; font-size: .875rem; cursor: pointer; }
    .box button:hover { background: #f3f4f6; }
    .remember { display: flex; align-items: center; gap: 8px; margin-bottom: 24px; font-weight: 400; cursor: pointer; }
    .remember input { width: 18px; height: 18px; margin: 0; accent-color: var(--primary-dark); }
    .cf-turnstile { min-height: 65px; margin-bottom: 20px; } /* its height is kept, so the button does not jump when it loads */
    .enter { display: flex; align-items: center; justify-content: center; gap: 10px; width: 100%; height: 52px; border: 0; border-radius: 10px; background: var(--primary-dark); color: #fff; font: inherit; font-weight: 500; cursor: pointer; transition: background-color .2s, transform .1s; }
    .enter svg { width: 18px; height: 18px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; transition: transform .25s var(--ease); }
    .enter:hover { background: var(--primary-hover); }
    .enter:hover svg { transform: translateX(-6px); }
    .enter:active { transform: scale(.985); }
    .enter:disabled { cursor: default; }
    .enter:disabled svg { animation: go .9s ease-in-out infinite; }
    .box button:focus-visible, .remember input:focus-visible, .enter:focus-visible { outline: 3px solid rgb(var(--primary-rgb) / .45); outline-offset: 2px; }
    .help { margin-top: 20px; color: #4b5563; font-size: .875rem; }
    footer { padding-top: 32px; color: #6b7280; font-size: .8125rem; text-align: center; }

    /* the entrance, once: the door rises, the logo is built in it, the arches spread, and the pen writes under the name */
    .intro .names h2 { animation: write-name 1.6s .3s ease-in-out both; }
    .intro .names p { animation: up .7s 1.5s var(--ease) both; }
    .intro .writing .ink { animation: ink 2.2s 1.5s ease-in-out both; }
    .intro .writing .pen { animation: pen 2.6s 1.5s ease-in-out both; }
    .intro .door g { animation: rise 1s .1s var(--ease) both; }
    .intro .door img { animation: build 1.2s .7s ease-out both; }
    .intro .door .line { animation: ink 1.5s calc(.8s + var(--i) * .2s) ease-out both, glow 5s calc(2.6s + var(--i) * .45s) ease-in-out infinite; }
    .intro main > *, .intro form > * { animation: up .6s calc(.25s + var(--n, 0) * .08s) var(--ease) both; }
    .intro main > form { animation: none; }
    form > :nth-child(3) { --n: 1; } form > :nth-child(4) { --n: 2; } form > :nth-child(n + 5) { --n: 3; } main > .help { --n: 4; }
    .busy .door .line { animation: glow 1.1s calc(var(--i) * .15s) ease-in-out infinite; }

    @keyframes lamp { 0%, 100% { transform: translate(0, 6vh); } 30% { transform: translate(24vw, 26vh); } 60% { transform: translate(4vw, 52vh); } 80% { transform: translate(20vw, 4vh); } }
    @keyframes lamp-back { 0%, 100% { transform: translate(0, -6vh); } 30% { transform: translate(-24vw, -26vh); } 60% { transform: translate(-4vw, -52vh); } 80% { transform: translate(-20vw, -4vh); } }
    @keyframes glow { 0%, 60%, 100% { opacity: .3; } 25% { opacity: 1; } }
    @keyframes write-name { from { clip-path: inset(-20% 0 -20% 100%); } to { clip-path: inset(-20% 0); } }
    @keyframes ink { from { stroke-dashoffset: 1; } to { stroke-dashoffset: 0; } }
    @keyframes pen { 0% { offset-distance: 0%; opacity: 0; } 6% { opacity: 1; } 85% { offset-distance: 100%; opacity: 1; } 100% { offset-distance: 100%; opacity: 0; } }
    @keyframes rise { from { transform: translateY(125%); } }
    @keyframes build { from { clip-path: inset(100% 0 0); } to { clip-path: inset(0); } }
    @keyframes up { from { opacity: 0; transform: translateY(16px); } }
    @keyframes shake { 20%, 60% { transform: translateX(6px); } 40%, 80% { transform: translateX(-6px); } }
    @keyframes go { 0%, 100% { transform: translateX(3px); } 50% { transform: translateX(-9px); } }

    @media (min-width: 701px) and (max-height: 560px) {
        .names { padding-top: 16px; }
        .names h2 { font-size: 1.375rem; }
        .names p { font-size: .8125rem; }
        .writing { display: none; }
        .door { min-width: 0; }
    }
    @media (max-width: 700px) {
        body { grid-template-columns: minmax(0, 1fr); grid-template-rows: auto 1fr; }
        .names { padding: 12px 16px 0; }
        .names h2 { font-size: clamp(1.375rem, 7vw, 2rem); }
        .names p { font-size: .8125rem; }
        .writing { width: 150px; height: 45px; margin: -10px auto 2px; }
        /* the arch is as wide as the screen and the form below continues it; its point stands .19 of the width above the box */
        .door { width: 95vw; min-width: 0; height: 32vw; margin-top: calc(18vw + 48px); aspect-ratio: auto; }
        .door svg { height: auto; aspect-ratio: 606 / 600; }
        .door img { width: 28vw; height: 28vw; margin: 0 auto; }
        .door .line:nth-of-type(n + 2) { display: none; }
        .form { padding: 20px 20px 24px; background: #fff; }
        main { margin: 0 auto auto; }
        h1 { margin-bottom: 20px; font-size: 1.5rem; text-align: center; }
        .lamp { width: 320px; height: 320px; margin: -80px; }
        .lamp i { margin: 80px; }
    }
    @media (prefers-reduced-motion: reduce) {
        *, *::before, *::after { animation: none !important; transition: none !important; }
    }
</style>
</head>
<body class="{{ $errors->any() ? '' : 'intro' }}">
<section class="side">
    <div class="stars"></div>
    <div class="lamp"><i></i></div>
    <div class="names">
        <h2>{{ $instituteProfile['institute_name'] }}</h2>
        <svg class="writing" viewBox="0 0 240 72" aria-hidden="true">
            <path class="ink" pathLength="1" d="M228 54C220 36 208 36 204 52S190 66 183 52S168 38 160 53S143 66 136 52S122 40 114 53S96 64 90 52S74 42 66 53S42 60 12 52"/>
            <path class="pen" fill-rule="evenodd" d="M0 0L-10 -22Q-11 -28 -7 -36H7Q11 -28 10 -22ZM-.8 -8V-19.300A3 3 0 1 1 .8 -19.300V-8Z"/>
        </svg>
        <p>{{ $instituteProfile['supervising_department'] }}</p>
        <p>{{ $instituteProfile['supervising_body'] }}، {{ $instituteProfile['state_name'] }}</p>
    </div>
    <div class="door">
        <svg viewBox="0 0 606 600" aria-hidden="true">
            @foreach ([1.3, 1.43, 1.58, 1.76] as $i => $scale)
                <path class="line" style="--i: {{ $i }}" pathLength="1" transform="translate(303 600) scale({{ $scale }}) translate(-303 -600)" d="M37 620V262C37 150 160 55 303 5C446 55 569 150 569 262V620"/>
            @endforeach
            <g><path fill="#fff" transform="translate(303 600) scale(1.2) translate(-303 -600)" d="M37 620V262C37 150 160 55 303 5C446 55 569 150 569 262V620"/></g>
        </svg>
        <img src="{{ $instituteProfile['logo_url'] ?: '/images/logo.png' }}" alt="شعار المعهد" onerror="this.onerror=null;this.src='/images/document-logo.png'">
    </div>
</section>
<div class="form">
    <main>
        <h1>الدخول إلى المنظومة</h1>

        @if (session('status'))
            <p class="note done" role="status">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <div class="note error" role="alert">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        @if ($turnstileKey)
            <p class="note error" id="wait_note" role="alert" hidden>لم يكتمل التحقق من Cloudflare بعد. انتظر لحظة ثم أعد الضغط، وإن لم يظهر المربع فحدّث الصفحة.</p>
        @endif

        <form method="POST" action="/login">
            @csrf
            <div class="field">
                <label for="email_input">البريد الإلكتروني أو الرقم الوطني</label>
                <div class="box"><input id="email_input" type="text" name="email" value="{{ old('email') }}" dir="ltr" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus></div>
            </div>
            <div class="field">
                <label for="password_input">كلمة المرور</label>
                <div class="box">
                    <input id="password_input" type="password" name="password" dir="ltr" autocomplete="current-password" required>
                    <button type="button" id="show_password" aria-controls="password_input">إظهار</button>
                </div>
            </div>
            <label class="remember"><input type="checkbox" name="remember" checked> تذكر تسجيل الدخول</label>
            @if ($turnstileKey)
                <div class="cf-turnstile" data-sitekey="{{ $turnstileKey }}" data-language="ar" data-theme="light" data-size="flexible" data-action="login"></div>
            @endif
            <button type="submit" class="enter"><span>تسجيل الدخول</span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg></button>
        </form>
        <p class="help">نسيت كلمة المرور؟ راجع مدير المنظومة لإعادة تعيينها</p>
    </main>
    <footer>جميع الحقوق محفوظة © {{ date('Y') }}@if ($instituteProfile['address'])، {{ $instituteProfile['address'] }}@endif</footer>
</div>
<script>
    const password = document.getElementById('password_input'), show = document.getElementById('show_password'), enter = document.querySelector('.enter'), side = document.querySelector('.side');
    show.addEventListener('click', function () {
        const hidden = password.type === 'password';
        password.type = hidden ? 'text' : 'password';
        show.textContent = hidden ? 'إخفاء' : 'إظهار';
    });
    function busy(on) {
        document.body.classList.toggle('busy', on);
        enter.disabled = on;
        enter.firstElementChild.textContent = on ? 'جارٍ التحقق' : 'تسجيل الدخول';
    }
    document.querySelector('form').addEventListener('submit', function (e) {
        // stop here while the check is unfinished, so the typed password is not lost
        const waiting = this.querySelector('.cf-turnstile') && !new FormData(this).get('cf-turnstile-response');
        document.getElementById('wait_note')?.toggleAttribute('hidden', !waiting);
        waiting ? e.preventDefault() : busy(true);
    });
    // the back button brings the page back as it was left, with the button still disabled
    window.addEventListener('pageshow', function (e) {
        busy(false);
        if (e.persisted && window.turnstile) turnstile.reset(); // a token works once
    });
    // the lamp follows the mouse
    side.addEventListener('pointermove', function (e) {
        if (e.pointerType !== 'mouse') return;
        const box = side.getBoundingClientRect();
        side.style.setProperty('--x', e.clientX - box.left - 160 + 'px');
        side.style.setProperty('--y', e.clientY - box.top - 160 + 'px');
        side.classList.add('follow');
    });
</script>
</body>
</html>
