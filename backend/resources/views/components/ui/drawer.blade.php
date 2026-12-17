@props([
    'title' => null,
    'subtitle' => null,
    'close' => 'closeDrawer',
    'wide' => false,
])

<div class="ui-drawer-overlay" @click.self="$wire.{{ $close }}()" wire:keydown.escape.window="{{ $close }}">
    <div @class(['ui-drawer', 'ui-drawer--wide' => $wide]) role="dialog" aria-modal="true">
        <div class="ui-drawer-header">
            <div class="min-w-0">
                @if (isset($header))
                    {{ $header }}
                @else
                    <h2 class="text-base font-semibold text-[color:var(--ink)]">{{ $title }}</h2>
                    @if (filled($subtitle))
                        <p class="mt-0.5 text-xs text-[color:var(--ink-3)]">{{ $subtitle }}</p>
                    @endif
                @endif
            </div>
            <button type="button" class="ui-icon-btn" wire:click="{{ $close }}" aria-label="Close panel">
                <x-ui.icon name="x" class="h-4 w-4" />
            </button>
        </div>

        <div class="ui-drawer-body">{{ $slot }}</div>

        @isset($footer)
            <div class="ui-drawer-footer">{{ $footer }}</div>
        @endisset
    </div>
</div>
