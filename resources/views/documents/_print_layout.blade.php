{{-- A page printed from the system without a serial: teachers' sheets, reports, rollover, assessment rules. $p: title, landscape, header
     (AdminSettingsService::letterhead), signatories, printed_by, printed_at, pdf (rendered by mPDF: no button, page numbers from mPDF).
     A page fills @section('body') with tables of the shared classes (ctx, grid, num, center). --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<title>{{ $p['title'] }}</title>
@include('documents._style')
<style>
    @page { size: A4 {{ $p['landscape'] ? 'landscape' : 'portrait' }}; margin: 10mm 12mm; }
    body { max-width: {{ $p['landscape'] ? '273mm' : '186mm' }}; margin: 0 auto; }
    h2 { font-size: 11pt; font-weight: 700; color: #075985; margin: 12px 0 3px; padding-right: 6px; border-right: 3px solid #0ea5e9; line-height: 1.4; page-break-after: avoid; }
    h3 { font-size: 10pt; font-weight: 600; color: #0c4a6e; margin: 8px 0 2px; page-break-after: avoid; }
    thead { display: table-header-group; }
    tr { page-break-inside: avoid; }
    .page-break { page-break-before: always; }
    .noprint { text-align: center; margin: 10px 0; }
    .noprint button { font: inherit; padding: 5px 20px; cursor: pointer; }
    @page { @bottom-center { content: "صفحة " counter(page) " من " counter(pages); font: 8pt 'IBM Plex Sans Arabic', sans-serif; color: #64748b; } }
    @media print { .noprint { display: none; } }
</style>
</head>
<body>
@if ($p['pdf'] ?? false)
<htmlpagefooter name="pages"><div style="text-align: center; font-size: 8pt; color: #64748b;">صفحة {PAGENO} من {nbpg}</div></htmlpagefooter>
<sethtmlpagefooter name="pages" value="on" />
@else
<div class="noprint"><button type="button" onclick="window.print()">طباعة</button></div>
@endif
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
