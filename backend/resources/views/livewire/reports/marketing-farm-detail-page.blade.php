@php
    $mapId = 'farmDetailMap';
@endphp

<div
    class="app-page zk-fade-in"
    x-data
    x-init="window.zktecoGoogleMapsKey = {{ Js::from($googleMapsKey) }}; $nextTick(() => window.reportMaps?.initGeo?.({{ Js::from($mapPoints) }}, { elementId: '{{ $mapId }}' }))"
>
    <x-ui.page-header
        eyebrow="Reports · Farms"
        :title="$summary['name'] ?? 'Farm'"
        :description="$summary['description'] ?? null"
        :back="route('reports.farms.index')"
        back-label="Farms report"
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
            @if (! empty($latestSurvey['url']))
                <x-ui.button :href="$latestSurvey['url']" variant="outline" size="sm" icon="wheat">
                    Latest survey
                </x-ui.button>
            @endif
            <x-ui.button :href="route('reports.farms.index')" variant="ghost" size="sm" icon="arrow-left">
                Back to list
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="grid gap-4 xl:grid-cols-3">
        <div class="flex flex-col gap-4">
            <x-ui.card title="Profile" :subtitle="$summary['code'] ?? null" icon="wheat">
                <div class="flex items-start gap-3">
                    <x-ui.avatar :name="$summary['name'] ?? ''" size="lg" />
                    <div class="min-w-0">
                        <p class="truncate text-base font-semibold text-[color:var(--ink)]">{{ $summary['name'] ?? '—' }}</p>
                        <p class="truncate text-xs text-[color:var(--ink-3)]">
                            {{ $summary['visit_type'] ?? '—' }} · {{ $summary['farm_type'] ?? '—' }} · {{ $summary['market'] ?? '—' }}
                        </p>
                        <div class="mt-2 flex flex-wrap items-center gap-1.5">
                            <x-ui.badge :variant="$summary['status_variant'] ?? 'neutral'" dot>{{ $summary['status'] ?? '—' }}</x-ui.badge>
                            <x-ui.badge variant="brand">{{ $summary['type'] ?? 'Farm' }}</x-ui.badge>
                            <x-ui.badge variant="info">{{ $summary['visit_type'] ?? '—' }}</x-ui.badge>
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

            <x-ui.card title="Status &amp; latest survey" :subtitle="$latestSurvey['date'] ?? 'No survey yet'" icon="badge-check">
                @if ($latestSurvey === [])
                    <x-ui.empty-state icon="wheat" title="No farm survey" description="No farm survey has been recorded for this farm." />
                @else
                    <div class="flex flex-wrap items-center gap-2">
                        <x-ui.badge :variant="$latestSurvey['status_variant'] ?? 'neutral'" dot>{{ $latestSurvey['status'] ?? '—' }}</x-ui.badge>
                        <x-ui.badge variant="neutral">{{ $latestSurvey['type'] ?? '—' }}</x-ui.badge>
                        @if ($latestSurvey['disease_present'] ?? false)
                            <x-ui.badge variant="danger">Disease reported</x-ui.badge>
                        @endif
                    </div>

                    <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-2">
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Breed</dt>
                            <dd class="truncate text-sm text-[color:var(--ink-2)]">{{ $latestSurvey['breed'] ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Age</dt>
                            <dd class="text-sm text-[color:var(--ink-2)]">{{ $latestSurvey['age_days'] ?? '—' }} days</dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Quantity</dt>
                            <dd class="text-sm text-[color:var(--ink-2)]">{{ $latestSurvey['quantity'] ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Current birds</dt>
                            <dd class="text-sm text-[color:var(--ink-2)]">{{ $latestSurvey['current_birds'] ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Production</dt>
                            <dd class="text-sm text-[color:var(--ink-2)]">{{ $latestSurvey['production_percent'] ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">FCR</dt>
                            <dd class="text-sm text-[color:var(--ink-2)]">{{ $latestSurvey['fcr'] ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Mortality</dt>
                            <dd class="text-sm text-[color:var(--ink-2)]">{{ $latestSurvey['mortality_percent'] ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Surveyed by</dt>
                            <dd class="truncate text-sm text-[color:var(--ink-2)]">{{ $latestSurvey['employee'] ?? '—' }}</dd>
                        </div>
                    </dl>

                    @if (filled($latestSurvey['problems'] ?? null))
                        <p class="mt-3 border-t border-[color:var(--border)] pt-3 text-xs leading-relaxed text-[color:var(--ink-2)]">
                            <span class="block text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Problems</span>
                            {{ $latestSurvey['problems'] }}
                        </p>
                    @endif

                    @if (filled($latestSurvey['recommendation'] ?? null))
                        <p class="mt-2 text-xs leading-relaxed text-[color:var(--ink-2)]">
                            <span class="block text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Recommendation</span>
                            {{ $latestSurvey['recommendation'] }}
                        </p>
                    @endif

                    @if (! empty($latestSurvey['url']))
                        <x-ui.button :href="$latestSurvey['url']" variant="ghost" size="xs" icon="external-link" class="mt-3">
                            Open survey detail
                        </x-ui.button>
                    @endif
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
                        label="Farm location"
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

                <dl class="grid grid-cols-2 gap-x-4 gap-y-2 border-t border-[color:var(--border)] pt-3 sm:grid-cols-4">
                    <div>
                        <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Business age</dt>
                        <dd class="text-sm text-[color:var(--ink-2)]">{{ $summary['business_years'] ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Capacity</dt>
                        <dd class="text-sm text-[color:var(--ink-2)]">{{ $summary['capacity'] ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Capacity limit</dt>
                        <dd class="text-sm text-[color:var(--ink-2)]">{{ $summary['capacity_limit'] ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Parent</dt>
                        <dd class="truncate text-sm text-[color:var(--ink-2)]">{{ $summary['parent'] ?? '—' }}</dd>
                    </div>
                </dl>

                @if (! empty($summary['market_url']))
                    <x-ui.button :href="$summary['market_url']" variant="ghost" size="xs" icon="external-link">
                        Open market profile
                    </x-ui.button>
                @endif

                @unless ($geography['has_geo'] ?? false)
                    <x-ui.empty-state icon="map-pin" title="No GPS captured" description="This farm has no usable coordinates, so the map shows the default extent." />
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
        <x-ui.card class="xl:col-span-2" title="Surveys, visits &amp; follow-ups" subtitle="Latest {{ count($timeline) }} activities" icon="activity">
            @if ($timeline === [])
                <x-ui.empty-state icon="activity" title="No activity yet" description="No surveys, visits or follow-ups have been recorded for this farm." />
            @else
                <div class="ui-timeline">
                    @foreach ($timeline as $item)
                        <div class="ui-timeline-item" wire:key="farm-timeline-{{ $item['key'] }}">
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
                <x-ui.empty-state icon="image" title="No photos" description="No images were uploaded for this farm, its surveys or its visits." />
            @else
                <div class="grid grid-cols-2 gap-2">
                    @foreach ($photos as $photo)
                        <a
                            href="{{ $photo['url'] }}"
                            target="_blank"
                            rel="noopener"
                            class="group overflow-hidden rounded-lg border border-[color:var(--border)] bg-[color:var(--surface-2)]"
                        >
                            <img src="{{ $photo['url'] }}" alt="{{ $photo['caption'] ?? 'Farm photo' }}" loading="lazy" class="h-24 w-full object-cover transition group-hover:opacity-90">
                            @if (! empty($photo['caption']))
                                <span class="block truncate px-2 py-1 text-[11px] text-[color:var(--ink-3)]">{{ $photo['caption'] }}</span>
                            @endif
                        </a>
                    @endforeach
                </div>
            @endif
        </x-ui.card>
    </div>

    <x-ui.card title="Farm surveys" :subtitle="count($related).' survey'.(count($related) === 1 ? '' : 's').' on record'" icon="wheat" class="overflow-hidden" body-class="p-0">
        <x-ui.data-table
            class="rounded-none border-0 shadow-none"
            :columns="7"
            :is-empty="$related === []"
            empty-title="No farm surveys"
            empty-description="No survey has been recorded for this farm yet."
            empty-icon="wheat"
        >
            <x-slot:head>
                <tr>
                    <th>Date</th>
                    <th>Survey</th>
                    <th>Dealer</th>
                    <th>Breed</th>
                    <th>Quantity</th>
                    <th>Production / FCR</th>
                    <th>Status</th>
                </tr>
            </x-slot:head>

            @foreach ($related as $row)
                <tr wire:key="farm-survey-{{ $row['id'] }}">
                    <td class="whitespace-nowrap text-xs">{{ $row['date'] }}</td>
                    <td>
                        @if (! empty($row['url']))
                            <a href="{{ $row['url'] }}" class="font-medium text-[color:var(--brand)] hover:underline">{{ $row['type'] }}</a>
                        @else
                            <span class="font-medium text-[color:var(--ink)]">{{ $row['type'] }}</span>
                        @endif
                        <p class="text-[11px] text-[color:var(--ink-3)]">{{ $row['employee'] }}</p>
                    </td>
                    <td class="text-xs">{{ $row['dealer'] }}</td>
                    <td class="text-xs">{{ $row['breed'] }}</td>
                    <td class="whitespace-nowrap text-xs">{{ $row['quantity'] }}</td>
                    <td class="whitespace-nowrap text-xs">
                        <div>{{ $row['production'] }}</div>
                        <div class="text-[color:var(--ink-3)]">FCR {{ $row['fcr'] }}</div>
                    </td>
                    <td><x-ui.badge :variant="$row['status_variant']" dot>{{ $row['status'] }}</x-ui.badge></td>
                </tr>
            @endforeach
        </x-ui.data-table>
    </x-ui.card>

    <x-ui.card title="Product interest" :subtitle="count($products).' product'.(count($products) === 1 ? '' : 's')" icon="package" class="overflow-hidden" body-class="p-0">
        <x-ui.data-table
            class="rounded-none border-0 shadow-none"
            :columns="5"
            :is-empty="$products === []"
            empty-title="No product lines"
            empty-description="No product demand or competitor lines were captured for this farm."
            empty-icon="package"
        >
            <x-slot:head>
                <tr>
                    <th>Product</th>
                    <th>Brand</th>
                    <th>Category</th>
                    <th>Demand</th>
                    <th>Unit price</th>
                </tr>
            </x-slot:head>

            @foreach ($products as $row)
                <tr wire:key="farm-product-{{ $row['id'] }}">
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
                    <td class="whitespace-nowrap text-xs">{{ $row['demand'] }} {{ $row['unit'] !== '—' ? $row['unit'] : '' }}</td>
                    <td class="whitespace-nowrap text-xs">{{ $row['price'] }}</td>
                </tr>
            @endforeach
        </x-ui.data-table>
    </x-ui.card>
</div>
