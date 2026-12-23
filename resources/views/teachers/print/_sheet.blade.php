{{-- 010: printed sheets of the department. $p comes from App\Services\Teachers\TeacherSheet::payload(); a sheet fills @section('body') with
     tables of the shared classes (ctx, grid, num, center). Same header, logo, colours and signatures as the institute's other sheets. --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<title>{{ $p['title'] }}</title>
@include('documents._style')
<style>
    @page { size: A4 {{ $p['landscape'] ? 'landscape' : 'portrait' }}; margin: 10mm 12mm; }
    body { max-width: {{ $p['landscape'] ? '273mm' : '186mm' }}; margin: 0 auto; }
    h2 { font-size: 11pt; font-weight: 600; color: #075985; margin: 10px 0 2px; }
    thead { display: table-header-group; }
    tr { page-break-inside: avoid; }
    .page-break { page-break-before: always; }
    .noprint { text-align: center; margin: 10px 0; }
    .noprint button { font: inherit; padding: 5px 20px; cursor: pointer; }
    @media print { .noprint { display: none; } }
</style>
</head>
<body>
<div class="noprint"><button type="button" onclick="window.print()">طباعة</button></div>
@include('documents._header')
<div class="title"><span>{{ $p['title'] }}</span></div>
@yield('body')
@if ($p['signatories'])
<table class="sign" style="margin-top: 16px;">
    <tr>
        @foreach ($p['signatories'] as $signatory)
            <td class="center" data-signature="1">
                <div class="who">{{ $signatory['title'] }}</div>
                <div class="name">{{ $signatory['name'] }}</div>
                <div class="line"></div>
            </td>
        @endforeach
    </tr>
</table>
@endif
<div class="muted doc-foot" style="padding-top: 6px;">طُبعت بواسطة: {{ $p['printed_by'] }} - <span class="num">{{ $p['printed_at'] }}</span></div>
</body>
</html>
