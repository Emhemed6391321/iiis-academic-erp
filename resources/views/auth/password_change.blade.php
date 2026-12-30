@extends('auth.layout')
@section('title', 'تغيير كلمة المرور')
@section('form')
        <h1>تغيير كلمة المرور</h1>

        @if ($errors->any())
            <div class="note error" role="alert">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @elseif ($isMandatory)
            <p class="note done">مرحباً {{ $user->name }}، اختر كلمة مرور جديدة لحسابك قبل المتابعة.</p>
        @endif

        <form method="POST" action="{{ route('password.update') }}">
            @csrf
            @if (!$isMandatory)
                <div class="field">
                    <label for="current_password">كلمة المرور الحالية</label>
                    <div class="box"><input id="current_password" type="password" name="current_password" dir="ltr" autocomplete="current-password" required></div>
                </div>
            @endif
            <div class="field">
                <label for="password_input">كلمة المرور الجديدة</label>
                <div class="box">
                    <input id="password_input" type="password" name="password" dir="ltr" autocomplete="new-password" aria-describedby="rules" required>
                    <button type="button" id="show_password" aria-controls="password_input password_again">إظهار</button>
                </div>
            </div>
            <div class="field">
                <label for="password_again">تأكيد كلمة المرور الجديدة</label>
                <div class="box"><input id="password_again" type="password" name="password_confirmation" dir="ltr" autocomplete="new-password" aria-describedby="rules" required></div>
            </div>
            <ul class="rules" id="rules">
                <li>10 خانات على الأقل</li>
                <li>حرف إنجليزي كبير (A-Z)</li>
                <li>حرف إنجليزي صغير (a-z)</li>
                <li>رقم (0-9)</li>
                <li>رمز من هذه الرموز: <bdi dir="ltr">@$!%*#?&amp;^_-</bdi></li>
                <li>التأكيد مطابق</li>
            </ul>
            <button type="submit" class="enter"><span>حفظ كلمة المرور</span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg></button>
        </form>
        <form method="POST" action="{{ route('logout') }}" class="help">
            @csrf
            <button type="submit" class="link">تسجيل الخروج</button>
        </form>
@endsection
@section('script')
<script>
    const password = document.getElementById('password_input'), again = document.getElementById('password_again'), show = document.getElementById('show_password'), enter = document.querySelector('.enter');
    // the same rules as PasswordChangeController
    const rules = [v => v.length >= 10, v => /[A-Z]/.test(v), v => /[a-z]/.test(v), v => /[0-9]/.test(v), v => /[@$!%*#?&^_-]/.test(v), v => v !== '' && v === again.value];
    function check() {
        const met = rules.map(rule => rule(password.value));
        document.querySelectorAll('#rules li').forEach((li, i) => li.classList.toggle('met', met[i]));
        enter.disabled = met.includes(false);
    }
    password.addEventListener('input', check);
    again.addEventListener('input', check);
    window.addEventListener('pageshow', function () { document.body.classList.remove('busy'); check(); });
    show.addEventListener('click', function () {
        const hidden = password.type === 'password';
        password.type = again.type = hidden ? 'text' : 'password';
        show.textContent = hidden ? 'إخفاء' : 'إظهار';
    });
    enter.form.addEventListener('submit', function () { document.body.classList.add('busy'); enter.disabled = true; });
</script>
@endsection
