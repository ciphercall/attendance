@props([
    'wireKey' => 'employee',
    'colClass' => 'sm:col-span-2',
    'showSearchHint' => true,
])

<div {{ $attributes->class(['report-field', $colClass]) }} data-filter-combobox wire:key="{{ $wireKey }}-{{ $this->employee_id }}">
    <x-zkteco.typable-combobox
        label="Employee"
        search-wire-model="employee_search"
        placeholder="All employees — search name or PIN"
        :show-clear="trim($this->employee_search) !== '' || $this->employee_id > 0"
        clear-action="clearEmployee"
        :client-side-search="true"
        :wire-sync-on-input="true"
        :initial-search="$this->employee_search"
        :show-search-hint="$showSearchHint"
        no-matches-text="No matches — try a different search."
    >
        <li x-show="matchesSearch('all employees')">
            <button
                type="button"
                wire:click="clearEmployee"
                @click="open = false; search = ''"
                class="block w-full px-3 py-2 text-left text-sm hover:bg-slate-50 dark:hover:bg-slate-800"
            >
                All employees
            </button>
        </li>
        @foreach ($this->employeeOptions as $employee)
            <li x-show="matchesSearch(@js($employee['search']))">
                <button
                    type="button"
                    wire:click="selectEmployee({{ $employee['id'] }}, @js($employee['label']))"
                    @click="open = false; search = @js($employee['label'])"
                    class="block w-full px-3 py-2 text-left text-sm hover:bg-slate-50 dark:hover:bg-slate-800"
                >
                    <span class="font-medium">{{ $employee['name'] }}</span>
                    <span class="ml-1 font-mono text-xs zk-text-muted">PIN {{ $employee['pin'] }}</span>
                    @if (($employee['designation'] ?? '') !== '')
                        <span class="ml-1 text-xs zk-text-muted">· {{ $employee['designation'] }}</span>
                    @endif
                </button>
            </li>
        @endforeach
        @if (count($this->employeeOptions) === 0)
            <li data-empty class="px-3 py-2 text-xs text-slate-500 dark:text-slate-400">
                No employees match the current filters.
            </li>
        @endif
    </x-zkteco.typable-combobox>
</div>
