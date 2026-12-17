@props(['column', 'label'])

@php
    $direction = $this->sortDirection($column);
@endphp

<th scope="col" aria-sort="{{ $direction === 'asc' ? 'ascending' : ($direction === 'desc' ? 'descending' : 'none') }}">
    <button
        type="button"
        class="inline-flex items-center gap-1 hover:text-slate-700 dark:hover:text-slate-200"
        wire:click="sortBy('{{ $column }}')"
    >
        {{ $label }}
        @if ($direction === 'asc')
            <svg class="h-3 w-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 15l7-7 7 7" />
            </svg>
        @elseif ($direction === 'desc')
            <svg class="h-3 w-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M19 9l-7 7-7-7" />
            </svg>
        @endif
    </button>
</th>