@props([
    'title' => null,
    'subtitle' => null,
    'icon' => null,
    'bodyClass' => '',
    'footerClass' => '',
])

<x-ui.card :title="$title" :subtitle="$subtitle" :icon="$icon" :body-class="trim($bodyClass.' p-0')" :footer-class="$footerClass" {{ $attributes }}>
    {{ $slot }}
    @isset($footer)
        <x-slot:footer>{{ $footer }}</x-slot:footer>
    @endisset
</x-ui.card>
