@props(['items' => []])

<nav {{ $attributes->class('ui-breadcrumbs') }} aria-label="Breadcrumb">
    @foreach ($items as $index => $item)
        @if ($index > 0)
            <x-ui.icon name="chevron-right" class="h-3 w-3 opacity-50" />
        @endif
        @if (! empty($item['url']))
            <a href="{{ $item['url'] }}" class="hover:text-[color:var(--brand)]">{{ $item['label'] }}</a>
        @else
            <span class="font-medium text-[color:var(--ink-2)]">{{ $item['label'] }}</span>
        @endif
    @endforeach
</nav>
