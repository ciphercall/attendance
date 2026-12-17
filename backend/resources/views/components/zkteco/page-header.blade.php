@props([
    'title',
    'description' => null,
    'eyebrow' => null,
])

<div {{ $attributes->class('ui-page-header') }}>
    <div class="min-w-0">
        @if (filled($eyebrow))
            <p class="ui-page-eyebrow">{{ $eyebrow }}</p>
        @endif
        <h1 class="ui-page-title">{{ $title }}</h1>
        @if (filled($description))
            <p class="ui-page-subtitle">{{ $description }}</p>
        @endif
    </div>
    @if (isset($actions))
        <div class="flex flex-wrap items-center gap-2">
            {{ $actions }}
        </div>
    @endif
</div>
