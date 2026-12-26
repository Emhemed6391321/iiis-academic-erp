@php($dManage = auth()->user()->hasPermission('digital_books.manage'))
@if (\App\Models\DigitalBook::seesAll(auth()->user()))
<nav class="t-nav" aria-label="المكتبة الرقمية">
    @foreach (array_filter([['home', '/digital-books', 'الوثائق'], $dManage ? ['categories', '/digital-books/categories', 'التصنيفات'] : null, ['usage', '/digital-books/usage', 'الاستخدام']]) as [$dKey, $dHref, $dLabel])
        <a href="{{ $dHref }}" @if (($active ?? 'home') === $dKey) aria-current="page" @endif>{{ $dLabel }}</a>
    @endforeach
</nav>
@endif
