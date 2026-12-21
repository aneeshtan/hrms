{{-- Previous and next links under a paginated HR list. Expects $rows, a paginator. --}}
@if ($rows->hasPages())
    <nav class="row" aria-label="Pages" style="gap:6px;align-items:center;margin-top:8px">
        @if ($rows->previousPageUrl())<a href="{{ $rows->previousPageUrl() }}" class="pill pill-gray">Previous</a>@endif
        <span class="meta">Page {{ $rows->currentPage() }} of {{ $rows->lastPage() }}, {{ $rows->total() }} in all</span>
        @if ($rows->nextPageUrl())<a href="{{ $rows->nextPageUrl() }}" class="pill pill-gray">Next</a>@endif
    </nav>
@endif
