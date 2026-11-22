{{-- The logo as a data URI (App\Support\DocumentLogo), so an archived document needs no outside file. --}}
@if (\App\Support\DocumentLogo::dataUri() !== '')<img src="{{ \App\Support\DocumentLogo::dataUri() }}" alt="الشعار" class="{{ $class ?? '' }}">@endif
