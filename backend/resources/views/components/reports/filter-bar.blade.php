@props([
    'showPrint' => true,
    'showCsv' => true,
    'gridUrl' => null,
    'resetAction' => null,
])

@php($rowLayout = isset($scope) || isset($who) || isset($refine))

<div {{ $attributes->class('ui-filter-bar sticky top-0 z-20 mb-4 backdrop-blur print:hidden') }}>
    @if ($rowLayout)
        <div class="flex flex-col gap-3">
            <div class="ui-filter-head">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="ui-section-title">
                        <x-ui.icon name="filter" class="h-3.5 w-3.5" />
                        Filters
                    </span>
                    {{ $activeFilters ?? '' }}
                </div>
                <div class="flex items-center gap-2">
                    <span class="hidden text-[11px] text-[color:var(--ink-3)] lg:inline">Type in any dropdown to narrow its options.</span>
                    @if ($resetAction)
                        <x-ui.button variant="ghost" size="xs" icon="rotate-ccw" wire:click="{{ $resetAction }}">Reset</x-ui.button>
                    @endif
                </div>
            </div>

            <div class="space-y-3 px-4 pb-2">
                @isset($scope)
                    <div data-filter-row="scope" class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-12">
                        {{ $scope }}
                    </div>
                @endisset

                @isset($who)
                    <div data-filter-row="who" class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-12">
                        {{ $who }}
                    </div>
                @endisset

                @isset($refine)
                    <div data-filter-row="refine" class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-12">
                        {{ $refine }}
                    </div>
                @endisset
            </div>

            <x-reports.filter-actions
                :show-print="$showPrint"
                :show-csv="$showCsv"
                :grid-url="$gridUrl"
                class="justify-end border-t border-[color:var(--border)] px-4 py-3"
            />
        </div>
    @else
        <div class="ui-filter-head">
            <span class="ui-section-title">
                <x-ui.icon name="filter" class="h-3.5 w-3.5" />
                Filters
            </span>
            <x-reports.filter-actions :show-print="$showPrint" :show-csv="$showCsv" :grid-url="$gridUrl" />
        </div>
        <div class="ui-filter-body">
            <div class="ui-filter-grid">
                {{ $slot }}
            </div>
        </div>
    @endif
</div>
