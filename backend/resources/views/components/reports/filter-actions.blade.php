@props([
    'showPrint' => true,
    'showCsv' => true,
    'gridUrl' => null,
])

<div {{ $attributes->class('flex flex-wrap items-center gap-2') }}>
    <button type="button" wire:click="applyFilters" class="ui-btn-primary ui-btn-sm">
        <x-ui.icon name="filter" class="h-3.5 w-3.5" />
        Apply filters
    </button>

    @if ($showCsv)
        <button type="button" wire:click="exportCsv" class="ui-btn-secondary ui-btn-sm">
            <x-ui.icon name="download" class="h-3.5 w-3.5" />
            CSV
        </button>
    @endif

    @if ($gridUrl)
        <a href="{{ $gridUrl }}" target="_blank" rel="noopener" class="ui-btn-secondary ui-btn-sm">
            <x-ui.icon name="file-text" class="h-3.5 w-3.5" />
            Full grid / PDF
        </a>
    @endif

    @if ($showPrint)
        <button type="button" onclick="window.print()" class="ui-btn-ghost ui-btn-sm">
            <x-ui.icon name="printer" class="h-3.5 w-3.5" />
            Print
        </button>
    @endif
</div>
