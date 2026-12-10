{{-- Numbered pagination for one dashboard table. Links keep the other
     tables' page numbers (withQueryString in DashboardController). --}}
@if($paginator->hasPages())
    @php
        $current = $paginator->currentPage();
        $last = $paginator->lastPage();
        $window = range(max(1, $current - 2), min($last, $current + 2));
    @endphp
    <nav class="pagination" aria-label="التنقل بين الصفحات">
        @if($paginator->onFirstPage())
            <span class="disabled">السابق</span>
        @else
            <a href="{{ $paginator->previousPageUrl() }}" rel="prev">السابق</a>
        @endif

        <span class="pages">
            @if($window[0] > 1)
                <a href="{{ $paginator->url(1) }}">1</a>
                @if($window[0] > 2)<span>…</span>@endif
            @endif

            @foreach($window as $page)
                @if($page === $current)
                    <span class="current" aria-current="page">{{ $page }}</span>
                @else
                    <a href="{{ $paginator->url($page) }}">{{ $page }}</a>
                @endif
            @endforeach

            @if(end($window) < $last)
                @if(end($window) < $last - 1)<span>…</span>@endif
                <a href="{{ $paginator->url($last) }}">{{ $last }}</a>
            @endif
        </span>

        @if($paginator->hasMorePages())
            <a href="{{ $paginator->nextPageUrl() }}" rel="next">التالي</a>
        @else
            <span class="disabled">التالي</span>
        @endif

        <span class="summary">صفحة {{ $current }} من {{ $last }} ({{ $paginator->total() }} سجل)</span>
    </nav>
@endif
