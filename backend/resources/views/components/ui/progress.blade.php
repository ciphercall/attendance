@props([
    'value' => 0,
    'max' => 100,
    'label' => null,
])

@php
    $percent = $max > 0 ? max(0, min(100, ((float) $value / (float) $max) * 100)) : 0;
@endphp

<div {{ $attributes }}>
    @if (filled($label))
        <div class="mb-1 flex items-center justify-between text-xs text-[color:var(--ink-3)]">
            <span>{{ $label }}</span>
            <span class="font-semibold text-[color:var(--ink-2)]">{{ number_format($percent, 0) }}%</span>
        </div>
    @endif
    <div class="ui-progress" role="progressbar" aria-valuenow="{{ $percent }}" aria-valuemin="0" aria-valuemax="100">
        <div class="ui-progress-bar" style="width: {{ $percent }}%"></div>
    </div>
</div>
