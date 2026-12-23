<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>قسم شؤون المعلمين</title>
    @include('partials.appearance')
</head>
<body style="font-family:var(--app-font-family);background:#f1f5f9;margin:0;color:#1e293b">
{{-- target=_top: the page may open inside the dashboard frame when the eight hours end --}}
<form method="POST" action="{{ route('teachers-code.enter') }}" target="_top"
      style="max-width:360px;margin:80px auto;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:24px">
    @csrf
    <h1 style="margin:0 0 8px;font-size:1.15rem">قسم شؤون المعلمين</h1>
    <p style="margin:0 0 16px;color:#475569;font-size:.875rem">القسم مغلق حالياً. اكتب رمز الدخول.</p>
    <label for="code" style="display:block;font-size:.875rem;margin-bottom:6px">رمز الدخول</label>
    <input id="code" type="password" name="code" dir="ltr" autocomplete="off" autofocus required @error('code') aria-describedby="code-error" aria-invalid="true" @enderror
           style="width:100%;box-sizing:border-box;padding:10px;border:1px solid #94a3b8;border-radius:8px;font:inherit">
    @error('code')<p id="code-error" role="alert" style="color:#be123c;font-size:.875rem;margin:8px 0 0">{{ $message }}</p>@enderror
    <div style="display:flex;gap:16px;align-items:center;margin-top:16px">
        <button type="submit" style="padding:10px 24px;border:0;border-radius:8px;background:var(--primary);color:#fff;font:inherit;cursor:pointer">دخول</button>
        <a href="{{ url('/') }}" target="_top" style="color:var(--primary);font-size:.875rem">العودة إلى لوحة التحكم</a>
    </div>
</form>
</body>
</html>
