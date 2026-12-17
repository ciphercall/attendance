@php
    $items = app(\App\Services\Navigation\NavigationService::class)->flat(auth()->user());
@endphp

<div
    x-data="{
        open: false,
        query: '',
        active: 0,
        items: {{ Js::from($items) }},
        get filtered() {
            const needle = this.query.trim().toLowerCase();
            if (! needle) return this.items.slice(0, 12);
            return this.items
                .filter((item) => (item.label + ' ' + item.section + ' ' + item.description).toLowerCase().includes(needle))
                .slice(0, 12);
        },
        openPalette() {
            this.open = true;
            this.query = '';
            this.active = 0;
            this.$nextTick(() => this.$refs.search?.focus());
        },
        closePalette() {
            this.open = false;
        },
        move(step) {
            if (! this.filtered.length) return;
            this.active = Math.max(0, Math.min(this.filtered.length - 1, this.active + step));
        },
        choose(index) {
            const item = this.filtered[index ?? this.active];
            if (item) window.location.href = item.url;
        }
    }"
    @open-command-palette.window="openPalette()"
    @keydown.window.ctrl.k.prevent="openPalette()"
    @keydown.window.meta.k.prevent="openPalette()"
    @keydown.window.escape="closePalette()"
>
    <div x-show="open" x-cloak class="ui-command-overlay" @click.self="closePalette()" role="dialog" aria-modal="true" aria-label="Command palette">
        <div class="ui-command">
            <input
                type="search"
                class="ui-command-input"
                placeholder="Search pages, reports and settings…"
                x-model="query"
                x-ref="search"
                @input="active = 0"
                @keydown.arrow-down.prevent="move(1)"
                @keydown.arrow-up.prevent="move(-1)"
                @keydown.enter.prevent="choose()"
                aria-label="Search navigation"
            />

            <div class="ui-command-list">
                <template x-if="filtered.length === 0">
                    <p class="px-3 py-6 text-center text-xs text-[color:var(--ink-3)]">No matching page.</p>
                </template>

                <template x-for="(item, index) in filtered" :key="item.url">
                    <button
                        type="button"
                        class="ui-command-item w-full text-left"
                        :class="{ 'is-active': index === active }"
                        @mouseenter="active = index"
                        @click="choose(index)"
                    >
                        <span class="ui-icon-btn !h-7 !w-7 shrink-0">
                            <x-ui.icon name="arrow-up-right" class="h-3.5 w-3.5" />
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-[13px] font-semibold" x-text="item.label"></span>
                            <span class="block truncate text-[11px] text-[color:var(--ink-3)]" x-text="item.section + ' · ' + item.description"></span>
                        </span>
                        <span class="text-[10px] text-[color:var(--ink-3)]" x-text="item.section"></span>
                    </button>
                </template>
            </div>

            <div class="flex items-center justify-between border-t border-[color:var(--border)] px-3 py-2 text-[10px] text-[color:var(--ink-3)]">
                <span>↑↓ to move · ↵ to open</span>
                <span>ESC to close</span>
            </div>
        </div>
    </div>
</div>
