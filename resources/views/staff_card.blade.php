{{-- Identity card of a teacher or an employee (StaffCardController), A6 with the look of the student card. The bar above it is for the screen only. --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{{ $title }} - {{ $name }}</title>
<link href="{{ asset('css/fonts.css') }}" rel="stylesheet">
@include('documents._scoped_css')
<style>
    @page { size: 105mm 148mm; margin: 0; }
    body { margin: 0; }
    .house-sheet.id-card .id-foot .qr img { width: 25mm; height: 25mm; }
    .noprint { max-width: 105mm; margin: 0 auto; padding: 12px 4mm; font: 14px/1.6 'IBM Plex Sans Arabic', 'Segoe UI', Tahoma, sans-serif; color: #0f172a; }
    .noprint form { margin-bottom: 10px; }
    .noprint label { display: block; margin-bottom: 4px; }
    .noprint input { font: inherit; max-width: 100%; }
    .noprint button { font: inherit; padding: 5px 20px; cursor: pointer; }
    .noprint [role=alert] { color: #b42318; margin: 4px 0 0; }
    @media print { .noprint { display: none; } }
</style>
</head>
<body>
<div class="noprint">
    @if ($photoUrl)
        <form method="post" action="{{ $photoUrl }}" enctype="multipart/form-data">
            @csrf
            <label for="photo">{{ $photo ? 'تغيير الصورة' : 'إضافة الصورة' }}</label>
            <input id="photo" name="photo" type="file" accept="image/jpeg,image/png" required>
            <p role="alert" id="photo-error">{{ $errors->first('photo') }}</p>
        </form>
    @endif
    <button type="button" onclick="window.print()">طباعة</button>
</div>
<div class="house-sheet id-card">
    <div class="id-frame">
        <table class="id-head">
            <tr>
                <td style="width: 17mm;"><img src="{{ asset('images/document-logo.png') }}" alt="الشعار"></td>
                <td>
                    <div>{{ $letterhead['gov'] }} - {{ $letterhead['ministry'] }}</div>
                    <div>{{ $letterhead['department'] }}</div>
                    <div class="inst">{{ $letterhead['institute'] }}</div>
                    <div>جهة العمل: {{ $workplace }}</div>
                </td>
            </tr>
        </table>
        <div class="id-title">{{ $title }}</div>
        <div class="id-name">{{ $name }}</div>
        <table>
            <tr>
                <td class="id-photo">@if ($photo)<img src="{{ $photo }}" alt="صورة صاحب البطاقة">@else<div class="none">الصورة</div>@endif</td>
                <td style="vertical-align: top; padding: 0 0 0 3mm;">
                    <table class="id-facts">
                        @foreach ($facts + ['رقم الهوية' => $identity] as $label => $value)
                            <tr><td>{{ $label }}</td><td>@if (preg_match('/\p{Arabic}/u', (string) $value)){{ $value }}@else<span class="num">{{ $value ?: '—' }}</span>@endif</td></tr>
                        @endforeach
                    </table>
                </td>
            </tr>
        </table>
        <div class="id-foot">
            <table style="table-layout: fixed;">
                <tr>
                    <td>توقيع صاحب البطاقة<div class="hand"></div></td>
                    <td>الاعتماد والختم<div class="hand"></div></td>
                    <td class="qr">
                        @if ($qr)<img src="{{ $qr }}" alt="رمز التحقق">@endif
                        <div style="font-size: 6.5pt;">صدرت في <span class="num">{{ now()->format('Y-m-d') }}</span></div>
                    </td>
                </tr>
            </table>
            <p class="id-note">لا يستعمل البطاقة غير صاحبها. من فقدها يبلغ الإدارة. للتحقق منها امسح الرمز.</p>
        </div>
    </div>
</div>
@if ($photoUrl)
<script>
// The browser reduces the picture and turns it upright before sending: a phone picture is large, and its turn is lost with the camera data.
document.getElementById('photo').addEventListener('change', async (event) => {
    const input = event.target, error = document.getElementById('photo-error');
    if (!input.files[0]) return;
    error.textContent = '';
    try {
        const image = new Image();
        image.src = URL.createObjectURL(input.files[0]);
        await image.decode();
        const scale = Math.min(1, 1000 / Math.max(image.naturalWidth, image.naturalHeight));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(image.naturalWidth * scale);
        canvas.height = Math.round(image.naturalHeight * scale);
        const pen = canvas.getContext('2d');
        pen.fillStyle = '#ffffff';
        pen.fillRect(0, 0, canvas.width, canvas.height);
        pen.drawImage(image, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise((done) => canvas.toBlob(done, 'image/jpeg', 0.9));
        const files = new DataTransfer();
        files.items.add(new File([blob], 'photo.jpg', { type: 'image/jpeg' }));
        input.files = files.files;
        input.form.submit();
    } catch (e) {
        input.value = '';
        error.textContent = 'تعذرت قراءة الصورة. اختر صورة JPG أو PNG.';
    }
});
</script>
@endif
</body>
</html>
