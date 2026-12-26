@if ($rows->hasPages())
    <div class="pager">
        @if ($rows->previousPageUrl())<a href="{{ $rows->previousPageUrl() }}">السابق</a>@else<span></span>@endif
        <span class="small">صفحة {{ $rows->currentPage() }} من {{ $rows->lastPage() }}</span>
        @if ($rows->nextPageUrl())<a href="{{ $rows->nextPageUrl() }}">التالي</a>@else<span></span>@endif
    </div>
@endif
