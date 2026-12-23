{{-- Shared shell of the official documents (feature 006). Tables only (no flex/grid) so mPDF and the browser print the same page. Prints values, never computes. --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<title>{{ $p['doc']['title'] }} {{ $p['doc']['serial'] }}</title>
@include('documents._style')
</head>
<body class="@yield('body_class')">
@if (! empty($p['doc']['preview']))
<div data-preview="1" style="position: fixed; top: 38%; left: 0; right: 0; text-align: center; font-size: 96pt; font-weight: bold; color: #d9d9d9; transform: rotate(-30deg);">معاينة</div>
@endif
@section('sheet')
@include('documents._logo', ['class' => 'watermark'])
@include('documents._header')
<div class="title"><span>{{ $p['doc']['title'] }}</span></div>
@yield('body')
@include('documents._signatures')
@show
</body>
</html>
