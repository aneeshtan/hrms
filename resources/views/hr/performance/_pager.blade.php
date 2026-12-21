{{-- Previous and next links under a paged HR list. Expects $rows, a length-aware paginator. Used by performance, hiring and travel. --}}
@if ($rows->lastPage() > 1)
    <nav class="row" style="gap:12px" aria-label="Pages">
        @if ($rows->previousPageUrl())<a href="{{ $rows->previousPageUrl() }}">← Previous</a>@endif
        <span class="meta">Page {{ $rows->currentPage() }} of {{ $rows->lastPage() }}, {{ number_format($rows->total()) }} in all</span>
        @if ($rows->nextPageUrl())<a href="{{ $rows->nextPageUrl() }}">Next →</a>@endif
    </nav>
@endif
