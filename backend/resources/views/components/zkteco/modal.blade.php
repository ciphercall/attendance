@props([
    'title' => null,
    'subtitle' => null,
    'maxWidth' => 'max-w-lg',
    'close' => null,
])

<x-ui.modal :title="$title" :subtitle="$subtitle" :max-width="$maxWidth" :close="$close" {{ $attributes }}>
    {{ $slot }}

    @isset($footer)
        <x-slot:footer>{{ $footer }}</x-slot:footer>
    @endisset
</x-ui.modal>
