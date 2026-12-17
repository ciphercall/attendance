@php
    $mapId = 'dealerDetailMap';
@endphp

<div
    class="app-page zk-fade-in"
    x-data
    x-init="window.zktecoGoogleMapsKey = {{ Js::from($googleMapsKey) }}; $nextTick(() => window.reportMaps?.initGeo?.({{ Js::from($mapPoints) }}, { elementId: '{{ $mapId }}' }))"
>
    <x-ui.page-header
        eyebrow="Reports · Dealers"
        :title="$summary['trade_name'] !== '—' ? $summary['trade_name'] : ($summary['name'] ?? 'Dealer')"
        :description="$summary['description'] ?? null"
        :back="route('reports.dealers.index')"
        back-label="Dealers report"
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
            <x-ui.button :href="route('reports.dealers.index')" variant="ghost" size="sm" icon="arrow-left">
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
                        @if (($summary['trade_name'] ?? '—') !== '—')
                            <p class="truncate text-xs text-[color:var(--ink-3)]">Trade name: {{ $summary['trade_name'] }}</p>
                        @endif
                        <div class="mt-2 flex flex-wrap items-center gap-1.5">
                            <x-ui.badge :variant="$summary['status_variant'] ?? 'neutral'" dot>{{ $summary['status'] ?? '—' }}</x-ui.badge>
                            <x-ui.badge variant="brand">{{ $summary['type'] ?? 'Dealer' }}</x-ui.badge>
                            @if (($summary['lead_status'] ?? '—') !== '—')
                                <x-ui.badge :variant="$summary['lead_variant'] ?? 'info'">Lead: {{ $summary['lead_status'] }}</x-ui.badge>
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
            </x-ui.card>

            <x-ui.card title="Status &amp; business" icon="briefcase">
                <dl class="grid grid-cols-2 gap-x-4 gap-y-2">
                    <div>
                        <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Market</dt>
                        <dd class="truncate text-sm text-[color:var(--ink-2)]">{{ $summary['market'] ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Zone</dt>
                        <dd class="truncate text-sm text-[color:var(--ink-2)]">{{ $summary['zone'] ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Business age</dt>
                        <dd class="text-sm text-[color:var(--ink-2)]">{{ $summary['business_years'] ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Credit limit</dt>
                        <dd class="text-sm text-[color:var(--ink-2)]">{{ $summary['credit_limit'] ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Payment mode</dt>
                        <dd class="truncate text-sm text-[color:var(--ink-2)]">{{ $summary['payment_mode'] ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Customer type</dt>
                        <dd class="truncate text-sm text-[color:var(--ink-2)]">{{ $summary['customer_type'] ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Business type</dt>
                        <dd class="truncate text-sm text-[color:var(--ink-2)]">{{ $summary['business_type'] ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Gelender</dt>
                        <dd class="truncate text-sm text-[color:var(--ink-2)]">{{ $summary['gelender'] ?? '—' }}</dd>
                    </div>
                </dl>

                @if (! empty($summary['market_url']))
                    <x-ui.button :href="$summary['market_url']" variant="ghost" size="xs" icon="external-link" class="mt-3">
                        Open market profile
                    </x-ui.button>
                @endif

                @if (($summary['parent'] ?? '—') !== '—')
                    <p class="mt-3 border-t border-[color:var(--border)] pt-3 text-xs text-[color:var(--ink-3)]">Parent: {{ $summary['parent'] }}</p>
                @endif

                @if (filled($summary['notes'] ?? null))
                    <p class="mt-3 border-t border-[color:var(--border)] pt-3 text-xs leading-relaxed text-[color:var(--ink-2)]">{{ $summary['notes'] }}</p>
                @endif

                <p class="mt-3 text-[11px] text-[color:var(--ink-3)]">
                    Owner {{ $summary['owner'] ?? '—' }}@if (filled($summary['owner_designation'] ?? null)) · {{ $summary['owner_designation'] }}@endif
                </p>
                <p class="text-[11px] text-[color:var(--ink-3)]">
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
                        label="Dealer location"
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

                @unless ($geography['has_geo'] ?? false)
                    <x-ui.empty-state icon="map-pin" title="No GPS captured" description="This dealer has no usable coordinates, so the map shows the default extent." />
                @endunless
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
                <x-ui.empty-state icon="activity" title="No activity yet" description="No visits or follow-ups have been recorded for this dealer." />
            @else
                <div class="ui-timeline">
                    @foreach ($timeline as $item)
                        <div class="ui-timeline-item" wire:key="dealer-timeline-{{ $item['key'] }}">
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
                <x-ui.empty-state icon="image" title="No photos" description="No images were uploaded for this dealer or its visits." />
            @else
                <div class="grid grid-cols-2 gap-2">
                    @foreach ($photos as $photo)
                        <a
                            href="{{ $photo['url'] }}"
                            target="_blank"
                            rel="noopener"
                            class="group overflow-hidden rounded-lg border border-[color:var(--border)] bg-[color:var(--surface-2)]"
                        >
                            <img src="{{ $photo['url'] }}" alt="{{ $photo['caption'] ?? 'Dealer photo' }}" loading="lazy" class="h-24 w-full object-cover transition group-hover:opacity-90">
                            @if (! empty($photo['caption']))
                                <span class="block truncate px-2 py-1 text-[11px] text-[color:var(--ink-3)]">{{ $photo['caption'] }}</span>
                            @endif
                        </a>
                    @endforeach
                </div>
            @endif
        </x-ui.card>
    </div>

    <x-ui.card title="Farms &amp; outlets under this dealer" :subtitle="count($related).' record'.(count($related) === 1 ? '' : 's')" icon="wheat" class="overflow-hidden" body-class="p-0">
        <x-ui.data-table
            class="rounded-none border-0 shadow-none"
            :columns="6"
            :is-empty="$related === []"
            empty-title="No attached farms"
            empty-description="No farm or outlet is registered under this dealer."
            empty-icon="wheat"
        >
            <x-slot:head>
                <tr>
                    <th>Party</th>
                    <th>Type</th>
                    <th>Phone</th>
                    <th>Capacity</th>
                    <th>Status</th>
                    <th>Location</th>
                </tr>
            </x-slot:head>

            @foreach ($related as $row)
                <tr wire:key="dealer-child-{{ $row['id'] }}">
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
                    <td class="whitespace-nowrap text-xs">{{ $row['capacity'] }}</td>
                    <td><x-ui.badge :variant="$row['status_variant']" dot>{{ $row['status'] }}</x-ui.badge></td>
                    <td class="min-w-[12rem]">
                        <x-ui.punch-location :lat="$row['lat']" :lng="$row['lng']" :coords="$row['coords']" label="Party location" />
                    </td>
                </tr>
            @endforeach
        </x-ui.data-table>
    </x-ui.card>

    <x-ui.card title="Product lines" :subtitle="count($products).' product'.(count($products) === 1 ? '' : 's')" icon="package" class="overflow-hidden" body-class="p-0">
        <x-ui.data-table
            class="rounded-none border-0 shadow-none"
            :columns="5"
            :is-empty="$products === []"
            empty-title="No product lines"
            empty-description="No product demand or competitor lines were captured for this dealer."
            empty-icon="package"
        >
            <x-slot:head>
                <tr>
                    <th>Product</th>
                    <th>Brand</th>
                    <th>Category</th>
                    <th>Unit price</th>
                    <th>Stock</th>
                </tr>
            </x-slot:head>

            @foreach ($products as $row)
                <tr wire:key="dealer-product-{{ $row['id'] }}">
                    <td>
                        <div class="font-medium text-[color:var(--ink)]">{{ $row['name'] }}</div>
                        @if (filled($row['notes']))
                            <p class="text-[11px] text-[color:var(--ink-3)]">{{ $row['notes'] }}</p>
                        @endif
                    </td>
                    <td class="text-xs">
                        <div>{{ $row['brand'] }}</div>
                        @if ($row['competitor'] !== '—')
                            <div class="text-[color:var(--ink-3)]">{{ $row['competitor'] }}</div>
                        @endif
                    </td>
                    <td class="text-xs">{{ $row['category'] }}</td>
                    <td class="whitespace-nowrap text-xs">{{ $row['price'] }}</td>
                    <td class="whitespace-nowrap text-xs">{{ $row['stock'] }} {{ $row['unit'] !== '—' ? $row['unit'] : '' }}</td>
                </tr>
            @endforeach
        </x-ui.data-table>
    </x-ui.card>
</div>
