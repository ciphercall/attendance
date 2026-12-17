@props([
    'label',
    'value' => null,
    'meta' => null,
    'icon' => null,
    'accent' => 'brand',
    'trend' => null,
    'trendLabel' => null,
])

@php
    $accentClass = match ($accent) {
        'emerald' => 'ui-accent-emerald',
        'violet' => 'ui-accent-violet',
        'amber' => 'ui-accent-amber',
        'rose' => 'ui-accent-rose',
        'cyan' => 'ui-accent-cyan',
        default => 'ui-accent-brand',
    };
    $trendUp = is_numeric($trend) ? (float) $trend >= 0 : $trend === 'up';
@endphp

<article {{ $attributes->class('ui-stat-card') }}>
    <div class="flex items-start justify-between gap-2">
        <div class="min-w-0">
            <p class="ui-stat-label">{{ $label }}</p>
            <p class="ui-stat-value">{{ $value ?? $slot }}</p>
        </div>
        @if (filled($icon))
            <span class="ui-stat-icon {{ $accentClass }}">
                <x-ui.icon :name="$icon" class="h-5 w-5" />
            </span>
        @endif
    </div>

    @if (filled($meta) || filled($trend))
        <div class="mt-1.5 flex flex-wrap items-center gap-2">
            @if (filled($trend))
                <span class="ui-badge {{ $trendUp ? 'ui-badge-success' : 'ui-badge-danger' }}">
                    <x-ui.icon :name="$trendUp ? 'trending-up' : 'trending-down'" class="h-3 w-3" />
                    {{ is_numeric($trend) && (float) $trend > 0 ? '+' : '' }}{{ $trend }}
                </span>
            @endif
            @if (filled($meta))
                <p class="ui-stat-meta !mt-0">{{ $meta }}</p>
            @endif
            @if (filled($trendLabel))
                <p class="ui-stat-meta !mt-0">{{ $trendLabel }}</p>
            @endif
        </div>
    @endif

    @isset($footer)
        <div class="mt-2">{{ $footer }}</div>
    @endisset
</article>
