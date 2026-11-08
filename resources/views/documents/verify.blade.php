{{-- Public verification page of an archived official document (feature 006 US2). Whitelisted fields only; no external assets. --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>التحقق من وثيقة رسمية — {{ $instituteName }}</title>
<style>
    body { font-family: 'Segoe UI', Tahoma, sans-serif; background: #f4f6fb; color: #1e293b; margin: 0; padding: 24px 12px; }
    .card { max-width: 640px; margin: 0 auto; background: #fff; border: 1px solid #dbe1ee; border-radius: 16px; padding: 24px; }
    .badge { display: inline-block; padding: 6px 14px; border-radius: 999px; font-weight: 800; font-size: 14px; }
    .ok { background: #d1fae5; color: #065f46; } .bad { background: #ffe4e6; color: #9f1239; } .wait { background: #fef3c7; color: #92400e; }
    table { width: 100%; border-collapse: collapse; margin-top: 16px; }
    th, td { text-align: right; padding: 8px 6px; border-top: 1px solid #e8ebf2; font-size: 14px; }
    th { width: 38%; color: #475569; font-weight: 700; }
</style>
</head>
<body>
<div class="card" data-verify-status="{{ $found['status'] }}">
    <h1 style="font-size:18px;margin:0 0 12px">{{ $instituteName }}</h1>
    @if ($found['status'] === 'VALID')
        <span class="badge ok">وثيقة صحيحة وسارية</span>
    @elseif ($found['status'] === 'PENDING_CENTRAL')
        <span class="badge wait">بانتظار الاعتماد المركزي</span>
        <p>هذه الوثيقة صادرة لكنها لم تعتمد مركزياً بعد، فلا تعد سارية.</p>
    @elseif ($found['status'] === 'REVOKED')
        <span class="badge bad">وثيقة ملغاة</span>
    @elseif ($found['status'] === 'REISSUED')
        <span class="badge bad">وثيقة مستبدلة بإصدار أحدث</span>
    @else
        <span class="badge bad">تحذير: الوثيقة لا تطابق السجل الرسمي</span>
        <p>لا تعتمد هذه الوثيقة، وراجع إدارة المعهد.</p>
    @endif

    @if ($found['document'])
        <table>
            <tr><th>نوع الوثيقة</th><td>{{ $found['document']['type'] }}</td></tr>
            <tr><th>الرقم التسلسلي</th><td dir="ltr" style="text-align:right">{{ $found['document']['serial'] }}</td></tr>
            <tr><th>اسم الطالب</th><td>{{ $found['document']['student_name'] }}</td></tr>
            @if ($found['document']['result'] !== '')
                <tr><th>النتيجة</th><td>{{ $found['document']['result'] }}</td></tr>
            @endif
            <tr><th>العام الدراسي</th><td>{{ $found['document']['academic_year'] }}</td></tr>
            <tr><th>الجهة المصدرة</th><td>{{ $found['document']['issuer'] }}</td></tr>
            <tr><th>تاريخ الإصدار</th><td>{{ $found['document']['issued_on'] }}</td></tr>
            @if ($found['document']['revoked_on'])
                <tr><th>تاريخ الإلغاء</th><td>{{ $found['document']['revoked_on'] }}</td></tr>
            @endif
        </table>
    @endif
</div>
</body>
</html>
