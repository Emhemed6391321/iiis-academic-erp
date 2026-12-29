{{-- The arch is the arch of the institute's logo: a doorway with the logo standing in it. Plain CSS and one small script, so the page
     opens at once on a slow connection. Colours and font come from «المظهر والخطوط» (partials.appearance). --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>تسجيل الدخول | {{ $instituteProfile['institute_name'] }}</title>
@include('partials.appearance')
<style>
    *, *::before, *::after { box-sizing: border-box; }
    body { margin: 0; min-height: 100vh; min-height: 100dvh; display: grid; grid-template-columns: minmax(0, 11fr) minmax(0, 13fr); background: #fff; color: #1f2937; font-family: var(--app-font-family); font-size: 1rem; line-height: 1.7; }
    h1, h2, p { margin: 0; }

    .side { position: relative; display: flex; flex-direction: column; justify-content: space-between; overflow: hidden; background: var(--primary-dark); color: #fff; text-align: center; }
    .names { position: relative; padding: 56px 32px 32px; }
    .names h2 { font-size: 1.625rem; font-weight: 600; line-height: 1.8; }
    .names p { font-size: 1rem; color: rgb(255 255 255 / .8); }
    .door { position: relative; width: min(38vh, 68%); min-width: 200px; aspect-ratio: 1; margin: 0 auto; flex: none; }
    .door svg { position: absolute; inset: 0; width: 100%; height: 100%; overflow: visible; }
    .door .line { fill: none; stroke: rgb(255 255 255 / .22); stroke-width: 1; vector-effect: non-scaling-stroke; }
    /* multiply: the white square a logo file comes on does not show outside the arch */
    .door img { position: relative; display: block; width: 100%; height: 100%; object-fit: contain; object-position: bottom; mix-blend-mode: multiply; }

    .form { display: flex; flex-direction: column; padding: 32px; }
    main { width: 100%; max-width: 400px; margin: auto; }
    h1 { margin-bottom: 32px; color: var(--primary-dark); font-size: 1.75rem; font-weight: 600; line-height: 1.5; }
    .note { margin-bottom: 24px; padding: 12px 16px; border: 1px solid; border-radius: 8px; font-size: .9375rem; }
    .note.error { border-color: #fecaca; background: #fef2f2; color: #991b1b; }
    .note.done { border-color: #bbf7d0; background: #f0fdf4; color: #166534; }
    .field { margin-bottom: 20px; }
    label { display: block; margin-bottom: 8px; font-size: .9375rem; font-weight: 500; }
    .box { position: relative; }
    .box input { width: 100%; height: 48px; padding: 0 16px; border: 1px solid #9ca3af; border-radius: 8px; background: #fff; color: #111827; font: inherit; text-align: right; }
    .box input:hover { border-color: #6b7280; }
    .box input:focus { border-color: var(--primary); outline: 3px solid rgb(var(--primary-rgb) / .2); }
    .box input[name=password] { padding-left: 80px; }
    .box button { position: absolute; left: 4px; top: 4px; height: 40px; padding: 0 12px; border: 0; border-radius: 6px; background: none; color: var(--primary-dark); font: inherit; font-size: .875rem; cursor: pointer; }
    .box button:hover { background: #f3f4f6; }
    .remember { display: flex; align-items: center; gap: 8px; margin-bottom: 24px; font-weight: 400; cursor: pointer; }
    .remember input { width: 18px; height: 18px; margin: 0; accent-color: var(--primary-dark); }
    .enter { width: 100%; height: 48px; border: 0; border-radius: 8px; background: var(--primary-dark); color: #fff; font: inherit; font-weight: 500; cursor: pointer; transition: background-color .15s; }
    .enter:hover { background: var(--primary-hover); }
    .enter:disabled { opacity: .7; cursor: default; }
    .box button:focus-visible, .remember input:focus-visible, .enter:focus-visible { outline: 3px solid rgb(var(--primary-rgb) / .45); outline-offset: 2px; }
    .help { margin-top: 20px; color: #4b5563; font-size: .875rem; }
    footer { padding-top: 32px; color: #6b7280; font-size: .8125rem; text-align: center; }

    @media (max-width: 860px) {
        body { grid-template-columns: minmax(0, 1fr); grid-template-rows: auto 1fr; }
        .side { flex-direction: row-reverse; align-items: flex-end; justify-content: flex-end; gap: 28px; padding: 20px 28px 0; text-align: start; }
        .names { flex: 1; min-width: 0; padding: 0 0 20px; }
        .names h2 { font-size: 1.125rem; }
        .names p { font-size: .8125rem; }
        .door { width: 88px; min-width: 0; margin: 0; }
        .form { padding: 32px 20px 24px; }
        main { margin: 0 auto auto; }
        h1 { margin-bottom: 24px; font-size: 1.5rem; }
    }
</style>
</head>
<body>
<section class="side">
    <div class="names">
        <h2>{{ $instituteProfile['institute_name'] }}</h2>
        <p>{{ $instituteProfile['supervising_department'] }}</p>
        <p>{{ $instituteProfile['supervising_body'] }}، {{ $instituteProfile['state_name'] }}</p>
    </div>
    <div class="door">
        <svg viewBox="0 0 606 600" aria-hidden="true">
            <defs><path id="arch" d="M37 620V262C37 150 160 55 303 5C446 55 569 150 569 262V620"/></defs>
            @foreach ([1.6, 1.4] as $scale)
                <use href="#arch" class="line" transform="translate(303 600) scale({{ $scale }}) translate(-303 -600)"/>
            @endforeach
            <use href="#arch" fill="#fff" transform="translate(303 600) scale(1.2) translate(-303 -600)"/>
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
            <button type="submit" class="enter">تسجيل الدخول</button>
        </form>
        <p class="help">نسيت كلمة المرور؟ راجع مدير المنظومة لإعادة تعيينها</p>
    </main>
    <footer>جميع الحقوق محفوظة © {{ date('Y') }}@if ($instituteProfile['address'])، {{ $instituteProfile['address'] }}@endif</footer>
</div>
<script>
    const password = document.getElementById('password_input'), show = document.getElementById('show_password'), enter = document.querySelector('.enter');
    show.addEventListener('click', function () {
        const hidden = password.type === 'password';
        password.type = hidden ? 'text' : 'password';
        show.textContent = hidden ? 'إخفاء' : 'إظهار';
    });
    document.querySelector('form').addEventListener('submit', function () {
        enter.disabled = true;
        enter.textContent = 'جارٍ التحقق…';
    });
    // the back button brings the page back as it was left, with the button still disabled
    window.addEventListener('pageshow', function () {
        enter.disabled = false;
        enter.textContent = 'تسجيل الدخول';
    });
</script>
</body>
</html>
