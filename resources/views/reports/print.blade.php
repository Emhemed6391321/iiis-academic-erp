{{-- 008 US8: printable / PDF source of a report. Tables only (no flex / grid) so mPDF renders it; no external asset. --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<title>{{ $title }}</title>
<style>
    @page { size: A4 {{ $landscape ? 'landscape' : 'portrait' }}; margin: 12mm; }
    body { font-family: dejavusans, Tahoma, Arial, sans-serif; font-size: 11px; color: #111; direction: rtl; }
    h1 { font-size: 15px; text-align: center; margin: 0 0 2px; }
    h2 { font-size: 13px; text-align: center; margin: 0 0 8px; }
    table.meta { width: 100%; margin-bottom: 8px; border-collapse: collapse; }
    table.meta td { padding: 1px 4px; font-size: 10px; color: #333; }
    table.data { width: 100%; border-collapse: collapse; }
    table.data th, table.data td { border: 1px solid #444; padding: 3px 5px; text-align: right; }
    table.data th { background: #e8ebf2; font-weight: bold; }
    table.data tfoot td { font-weight: bold; background: #f3f4f8; }
    ul.notes { margin: 8px 0 0; padding-right: 16px; font-size: 10px; color: #333; }
    .noprint { margin: 8px 0; text-align: center; }
    @media print { .noprint { display: none; } }
</style>
</head>
<body>
@if($forPdf)
<htmlpagefooter name="repfoot"><table width="100%" style="font-size:9px;color:#555"><tr><td style="text-align:right">{{ $footer }}</td><td style="text-align:left">صفحة {PAGENO} من {nbpg}</td></tr></htmlpagefooter>
<sethtmlpagefooter name="repfoot" value="on" />
@else
<div class="noprint"><button type="button" onclick="window.print()">طباعة</button></div>
@endif
<h1>الإدارة العامة للمعاهد الدينية</h1>
<h2>{{ $title }}</h2>
<table class="meta">
    @foreach(array_slice($meta, 1) as $line)
        <tr><td>{{ $line }}</td></tr>
    @endforeach
</table>
<table class="data">
    <thead><tr>@foreach($header as $h)<th>{{ $h }}</th>@endforeach</tr></thead>
    <tbody>
        @forelse($rows as $row)
            <tr>@foreach($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>
        @empty
            <tr><td colspan="{{ max(1, count($header)) }}" style="text-align:center">لا توجد بيانات مطابقة للمرشحات.</td></tr>
        @endforelse
    </tbody>
    @if($totals)
        <tfoot><tr>@foreach($totals as $cell)<td>{{ $cell }}</td>@endforeach</tr></tfoot>
    @endif
</table>
@if(count($notes))
    <ul class="notes">@foreach($notes as $n)<li>{{ $n }}</li>@endforeach</ul>
@endif
</body>
</html>
