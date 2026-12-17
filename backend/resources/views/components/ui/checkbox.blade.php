@props(['name' => null, 'label' => null])

<label class="inline-flex items-center gap-2 text-sm text-[color:var(--ink-2)]">
    <input type="checkbox" @if (filled($name)) name="{{ $name }}" @endif class="ui-checkbox" {{ $attributes }} />
    @if (filled($label))<span>{{ $label }}</span>@endif
    {{ $slot }}
</label>
