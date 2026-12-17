@props([
    'label' => 'Date range',
    'dateFromWireModel' => 'filter_date_from',
    'dateToWireModel' => 'filter_date_to',
    'dateFrom' => '',
    'dateTo' => '',
])

<div
    wire:ignore
    x-data="{
        picker: null,
        init() {
            const from = @js($dateFrom);
            const to = @js($dateTo);
            const defaultDates = [from, to].filter(Boolean);

            this.picker = flatpickr(this.$refs.input, {
                mode: 'range',
                dateFormat: 'Y-m-d',
                defaultDate: defaultDates.length > 0 ? defaultDates : null,
                onChange: (selectedDates) => {
                    const fromDate = selectedDates[0]
                        ? flatpickr.formatDate(selectedDates[0], 'Y-m-d')
                        : '';
                    const toDate = selectedDates[1]
                        ? flatpickr.formatDate(selectedDates[1], 'Y-m-d')
                        : fromDate;

                    $wire.set(@js($dateFromWireModel), fromDate);
                    $wire.set(@js($dateToWireModel), toDate);
                },
            });
        },
        clearRange() {
            if (this.picker) {
                this.picker.clear();
            }
            $wire.set(@js($dateFromWireModel), '');
            $wire.set(@js($dateToWireModel), '');
        },
    }"
    class="relative"
>
    @if ($label !== '')
        <label class="ui-label !mb-1">{{ $label }}</label>
    @endif

    <div class="relative">
        <input
            x-ref="input"
            type="text"
            placeholder="Select date range"
            class="ui-input w-full pr-9"
            autocomplete="off"
            readonly
        >

        @if (trim($dateFrom) !== '' || trim($dateTo) !== '')
            <button
                type="button"
                @click.stop="clearRange()"
                aria-label="Clear date range"
                class="absolute inset-y-0 right-0 flex items-center pr-2.5 text-[color:var(--ink-3)] transition hover:text-[color:var(--ink)]"
            >
                <x-ui.icon name="x" class="h-4 w-4" />
            </button>
        @endif
    </div>
</div>
