@php($wCentral = auth()->user()->hasGlobalAccessScope() && auth()->user()->hasPermission('warehouse.central'))
<nav class="t-nav" aria-label="المخازن والجرد">
    @foreach (array_filter([['home', '/warehouse', 'الأرصدة'], ['permits', '/warehouse/permits', 'الأذونات'], ['counts', '/warehouse/counts', 'الجرد'], $wCentral ? ['items', '/warehouse/items', 'الأصناف'] : null]) as [$wKey, $wHref, $wLabel])
        <a href="{{ $wHref }}" @if (($active ?? '') === $wKey) aria-current="page" @endif>{{ $wLabel }}</a>
    @endforeach
</nav>
