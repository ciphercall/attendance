@props([
    'wireKey' => 'master-data',
    'label' => 'Filter',
    'placeholder' => 'All',
    'searchWireModel' => '',
    'searchValue' => '',
    'options' => [],
    'selectedId' => 0,
    'selectAction' => '',
    'clearAction' => '',
    'allLabel' => 'All',
    'colClass' => 'sm:col-span-2',
    'showSearchHint' => true,
    'emptyText' => 'No options match the current filters.',
])

<div {{ $attributes->class(['report-field', $colClass]) }} wire:key="{{ $wireKey }}-{{ $selectedId }}">
    <x-zkteco.typable-combobox
        label="{{ $label }}"
        search-wire-model="{{ $searchWireModel }}"
        placeholder="{{ $placeholder }}"
        :show-clear="$selectedId !== 0 && $selectedId !== ''"
        clear-action="{{ $clearAction }}"
        :client-side-search="true"
        :wire-sync-on-input="true"
        :initial-search="$searchValue"
        :show-search-hint="$showSearchHint"
        no-matches-text="No matches — try a different search."
    >
        <li x-show="matchesSearch(@js(strtolower($allLabel)))">
            <button
                type="button"
                wire:click="{{ $clearAction }}"
                @click="open = false; search = ''"
                class="block w-full px-3 py-2 text-left text-sm text-slate-500 hover:bg-slate-50 dark:text-slate-400 dark:hover:bg-slate-800"
            >
                {{ $allLabel }}
            </button>
        </li>
        @foreach ($options as $option)
            @php
                // Sector options carry HRM's read-only `sector_code`; other master
                // data (department, designation, device) has no code and falls
                // back to its name alone.
                $optionName = (string) ($option['name'] ?? '');
                $optionCode = $option['sector_code'] ?? null;
                $optionLabel = is_numeric($optionCode) && (int) $optionCode > 0
                    ? $optionName.' ('.(int) $optionCode.')'
                    : $optionName;
            @endphp
            <li x-show="matchesSearch(@js($optionName.' '.(is_numeric($optionCode) ? (int) $optionCode : '')))">
                <button
                    type="button"
                    wire:click="{{ $selectAction }}(@js($option['id']), @js($optionLabel))"
                    @click="open = false; search = @js($optionLabel)"
                    class="block w-full px-3 py-2 text-left text-sm hover:bg-slate-50 dark:hover:bg-slate-800"
                >
                    <span class="font-medium">{{ $optionName }}</span>
                    @if (is_numeric($optionCode) && (int) $optionCode > 0)
                        <span class="ml-1 font-mono text-xs zk-text-muted">({{ (int) $optionCode }})</span>
                    @endif
                </button>
            </li>
        @endforeach
        @if (count($options) === 0)
            <li data-empty class="px-3 py-2 text-xs text-slate-500 dark:text-slate-400">
                {{ $emptyText }}
            </li>
        @endif
    </x-zkteco.typable-combobox>
</div>
