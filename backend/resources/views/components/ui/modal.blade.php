@props([
    'title' => null,
    'subtitle' => null,
    'maxWidth' => 'max-w-lg',
    'close' => null,
])

<div class="ui-modal-overlay" @if ($close) wire:keydown.escape.window="{{ $close }}" @endif>
    <div
        {{ $attributes->class(['ui-modal w-full', $maxWidth]) }}
        role="dialog"
        aria-modal="true"
        @if (filled($title)) aria-label="{{ $title }}" @endif
    >
        @if (filled($title) || isset($header))
            <div class="ui-modal-header">
                <div class="min-w-0">
                    @if (isset($header))
                        {{ $header }}
                    @else
                        <h3 class="text-base font-semibold text-[color:var(--ink)]">{{ $title }}</h3>
                        @if (filled($subtitle))
                            <p class="mt-0.5 text-xs text-[color:var(--ink-3)]">{{ $subtitle }}</p>
                        @endif
                    @endif
                </div>
                @if (filled($close))
                    <button type="button" class="ui-icon-btn" wire:click="{{ $close }}" aria-label="Close">
                        <x-ui.icon name="x" class="h-4 w-4" />
                    </button>
                @endif
            </div>
        @endif

        <div class="ui-modal-body">{{ $slot }}</div>

        @isset($footer)
            <div class="ui-modal-footer">{{ $footer }}</div>
        @endisset
    </div>
</div>
