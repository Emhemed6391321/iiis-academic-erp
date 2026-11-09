<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>دخول الاختبار</title>
</head>
<body style="font-family:Tahoma,Arial,sans-serif;background:#f1f5f9;margin:0">
<div style="max-width:380px;margin:80px auto;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:24px">
    <h3 style="margin-top:0">اختبار شاشات الدراسة والامتحانات</h3>
    @if($unlocked)
        <p>الشاشات مفتوحة لك في هذه الجلسة.</p>
        <p><a href="{{ url('/') }}">العودة إلى لوحة التحكم</a></p>
        <form method="POST" action="{{ route('test-gate.lock') }}">
            @csrf
            <button type="submit" style="padding:8px 16px">إنهاء الاختبار</button>
        </form>
    @else
        <form method="POST" action="{{ route('test-gate.unlock') }}">
            @csrf
            <p><input type="password" name="password" placeholder="كلمة سر الاختبار" autocomplete="off" autofocus required style="width:100%;box-sizing:border-box;padding:8px"></p>
            @error('password')<p style="color:#be123c">{{ $message }}</p>@enderror
            <button type="submit" style="padding:8px 16px">دخول</button>
        </form>
    @endif
</div>
</body>
</html>
