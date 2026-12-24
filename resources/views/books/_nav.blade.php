{{-- The store's tabs, each shown to those who may open it. --}}
@php
    $bUser = auth()->user();
    $bCentral = $bUser->hasGlobalAccessScope() && $bUser->hasPermission('books.central');
    $bTabs = array_filter([
        ['home', '/books', 'الأرصدة', true],
        ['issues', '/books/issues', 'أذونات الصرف', true],
        ['students', '/books/students', 'التسليم للطلبة', $bUser->hasPermission('books.branch')],
        ['count', '/books/count', 'الجرد', $bCentral || $bUser->hasPermission('books.branch')],
        ['reports', '/books/reports', 'التقارير', true],
        ['supply', '/books/supply', 'التوريد', $bCentral],
        ['titles', '/books/titles', 'قائمة الكتب', $bCentral],
    ], fn ($tab) => $tab[3]);
@endphp
<nav class="t-nav" aria-label="مخزن الكتب المدرسية">
    @foreach ($bTabs as [$bKey, $bHref, $bLabel])
        <a href="{{ $bHref }}" @if (($active ?? '') === $bKey) aria-current="page" @endif>{{ $bLabel }}</a>
    @endforeach
</nav>
