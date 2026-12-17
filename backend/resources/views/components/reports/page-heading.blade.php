@props([
    'eyebrow' => 'Reports',
    'title',
    'description' => null,
    'accent' => 'brand',
    'hubLink' => true,
])

<div {{ $attributes->class('print:hidden') }}>
    <x-ui.page-header :eyebrow="$eyebrow" :title="$title" :description="$description">
        <x-slot:actions>
            {{ $actions ?? '' }}
            @if ($hubLink)
                <x-ui.button variant="ghost" size="sm" icon="grid" href="{{ route('reports.hub') }}">Reports Hub</x-ui.button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>
</div>
