@props([
    'variant' => 'neutral',
    'dot' => true,
])

@php
    $variantClasses = [
        'success' => 'zk-status-chip-success',
        'warning' => 'zk-status-chip-warning',
        'danger' => 'zk-status-chip-danger',
        'info' => 'zk-status-chip-info',
        'neutral' => 'zk-status-chip-neutral',
    ];

    $variantClass = $variantClasses[$variant] ?? $variantClasses['neutral'];
@endphp

<span {{ $attributes->class("zk-status-chip {$variantClass}") }}>
    @if ($dot)
        <span class="zk-status-chip-dot" aria-hidden="true"></span>
    @endif
    <span>{{ $slot }}</span>
</span>
