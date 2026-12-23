{{-- Shared look of the official documents and the operational sheets: IBM Plex Sans Arabic, sky-blue accents, numbers left to right.
     Tables only (no flex/grid) so mPDF and the browser print the same page. --}}
{{-- absolute: an issued document is opened from a blob: address, where a relative link does not resolve --}}
<link href="{{ asset('css/fonts.css') }}" rel="stylesheet">
<style>
@include('documents._css')
</style>
