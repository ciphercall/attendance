@props(['current' => 1])

@php
    $steps = [
        1 => 'User Info',
        2 => 'Device Sync',
        3 => 'Complete',
    ];
@endphp

<div {{ $attributes->class('zk-wizard-steps') }}>
    @foreach ($steps as $num => $label)
        <div class="flex items-center gap-2">
            <div @class([
                'zk-wizard-step-index',
                'zk-wizard-step-active' => $current === $num,
                'zk-wizard-step-done' => $current > $num,
                'zk-wizard-step-pending' => $current < $num,
            ])>{{ $num }}</div>
            <span @class([
                'zk-wizard-step-label',
                'font-medium text-slate-900 dark:text-white' => $current === $num,
                'text-emerald-600 dark:text-emerald-400' => $current > $num,
                'text-slate-500 dark:text-slate-400' => $current < $num,
            ])>{{ $label }}</span>
        </div>
        @if (! $loop->last)
            <div class="zk-wizard-step-divider">
                <div
                    class="zk-wizard-step-divider-fill"
                    style="width: {{ $current > $num ? '100%' : ($current === $num ? '50%' : '0%') }}"
                ></div>
            </div>
        @endif
    @endforeach
</div>
