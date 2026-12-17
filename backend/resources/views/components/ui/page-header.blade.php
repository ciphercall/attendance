@props([
    'eyebrow' => null,
    'title',
    'description' => null,
    'back' => null,
    'backLabel' => 'Back',
])

<div {{ $attributes->class('ui-page-header') }}>
    <div class="min-w-0">
        @if (filled($back))
            <a href="{{ $back }}" class="mb-2 inline-flex items-center gap-1 text-xs font-semibold text-[color:var(--ink-3)] hover:text-[color:var(--brand)]">
                <x-ui.icon name="arrow-left" class="h-3.5 w-3.5" />
                {{ $backLabel }}
            </a>
        @endif
        @if (filled($eyebrow))
            <p class="ui-page-eyebrow">{{ $eyebrow }}</p>
        @endif
        <h1 class="ui-page-title">{{ $title }}</h1>
        @if (filled($description))
            <p class="ui-page-subtitle">{{ $description }}</p>
        @endif
    </div>

    @isset($actions)
        <div class="flex flex-wrap items-center gap-2">{{ $actions }}</div>
    @endisset
</div>
