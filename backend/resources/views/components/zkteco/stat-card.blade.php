@props([
    'label',
    'value' => null,
    'meta' => null,
    'iconHtml' => null,
    'icon' => null,
    'accent' => null,
    'trend' => null,
])

@php
    $accentKey = match ($accent) {
        'brand' => 'brand',
        'emerald' => 'emerald',
        'violet' => 'violet',
        'amber' => 'amber',
        'rose' => 'rose',
        'cyan' => 'cyan',
        default => 'brand',
    };
@endphp

<article {{ $attributes->class('ui-stat-card') }}>
    <div class="flex items-start justify-between gap-2">
        <div class="min-w-0">
            <p class="ui-stat-label">{{ $label }}</p>
            <p class="ui-stat-value">{{ $value ?? $slot }}</p>
        </div>

        @if (filled($iconHtml) || filled($icon) || isset($icon))
            <span @class(['ui-stat-icon', 'zk-stat-icon-'.$accentKey])>
                @if (filled($iconHtml))
                    {!! $iconHtml !!}
                @elseif (filled($icon))
                    <x-ui.icon :name="$icon" class="h-5 w-5" />
                @else
                    {{ $icon }}
                @endif
            </span>
        @endif
    </div>

    @if (filled($meta) || filled($trend))
        <div class="mt-1.5 flex flex-wrap items-center gap-2">
            @if (filled($trend))
                <x-ui.badge :variant="is_numeric($trend) && (float) $trend < 0 ? 'danger' : 'success'">{{ $trend }}</x-ui.badge>
            @endif
            @if (filled($meta))
                <p class="ui-stat-meta !mt-0">{{ $meta }}</p>
            @endif
        </div>
    @endif
</article>
