@props([
    'label' => '',
    'action' => '',
])

<button
    type="button"
    wire:click="{{ $action }}"
    {{ $attributes->class('report-chip') }}
    title="Remove this filter"
>
    <span>{{ $label }}</span>
    <svg class="h-3 w-3 opacity-70" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
    </svg>
</button>
