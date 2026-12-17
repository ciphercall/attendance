@props([
    'name' => '',
    'size' => 'md',
])

@php
    $initials = collect(explode(' ', trim((string) $name)))
        ->filter()
        ->take(2)
        ->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))
        ->implode('');
    $sizeClass = match ($size) {
        'sm' => 'ui-avatar-sm',
        'lg' => 'ui-avatar-lg',
        default => '',
    };
@endphp

<span {{ $attributes->class(['ui-avatar', $sizeClass]) }} aria-hidden="true">{{ $initials ?: '?' }}</span>
