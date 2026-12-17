@props([
    'items' => [],
])

<div {{ $attributes->class('ui-kpi-grid report-kpi-grid') }}>
    @foreach ($items as $item)
        <x-ui.stat-card
            :label="$item['label'] ?? ''"
            :value="$item['value'] ?? '—'"
            :meta="$item['meta'] ?? null"
            :accent="$item['accent'] ?? 'brand'"
            :icon="$item['icon'] ?? null"
            :trend="$item['trend'] ?? null"
        />
    @endforeach
</div>
