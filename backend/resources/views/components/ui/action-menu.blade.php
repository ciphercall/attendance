@props([
    'align' => 'right',
    'label' => 'Open actions',
])

<div class="relative inline-block text-left" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.window="open = false">
    <button
        type="button"
        class="ui-icon-btn"
        @click="open = !open"
        :aria-expanded="open"
        aria-haspopup="menu"
        aria-label="{{ $label }}"
    >
        <x-ui.icon name="more-horizontal" class="h-4 w-4" />
    </button>

    <div
        x-show="open"
        x-cloak
        x-transition.opacity.duration.120ms
        @class(['ui-dropdown mt-1', 'left-0' => $align === 'left', 'right-0' => $align !== 'left'])
        role="menu"
        @click="open = false"
    >
        {{ $slot }}
    </div>
</div>
