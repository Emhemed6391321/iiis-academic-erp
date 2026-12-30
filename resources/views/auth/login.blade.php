@extends('auth.layout')
@section('title', 'تسجيل الدخول')
@section('body_class', $errors->any() ? '' : 'intro')
@section('head')
@if ($turnstileKey)
<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
@endif
@endsection
@section('form')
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
@endsection
@section('script')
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
@endsection
