@props([
    'label' => '',
    'placeholder' => '',
    'searchWireModel' => '',
    'disabled' => false,
    'showClear' => false,
    'clearAction' => null,
    'minSearchLength' => 0,
    'helperText' => null,
    'hasOptions' => true,
    'clientSideSearch' => false,
    'openAction' => null,
    'initialSearch' => '',
    'wireSyncOnInput' => false,
    'showSearchHint' => true,
    'noMatchesText' => null,
])

@php
    $useClientSearch = $clientSideSearch && $searchWireModel !== '';
    $syncOnInput = $useClientSearch && $wireSyncOnInput && $searchWireModel !== '';
@endphp

<div
    class="relative"
    x-data="{
        open: false,
        search: @js($initialSearch),
        wireSyncTimer: null,
        matchesSearch(text) {
            const needle = (this.search || '').trim().toLowerCase();
            if (needle === '') {
                return true;
            }
            return String(text || '').toLowerCase().includes(needle);
        },
        noMatches() {
            // Reference the search text so this re-evaluates while typing.
            const needle = this.search;
            const list = this.$refs.list;
            if (!list) {
                return false;
            }
            return ![...list.querySelectorAll('li:not([data-empty])')]
                .some((item) => item.style.display !== 'none' && !item.hidden);
        },
        syncSearchToWire() {
            @if ($useClientSearch)
                $wire.set(@js($searchWireModel), this.search ?? '');
            @endif
        },
        scheduleWireSync() {
            @if ($syncOnInput)
                clearTimeout(this.wireSyncTimer);
                this.wireSyncTimer = setTimeout(() => this.syncSearchToWire(), 300);
            @endif
        },
        handleFocus() {
            this.open = true;
            @if ($openAction)
                $wire.{{ $openAction }}();
            @endif
        },
        handleClear() {
            this.search = '';
            this.syncSearchToWire();
            @if ($clearAction)
                $wire.{{ $clearAction }}();
            @endif
        },
    }"
    @if ($useClientSearch && $searchWireModel !== '')
        x-effect="search = $wire.{{ $searchWireModel }} ?? ''"
    @endif
    @click.outside="open = false"
>
    @if ($label !== '')
        <label class="ui-label !mb-1">{{ $label }}</label>
    @endif

    <div class="relative">
        @if ($useClientSearch)
            <input
                x-model="search"
                type="text"
                placeholder="{{ $placeholder }}"
                @class([
                    'ui-input w-full',
                    'pr-9' => $showClear && $clearAction,
                ])
                @disabled($disabled)
                @focus="handleFocus()"
                @input="open = true; scheduleWireSync()"
                autocomplete="off"
            >
        @else
            <input
                wire:model.live.debounce.400ms="{{ $searchWireModel }}"
                type="text"
                placeholder="{{ $placeholder }}"
                @class([
                    'ui-input w-full',
                    'pr-9' => $showClear && $clearAction,
                ])
                @disabled($disabled)
                @focus="handleFocus()"
                @input="open = true"
                autocomplete="off"
            >
        @endif

        @if ($showClear && $clearAction)
            <button
                type="button"
                @click.stop="handleClear()"
                aria-label="Clear"
                class="absolute inset-y-0 right-0 flex items-center pr-2.5 text-[color:var(--ink-3)] transition hover:text-[color:var(--ink)]"
            >
                <x-ui.icon name="x" class="h-4 w-4" />
            </button>
        @endif
    </div>

    @if ($helperText)
        <p class="ui-hint">{{ $helperText }}</p>
    @elseif ($minSearchLength > 0 && ! $useClientSearch)
        <p class="ui-hint">Type at least {{ $minSearchLength }} characters to search.</p>
    @elseif ($useClientSearch && $showSearchHint)
        <p class="ui-hint">Click to browse or type to narrow.</p>
    @endif

    @if ($hasOptions)
        <ul x-ref="list" x-show="open" x-cloak class="ui-dropdown mt-1 max-h-56 w-full overflow-y-auto">
            {{ $slot }}
            @if ($noMatchesText)
                <li data-empty x-show="noMatches()" x-cloak class="px-3 py-2 text-xs text-[color:var(--ink-3)]">{{ $noMatchesText }}</li>
            @endif
        </ul>
    @endif
</div>
