@props([
    'variant' => 'neutral',
    'dot' => false,
])

@php
    $classes = match ($variant) {
        'success' => 'ui-badge-success',
        'warning' => 'ui-badge-warning',
        'danger' => 'ui-badge-danger',
        'info' => 'ui-badge-info',
        'brand' => 'ui-badge-brand',
        default => 'ui-badge-neutral',
    };
@endphp

<span {{ $attributes->class($classes) }}>
    @if ($dot)<span class="ui-badge-dot" aria-hidden="true"></span>@endif
    {{ $slot }}
</span>
