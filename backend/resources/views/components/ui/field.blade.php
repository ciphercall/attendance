@props([
    'label' => null,
    'for' => null,
    'hint' => null,
    'error' => null,
])

<div class="w-full">
    @if (filled($label))
        <label class="ui-label" @if (filled($for)) for="{{ $for }}" @endif>{{ $label }}</label>
    @endif

    {{ $slot }}

    @if (filled($error))
        <p class="ui-error">{{ $error }}</p>
    @elseif (filled($hint))
        <p class="ui-hint">{{ $hint }}</p>
    @endif
</div>
