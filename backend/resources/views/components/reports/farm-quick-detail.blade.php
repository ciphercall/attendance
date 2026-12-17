@props([
    'detail' => [],
    'farmType' => '',
])

@php
    use App\Support\Marketing\FarmType;

    /** @var array{fields?: array<string, mixed>, stats?: array<string, int>, photos?: array, photo_count?: int, href?: ?string, maps?: ?string} $detail */
    $fields = $detail['fields'] ?? [];
    $stats = $detail['stats'] ?? [];
    $photos = collect($detail['photos'] ?? [])->filter(fn ($photo) => ! empty($photo['url']));
    $photoCount = (int) ($detail['photo_count'] ?? $photos->count());
    $href = $detail['href'] ?? null;
    $maps = $detail['maps'] ?? null;

    $tone = match (FarmType::badgeTone($farmType)) {
        'success' => 'success',
        'warning' => 'warning',
        'info' => 'info',
        default => 'neutral',
    };
@endphp

<div class="border-t border-[color:var(--border)] bg-[color:var(--surface-2)] px-4 py-3">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2">
            <span class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Farm type</span>
            <x-ui.badge :variant="$tone">{{ $fields['Farm type'] ?? '—' }}</x-ui.badge>
            <span class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Category</span>
            <x-ui.badge variant="neutral">{{ $fields['Farm category'] ?? '—' }}</x-ui.badge>
            @if (($stats['surveys'] ?? 0) > 0)
                <span class="text-[11px] text-[color:var(--ink-3)]">{{ $stats['surveys'] }} survey{{ $stats['surveys'] === 1 ? '' : 's' }}</span>
            @endif
            @if (($stats['visits'] ?? 0) > 0)
                <span class="text-[11px] text-[color:var(--ink-3)]">{{ $stats['visits'] }} visit{{ $stats['visits'] === 1 ? '' : 's' }}</span>
            @endif
        </div>

        @if ($href)
            <a href="{{ $href }}" class="ui-btn-primary ui-btn-sm">
                <x-ui.icon name="external-link" class="h-3.5 w-3.5" />
                Open full detail
            </a>
        @endif
    </div>

    <div class="mt-3 grid grid-cols-1 gap-x-6 gap-y-2 sm:grid-cols-2 xl:grid-cols-3">
        @foreach ($fields as $label => $value)
            @if ($label !== 'Farm type' && $label !== 'Farm category' && filled($value) && $value !== '—')
                <div class="min-w-0">
                    <div class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">{{ $label }}</div>
                    <div class="truncate text-sm text-[color:var(--ink)]" title="{{ $value }}">{{ $value }}</div>
                </div>
            @endif
        @endforeach
    </div>

    @if ($photos->isNotEmpty())
        <div class="mt-3">
            <div class="mb-1 flex items-center justify-between text-[11px] text-[color:var(--ink-3)]">
                <span class="font-semibold uppercase tracking-wide">Photos</span>
                @if ($photoCount > $photos->count())
                    <span>showing {{ $photos->count() }} of {{ $photoCount }}</span>
                @endif
            </div>
            <div class="flex flex-wrap gap-2">
                @foreach ($photos as $photo)
                    <a href="{{ $photo['url'] }}" target="_blank" rel="noopener" class="block h-16 w-16 overflow-hidden rounded-lg border border-[color:var(--border)] transition hover:border-[color:var(--brand)]" title="{{ $photo['caption'] ?? 'Photo' }}">
                        <img src="{{ $photo['url'] }}" alt="{{ $photo['caption'] ?? 'Photo' }}" loading="lazy" class="h-full w-full object-cover">
                    </a>
                @endforeach
            </div>
        </div>
    @endif

    <div class="mt-3 flex flex-wrap items-center gap-3 text-[11px]">
        @if ($maps)
            <a href="{{ $maps }}" target="_blank" rel="noopener" class="inline-flex items-center gap-1 font-semibold text-[color:var(--brand)] hover:underline">
                <x-ui.icon name="map-pin" class="h-3 w-3" />
                Open in Google Maps
            </a>
        @endif
    </div>
</div>
