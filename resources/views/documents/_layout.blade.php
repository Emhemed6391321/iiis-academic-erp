{{-- Shared shell of the official documents (feature 006). Tables only (no flex/grid) so mPDF and the browser print the same page. Prints values, never computes. --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<title>{{ $p['doc']['title'] }} {{ $p['doc']['serial'] }}</title>
<style>
    @page { size: A4; margin: 10mm; }
    body { font-family: {{ config('documents.font_family') }}, 'Segoe UI', Tahoma, sans-serif; font-size: 10pt; direction: rtl; text-align: right; }
    table { width: 100%; border-collapse: collapse; }
    td, th { padding: 2px 5px; }
    .grid td, .grid th { border: 1px solid #444; }
    .grid th { background: #eee; }
    .center { text-align: center; }
    .title { font-size: 13pt; font-weight: bold; margin: 6px 0; }
    .muted { color: #555; font-size: 9pt; }
    .num { text-align: center; direction: ltr; }
</style>
</head>
<body>
@if (! empty($p['doc']['preview']))
<div data-preview="1" style="position: fixed; top: 38%; left: 0; right: 0; text-align: center; font-size: 96pt; font-weight: bold; color: #d9d9d9; transform: rotate(-30deg);">معاينة</div>
@endif
@include('documents._header')
<div class="center title">{{ $p['doc']['title'] }}</div>
@yield('body')
@include('documents._signatures')
</body>
</html>
