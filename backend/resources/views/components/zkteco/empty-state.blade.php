@props([
    'title' => 'Nothing here yet',
    'description' => 'Try adjusting filters or create a new record.',
    'icon' => 'inbox',
])

<x-ui.empty-state :icon="$icon" :title="$title" :description="$description" {{ $attributes }}>
    @isset($action)
        <x-slot:action>{{ $action }}</x-slot:action>
    @endisset
</x-ui.empty-state>
