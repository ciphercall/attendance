@props([
    'icon' => 'inbox',
    'title' => 'Nothing here yet',
    'description' => null,
])

<div {{ $attributes->class('ui-empty') }}>
    <span class="ui-empty-icon">
        <x-ui.icon :name="$icon" class="h-5 w-5" />
    </span>
    <p class="text-sm font-semibold text-[color:var(--ink)]">{{ $title }}</p>
    @if (filled($description))
        <p class="max-w-sm text-xs">{{ $description }}</p>
    @endif
    @isset($action)
        <div class="mt-3">{{ $action }}</div>
    @endisset
</div>
