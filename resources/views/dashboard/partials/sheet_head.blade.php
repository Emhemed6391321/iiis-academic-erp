{{-- Head of a printed sheet of the dashboard, the same as documents._header: state and department, logo, institute and branch, then the title.
     $title, $branch and the values of $meta are Alpine expressions; $branch may be empty.
     The logo is a public copy of resources/documents/logo.png: as a data URI it would add 80 KB to every page load for each sheet. --}}
@php($letterhead = \App\Services\AdminSettingsService::letterhead())
<table class="doc-head">
    <tr>
        <td style="width: 36%;" class="center">
            <div class="gov">{{ $letterhead['gov'] }}</div>
            <div class="gov">{{ $letterhead['ministry'] }}</div>
            <div class="gov">{{ $letterhead['department'] }}</div>
        </td>
        <td style="width: 24%;" class="center"><img src="{{ asset('images/document-logo.png') }}" alt="الشعار"></td>
        <td style="width: 40%;" class="center">
            <div class="inst">{{ $letterhead['institute'] }}</div>
            @if (! empty($branch))
                <div class="gov" x-text="{{ $branch }}"></div>
            @endif
            @foreach ($meta ?? [] as $label => $value)
                <div class="meta"><b>{{ $label }}:</b> <span class="num" x-text="String(({{ $value }}) ?? '').replace(/م$/, '')"></span></div>
            @endforeach
        </td>
    </tr>
</table>
<div class="rule"></div>
<div class="rule-thin"></div>
<div class="title"><span x-text="{{ $title }}"></span></div>
