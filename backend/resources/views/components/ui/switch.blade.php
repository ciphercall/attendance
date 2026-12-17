@props([
    'on' => false,
    'click' => null,
    'label' => null,
])

<button
    type="button"
    @class(['ui-switch', 'is-on' => (bool) $on])
    @if (filled($click)) wire:click="{{ $click }}" @endif
    role="switch"
    aria-checked="{{ $on ? 'true' : 'false' }}"
    @if (filled($label)) aria-label="{{ $label }}" @endif
></button>
