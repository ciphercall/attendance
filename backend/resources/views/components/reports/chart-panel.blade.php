@props([
    'chartId',
    'title',
    'icon' => 'chart',
    'emptyMessage' => 'No chart data in this range',
    'heightClass' => 'h-64',
])

<x-ui.card :title="$title" :icon="$icon" body-class="relative {{ $heightClass }} pt-3">
    <canvas id="{{ $chartId }}" class="max-h-full"></canvas>
    <div class="zk-chart-empty absolute inset-0 flex items-center justify-center text-sm text-[color:var(--ink-3)]">
        {{ $emptyMessage }}
    </div>
</x-ui.card>
