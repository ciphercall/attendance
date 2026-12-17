@props([
    'title' => 'Map',
    'subtitle' => null,
])

<div {{ $attributes->class('ui-map-toolbar') }}>
    <div class="min-w-0">
        <p class="text-xs font-semibold text-[color:var(--ink)]">{{ $title }}</p>
        @if (filled($subtitle))
            <p class="text-[11px] text-[color:var(--ink-3)]">{{ $subtitle }}</p>
        @endif
    </div>
    @isset($actions)
        <div class="flex flex-wrap items-center gap-1.5">{{ $actions }}</div>
    @endisset
</div>
