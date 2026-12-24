@if ($rows->hasPages())
<div class="pager">
    @if ($rows->previousPageUrl())<a class="btn sec sm" href="{{ $rows->previousPageUrl() }}">السابق</a>@else<span></span>@endif
    <span class="small">صفحة {{ $rows->currentPage() }} من {{ $rows->lastPage() }}</span>
    @if ($rows->nextPageUrl())<a class="btn sec sm" href="{{ $rows->nextPageUrl() }}">التالي</a>@else<span></span>@endif
</div>
@endif
