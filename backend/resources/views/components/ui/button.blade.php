@props([
    'variant' => 'primary',
    'size' => 'md',
    'href' => null,
    'icon' => null,
    'iconRight' => null,
    'type' => 'button',
])

@php
    $base = match ($variant) {
        'secondary' => 'ui-btn-secondary',
        'outline' => 'ui-btn-outline',
        'danger' => 'ui-btn-danger',
        'success' => 'ui-btn-success',
        'ghost' => 'ui-btn-ghost',
        default => 'ui-btn-primary',
    };
    $sizeClass = match ($size) {
        'xs' => 'ui-btn-xs',
        'sm' => 'ui-btn-sm',
        default => '',
    };
    $classes = trim($base.' '.$sizeClass);
@endphp

@if ($href)
    <a href="{{ $href }}" {{ $attributes->class($classes) }}>
        @if ($icon)<x-ui.icon :name="$icon" class="h-4 w-4 shrink-0" />@endif
        {{ $slot }}
        @if ($iconRight)<x-ui.icon :name="$iconRight" class="h-4 w-4 shrink-0" />@endif
    </a>
@else
    <button type="{{ $type }}" {{ $attributes->class($classes) }}>
        @if ($icon)<x-ui.icon :name="$icon" class="h-4 w-4 shrink-0" />@endif
        {{ $slot }}
        @if ($iconRight)<x-ui.icon :name="$iconRight" class="h-4 w-4 shrink-0" />@endif
    </button>
@endif
