{{-- Colours, font and text size of the whole system, as saved in «المظهر والخطوط» (App\Services\AppearanceService). Every screen
     includes this once in <head>, before its own styles. Styles then use var(--primary), var(--primary-dark) and var(--app-font-family),
     or the Tailwind names primary and primary-dark (public/js/tailwind-theme.js), never a fixed brand colour. Printed official
     documents do not include it: they keep their approved look. --}}
<link href="/css/fonts.css?v={{ @filemtime(public_path('css/fonts.css')) ?: '1' }}" rel="stylesheet">
<style data-appearance>{!! \App\Services\AppearanceService::css(\App\Services\AppearanceService::current()) !!}</style>
@if(\App\Services\AppearanceService::current()['font'] !== config('appearance.default.font'))
{{-- paper uses the default font; the browser does not wait for a font it first meets while printing --}}
<script>[400, 500, 600, 700].forEach(function (w) { document.fonts.load(w + " 16px 'IBM Plex Sans Arabic'", 'اa'); });</script>
@endif
<style>.font-mono { font-variant-numeric: tabular-nums; }</style>
