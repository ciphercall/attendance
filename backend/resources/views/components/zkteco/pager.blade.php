@props(['paginator'])

@if ($paginator->hasPages())
    <div class="zk-pager">
        <span>Page {{ $paginator->currentPage() }} of {{ $paginator->lastPage() }} ({{ $paginator->total() }} total)</span>
        <div class="flex flex-wrap items-center gap-1">
            @if ($paginator->onFirstPage())
                <span class="zk-pager-btn zk-pager-btn-disabled">First</span>
                <span class="zk-pager-btn zk-pager-btn-disabled">Prev</span>
            @else
                <button type="button" wire:click="gotoPage(1)" class="zk-pager-btn zk-pager-btn-idle">First</button>
                <button type="button" wire:click="previousPage" class="zk-pager-btn zk-pager-btn-idle">Prev</button>
            @endif

            @foreach ($paginator->getUrlRange(max(1, $paginator->currentPage() - 2), min($paginator->lastPage(), $paginator->currentPage() + 2)) as $page => $url)
                <button type="button" wire:click="gotoPage({{ $page }})"
                    @class([
                        'zk-pager-btn',
                        'zk-pager-btn-active' => $page === $paginator->currentPage(),
                        'zk-pager-btn-idle' => $page !== $paginator->currentPage(),
                    ])>{{ $page }}</button>
            @endforeach

            @if ($paginator->hasMorePages())
                <button type="button" wire:click="nextPage" class="zk-pager-btn zk-pager-btn-idle">Next</button>
                <button type="button" wire:click="gotoPage({{ $paginator->lastPage() }})" class="zk-pager-btn zk-pager-btn-idle">Last</button>
            @else
                <span class="zk-pager-btn zk-pager-btn-disabled">Next</span>
                <span class="zk-pager-btn zk-pager-btn-disabled">Last</span>
            @endif
        </div>
    </div>
@endif
