@php
    $mapId = 'marketDetailMap';
@endphp

<div
    class="app-page zk-fade-in"
    x-data
    x-init="window.zktecoGoogleMapsKey = {{ Js::from($googleMapsKey) }}; $nextTick(() => window.reportMaps?.initGeo?.({{ Js::from($mapPoints) }}, { elementId: '{{ $mapId }}' }))"
>
    <x-ui.page-header
        eyebrow="Reports · Markets"
        :title="$summary['name'] ?? 'Market'"
        :description="$summary['description'] ?? null"
        :back="route('reports.markets.index')"
        back-label="Markets report"
    >
        <x-slot:actions>
            @if (! empty($summary['print_url']))
                <x-ui.button :href="$summary['print_url']" variant="secondary" size="sm" icon="printer" target="_blank" rel="noopener">
                    Print
                </x-ui.button>
            @endif
            @if (! empty($geography['google_maps_url']))
                <x-ui.button :href="$geography['google_maps_url']" variant="outline" size="sm" icon="map-pin" target="_blank" rel="noopener">
                    Open in Google Maps
                </x-ui.button>
            @endif
            <x-ui.button :href="route('reports.markets.index')" variant="ghost" size="sm" icon="arrow-left">
                Back to list
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="grid gap-4 xl:grid-cols-3">
        <div class="flex flex-col gap-4">
            <x-ui.card title="Profile" :subtitle="$summary['code'] ?? null" icon="store">
                <div class="flex items-start gap-3">
                    <x-ui.avatar :name="$summary['name'] ?? ''" size="lg" />
                    <div class="min-w-0">
                        <p class="truncate text-base font-semibold text-[color:var(--ink)]">{{ $summary['name'] ?? '—' }}</p>
                        <p class="truncate text-xs text-[color:var(--ink-3)]">
                            {{ $summary['company'] ?? '—' }} · {{ $summary['sector'] ?? '—' }}
                        </p>
                        <div class="mt-2 flex flex-wrap items-center gap-1.5">
                            <x-ui.badge :variant="$summary['status_variant'] ?? 'neutral'" dot>{{ $summary['status'] ?? '—' }}</x-ui.badge>
                            @if (! empty($summary['zone']) && $summary['zone'] !== '—')
                                <x-ui.badge variant="info">{{ $summary['zone'] }}</x-ui.badge>
                            @endif
                        </div>
                    </div>
                </div>

                <dl class="mt-4 space-y-2">
                    @foreach ($contacts as $contact)
                        <div class="flex items-start justify-between gap-2 border-t border-[color:var(--border)] pt-2 first:border-0 first:pt-0">
                            <div class="min-w-0">
                                <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">{{ $contact['label'] }}</dt>
                                <dd class="truncate text-sm text-[color:var(--ink-2)]">
                                    @if (! empty($contact['href']))
                                        <a href="{{ $contact['href'] }}" class="font-medium text-[color:var(--brand)] hover:underline">{{ $contact['value'] }}</a>
                                    @else
                                        {{ $contact['value'] }}
                                    @endif
                                </dd>
                            </div>
                            @if (! empty($contact['copy']))
                                <x-ui.copy-button :value="$contact['copy']" :label="'Copy '.$contact['label']" />
                            @endif
                        </div>
                    @endforeach
                </dl>

                @if (($summary['product_types'] ?? []) !== [])
                    <div class="mt-4">
                        <p class="ui-section-title">Product lines</p>
                        <div class="mt-2 flex flex-wrap gap-1.5">
                            @foreach ($summary['product_types'] as $productType)
                                <x-ui.badge variant="brand">{{ $productType }}</x-ui.badge>
                            @endforeach
                        </div>
                    </div>
                @endif
            </x-ui.card>

            <x-ui.card title="Status &amp; coverage" icon="badge-check">
                <div class="flex flex-wrap items-center gap-2">
                    <x-ui.badge :variant="$summary['status_variant'] ?? 'neutral'" dot>{{ $summary['status'] ?? '—' }}</x-ui.badge>
                    <span class="text-xs text-[color:var(--ink-3)]">Owner: {{ $summary['owner'] ?? '—' }}</span>
                </div>

                @if ($summary['owner_designation'] ?? null)
                    <p class="mt-1 text-xs text-[color:var(--ink-3)]">{{ $summary['owner_designation'] }}</p>
                @endif

                @if (($summary['feed_share'] ?? null) !== null || ($summary['chicks_share'] ?? null) !== null)
                    <div class="mt-3 space-y-2">
                        @if (($summary['feed_share'] ?? null) !== null)
                            <x-ui.progress :value="$summary['feed_share']" :max="100" label="Feed share" />
                        @endif
                        @if (($summary['chicks_share'] ?? null) !== null)
                            <x-ui.progress :value="$summary['chicks_share']" :max="100" label="Chicks share" />
                        @endif
                    </div>
                @endif

                <div class="mt-4 grid grid-cols-2 gap-2">
                    @foreach ($summary['farm_counts'] ?? [] as $farmCount)
                        <div class="rounded-lg border border-[color:var(--border)] bg-[color:var(--surface-2)] px-2.5 py-2">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">{{ $farmCount['label'] }}</p>
                            <p class="text-sm font-semibold text-[color:var(--ink)]">{{ $farmCount['value'] }}</p>
                        </div>
                    @endforeach
                </div>

                @if (($summary['competitors'] ?? []) !== [])
                    <div class="mt-4">
                        <p class="ui-section-title">Competitors present</p>
                        <div class="mt-2 flex flex-wrap gap-1.5">
                            @foreach ($summary['competitors'] as $competitor)
                                <x-ui.badge variant="neutral">{{ $competitor }}</x-ui.badge>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if (filled($summary['notes'] ?? null))
                    <p class="mt-4 border-t border-[color:var(--border)] pt-3 text-xs leading-relaxed text-[color:var(--ink-2)]">
                        {{ $summary['notes'] }}
                    </p>
                @endif

                <p class="mt-3 text-[11px] text-[color:var(--ink-3)]">
                    Created {{ $summary['created_at'] ?? '—' }} · Updated {{ $summary['updated_at'] ?? '—' }}
                </p>
            </x-ui.card>
        </div>

        <x-ui.card class="overflow-hidden xl:col-span-2" body-class="p-0">
            <x-ui.map-toolbar title="Location" :subtitle="$geography['coords'] ?? 'No coordinates'">
                <x-slot:actions>
                    <x-ui.button variant="ghost" size="xs" icon="target" x-on:click="window.reportMaps?.fit('{{ $mapId }}')">
                        Fit
                    </x-ui.button>
                    <x-ui.button variant="ghost" size="xs" icon="maximize" x-on:click="window.reportMaps?.toggleFullscreen('{{ $mapId }}')">
                        Full screen
                    </x-ui.button>
                </x-slot:actions>
            </x-ui.map-toolbar>

            <div id="{{ $mapId }}" class="ui-map rounded-none border-0" wire:ignore></div>

            <div class="space-y-3 p-4">
                <div class="rounded-lg border border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-2 text-sm">
                    <x-ui.punch-location
                        :lat="$geography['lat'] ?? null"
                        :lng="$geography['lng'] ?? null"
                        :address="$geography['address'] ?? null"
                        :coords="$geography['coords'] ?? null"
                        label="Market location"
                    />
                </div>

                @if (($geography['rows'] ?? []) !== [])
                    <dl class="grid grid-cols-2 gap-x-4 gap-y-2 sm:grid-cols-3">
                        @foreach ($geography['rows'] as $row)
                            <div class="min-w-0">
                                <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">{{ $row['label'] }}</dt>
                                <dd class="truncate text-sm text-[color:var(--ink-2)]">{{ $row['value'] }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif

                @if (! ($geography['has_geo'] ?? false))
                    <x-ui.empty-state icon="map-pin" title="No GPS captured" description="This market has no usable coordinates, so the map shows the default extent." />
                @endif
            </div>
        </x-ui.card>
    </div>

    <div class="ui-kpi-grid">
        @foreach ($kpis as $kpi)
            <x-ui.stat-card
                :label="$kpi['label']"
                :value="$kpi['value']"
                :meta="$kpi['meta'] ?? null"
                :icon="$kpi['icon'] ?? null"
                :accent="$kpi['accent'] ?? 'brand'"
            />
        @endforeach
    </div>

    <div class="grid gap-4 xl:grid-cols-3">
        <x-ui.card class="xl:col-span-2" title="Visits &amp; follow-ups" subtitle="Latest {{ count($timeline) }} activities" icon="activity">
            @if ($timeline === [])
                <x-ui.empty-state icon="activity" title="No activity yet" description="No visits or follow-ups have been recorded for this market." />
            @else
                <div class="ui-timeline">
                    @foreach ($timeline as $item)
                        <div class="ui-timeline-item" wire:key="market-timeline-{{ $item['key'] }}">
                            <span class="ui-timeline-dot" aria-hidden="true"></span>
                            <div class="flex flex-wrap items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <p class="flex flex-wrap items-center gap-2 text-sm font-semibold text-[color:var(--ink)]">
                                        <x-ui.icon :name="$item['icon']" class="h-3.5 w-3.5 text-[color:var(--ink-3)]" />
                                        @if (! empty($item['url']))
                                            <a href="{{ $item['url'] }}" class="hover:text-[color:var(--brand)] hover:underline">{{ $item['title'] }}</a>
                                        @else
                                            {{ $item['title'] }}
                                        @endif
                                        <x-ui.badge variant="neutral">{{ $item['kind_label'] }}</x-ui.badge>
                                    </p>
                                    @if (filled($item['subtitle'] ?? null))
                                        <p class="mt-0.5 text-xs text-[color:var(--ink-3)]">{{ $item['subtitle'] }}</p>
                                    @endif
                                    @if (($item['meta'] ?? []) !== [])
                                        <p class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-[11px] text-[color:var(--ink-3)]">
                                            @foreach ($item['meta'] as $meta)
                                                <span>{{ $meta }}</span>
                                            @endforeach
                                        </p>
                                    @endif
                                </div>
                                <div class="flex shrink-0 flex-col items-end gap-1 text-right">
                                    <p class="font-mono text-[11px] text-[color:var(--ink-3)]">
                                        {{ $item['date'] }}@if (filled($item['time'] ?? null)) · {{ $item['time'] }}@endif
                                    </p>
                                    <x-ui.badge :variant="$item['status_variant']" dot>{{ $item['status'] }}</x-ui.badge>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-ui.card>

        <x-ui.card title="Photos" :subtitle="count($photos).' image'.(count($photos) === 1 ? '' : 's')" icon="camera">
            @if ($photos === [])
                <x-ui.empty-state icon="image" title="No photos" description="No images were uploaded for this market or its visits." />
            @else
                <div class="grid grid-cols-2 gap-2">
                    @foreach ($photos as $photo)
                        <a
                            href="{{ $photo['url'] }}"
                            target="_blank"
                            rel="noopener"
                            class="group overflow-hidden rounded-lg border border-[color:var(--border)] bg-[color:var(--surface-2)]"
                        >
                            <img src="{{ $photo['url'] }}" alt="{{ $photo['caption'] ?? 'Market photo' }}" loading="lazy" class="h-24 w-full object-cover transition group-hover:opacity-90">
                            @if (! empty($photo['caption']))
                                <span class="block truncate px-2 py-1 text-[11px] text-[color:var(--ink-3)]">{{ $photo['caption'] }}</span>
                            @endif
                        </a>
                    @endforeach
                </div>
            @endif
        </x-ui.card>
    </div>

    <x-ui.card title="Dealers &amp; farms in this market" :subtitle="'Showing '.count($related).' of '.($summary['party_total'] ?? count($related)).' parties'" icon="users" class="overflow-hidden" body-class="p-0">
        <x-ui.data-table
            class="rounded-none border-0 shadow-none"
            :columns="6"
            :is-empty="$related === []"
            empty-title="No parties yet"
            empty-description="No dealers or farms are registered in this market."
            empty-icon="users"
        >
            <x-slot:head>
                <tr>
                    <th>Party</th>
                    <th>Type</th>
                    <th>Phone</th>
                    <th>Owner</th>
                    <th>Status</th>
                    <th>Location</th>
                </tr>
            </x-slot:head>

            @foreach ($related as $row)
                <tr wire:key="market-party-{{ $row['id'] }}">
                    <td>
                        <div class="flex items-center gap-2">
                            <x-ui.avatar :name="$row['name']" size="sm" />
                            <div class="min-w-0">
                                @if (! empty($row['url']))
                                    <a href="{{ $row['url'] }}" class="font-medium text-[color:var(--brand)] hover:underline">{{ $row['name'] }}</a>
                                @else
                                    <span class="font-medium text-[color:var(--ink)]">{{ $row['name'] }}</span>
                                @endif
                                @if ($row['farm_type'] !== '—')
                                    <p class="text-[11px] text-[color:var(--ink-3)]">{{ $row['farm_type'] }}</p>
                                @endif
                            </div>
                        </div>
                    </td>
                    <td><x-ui.badge variant="neutral">{{ $row['type'] }}</x-ui.badge></td>
                    <td class="whitespace-nowrap text-xs">{{ $row['phone'] }}</td>
                    <td class="text-xs">{{ $row['owner'] }}</td>
                    <td><x-ui.badge :variant="$row['status_variant']" dot>{{ $row['status'] }}</x-ui.badge></td>
                    <td class="min-w-[12rem]">
                        <x-ui.punch-location
                            :lat="$row['lat']"
                            :lng="$row['lng']"
                            :coords="$row['coords']"
                            label="Party location"
                        />
                    </td>
                </tr>
            @endforeach
        </x-ui.data-table>
    </x-ui.card>
</div>
