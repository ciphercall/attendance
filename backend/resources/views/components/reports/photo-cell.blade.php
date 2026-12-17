@props(['photos' => [], 'label' => 'Photos'])

@php
    use Illuminate\Support\Collection;

    /** @var Collection<int, array{url: string, caption: string|null}> $photos */
    $photos = collect(is_iterable($photos) ? $photos : [])
        ->filter(fn ($photo) => is_array($photo) && ! empty($photo['url']))
        ->values();
    $first = $photos->first();
    $extra = max(0, $photos->count() - 1);
    $title = $label.' · '.$photos->count().' photo'.($photos->count() === 1 ? '' : 's');
@endphp

@if ($first === null)
    <span class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-[color:var(--border)] bg-[color:var(--surface-2)] text-[color:var(--ink-3)]" title="No photos">
        <x-ui.icon name="camera" class="h-4 w-4" />
    </span>
@else
    <div class="relative inline-block" x-data="{ open: false }">
        <button
            type="button"
            class="block h-9 w-9 overflow-hidden rounded-lg border border-[color:var(--border)] transition hover:border-[color:var(--brand)] focus:outline-none focus:ring-2 focus:ring-[color:var(--ring)]"
            title="{{ $title }}"
            @click="open = true"
        >
            <img src="{{ $first['url'] }}" alt="{{ $first['caption'] ?? $title }}" loading="lazy" class="h-full w-full object-cover">
        </button>

        @if ($extra > 0)
            <span class="pointer-events-none absolute -bottom-1 -right-1 rounded-md bg-slate-900/85 px-1 text-[10px] font-semibold text-white">+{{ $extra }}</span>
        @endif

        <template x-if="open">
            <div class="ui-lightbox" @click.self="open = false" @keydown.escape.window="open = false">
                <div class="w-full max-w-3xl rounded-2xl border border-[color:var(--border)] bg-[color:var(--surface)] p-4 shadow-[var(--shadow-lg)]">
                    <div class="flex items-center justify-between gap-3 pb-3">
                        <h4 class="font-semibold text-[color:var(--ink)]">{{ $title }}</h4>
                        <button type="button" class="ui-icon-btn" title="Close" @click="open = false">
                            <x-ui.icon name="x" class="h-4 w-4" />
                        </button>
                    </div>
                    <div class="max-h-[70vh] space-y-3 overflow-y-auto">
                        @foreach ($photos as $photo)
                            <figure>
                                <img src="{{ $photo['url'] }}" alt="{{ $photo['caption'] ?? 'Photo' }}" class="w-full rounded-lg border border-[color:var(--border)]">
                                @if (! empty($photo['caption']))
                                    <figcaption class="pt-1 text-xs text-[color:var(--ink-3)]">{{ $photo['caption'] }}</figcaption>
                                @endif
                            </figure>
                        @endforeach
                    </div>
                </div>
            </div>
        </template>
    </div>
@endif
