@props([
    'name' => 'chart',
    'class' => 'h-4 w-4',
])

<x-ui.icon :name="$name" {{ $attributes->class($class) }} />
