@props(['options' => null, 'placeholder' => null])

<select {{ $attributes->class('ui-select') }}>
    @if (filled($placeholder))
        <option value="">{{ $placeholder }}</option>
    @endif
    @if (is_array($options))
        @foreach ($options as $value => $label)
            <option value="{{ $value }}">{{ $label }}</option>
        @endforeach
    @endif
    {{ $slot }}
</select>
