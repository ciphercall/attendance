@props([
    'href' => null,
    'icon' => null,
    'danger' => false,
    'wireClick' => null,
])

@php
    $classes = 'ui-dropdown-item'.($danger ? ' ui-dropdown-item-danger' : '');
@endphp

@if ($href)
    <a href="{{ $href }}" {{ $attributes->class($classes) }} role="menuitem">
        @if ($icon)<x-ui.icon :name="$icon" class="h-4 w-4 shrink-0" />@endif
        <span>{{ $slot }}</span>
    </a>
@else
    <button type="button" @if ($wireClick) wire:click="{{ $wireClick }}" @endif {{ $attributes->class($classes) }} role="menuitem">
        @if ($icon)<x-ui.icon :name="$icon" class="h-4 w-4 shrink-0" />@endif
        <span>{{ $slot }}</span>
    </button>
@endif
