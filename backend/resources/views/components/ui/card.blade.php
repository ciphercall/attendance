@props([
    'title' => null,
    'subtitle' => null,
    'icon' => null,
    'bodyClass' => '',
    'footerClass' => '',
])

<section {{ $attributes->class('ui-card') }}>
    @if (filled($title) || filled($subtitle) || isset($header))
        <header class="ui-card-header">
            @if (isset($header))
                {{ $header }}
            @else
                <div class="min-w-0">
                    @if (filled($title))
                        <h3 class="ui-card-title">
                            @if (filled($icon))<x-ui.icon :name="$icon" class="h-4 w-4 text-[color:var(--brand)]" />@endif
                            {{ $title }}
                        </h3>
                    @endif
                    @if (filled($subtitle))
                        <p class="ui-card-subtitle">{{ $subtitle }}</p>
                    @endif
                </div>
                @isset($actions)
                    <div class="flex flex-wrap items-center gap-2">{{ $actions }}</div>
                @endisset
            @endif
        </header>
    @endif

    <div @class(['ui-card-body', $bodyClass])>{{ $slot }}</div>

    @isset($footer)
        <footer @class(['ui-card-footer', $footerClass])>{{ $footer }}</footer>
    @endisset
</section>
