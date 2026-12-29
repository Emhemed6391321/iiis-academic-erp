{{-- What the QR of a printed card opens (ExamCardController, StaffCardController). No login, no outside files; the same facts as the card,
     nothing more. $title, $card (label => value, null = not valid), $match and $refused: the line under a valid and under an invalid card. --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>{{ $title }}</title>
<style>
    * { box-sizing: border-box; }
    body { font-family: 'Segoe UI', Tahoma, 'Noto Naskh Arabic', sans-serif; background: #f5f7fa; color: #111827; margin: 0; padding: 16px 12px; line-height: 1.6; }
    main { max-width: 520px; margin: 0 auto; background: #fff; border: 1px solid #e3e8ef; border-radius: 12px; padding: 16px; }
    h1 { font-size: 18px; margin: 0 0 12px; padding-bottom: 10px; border-bottom: 3px double #c9d1dc; }
    .state { border-radius: 8px; padding: 12px; font-weight: 600; font-size: 17px; }
    .ok { background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0; }
    .bad { background: #fff1f2; color: #9f1239; border: 1px solid #fecdd3; }
    table { width: 100%; border-collapse: collapse; margin-top: 10px; }
    th, td { text-align: right; padding: 9px 4px; border-bottom: 1px solid #e9edf3; vertical-align: top; }
    tr:last-child > * { border-bottom: 0; }
    th { width: 38%; color: #4b5565; font-weight: 500; }
    td { font-weight: 600; }
</style>
</head>
<body>
<main>
    <h1>{{ $instituteName }}</h1>
    @if ($card)
        <div class="state ok">البطاقة صحيحة</div>
        <table>
            @foreach ($card as $label => $value)
                <tr><th scope="row">{{ $label }}</th><td>{{ $value }}</td></tr>
            @endforeach
        </table>
        <p>{{ $match }}</p>
    @else
        <div class="state bad">البطاقة غير صالحة</div>
        <p>{{ $refused }}</p>
    @endif
</main>
</body>
</html>
