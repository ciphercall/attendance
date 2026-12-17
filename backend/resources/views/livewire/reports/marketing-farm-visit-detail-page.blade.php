@php
    $mapId = 'farmVisitDetailMap';
    $findings = array_filter([
        'Disease' => ($summary['disease_present'] ?? false)
            ? (($summary['disease_details'] ?? '') !== '' ? $summary['disease_details'] : 'Disease reported')
            : '',
        'Problems' => $summary['problems'] ?? '',
        'Recommendation' => $summary['recommendation'] ?? '',
        'Notes' => $summary['notes'] ?? '',
        'Comments' => $summary['comments'] ?? '',
        'Visit outcome' => $summary['visit_outcome'] ?? '',
    ], fn ($value) => trim((string) $value) !== '');
@endphp

<div
    class="app-page zk-fade-in"
    x-data
    x-init="window.zktecoGoogleMapsKey = {{ Js::from($googleMapsKey) }}; $nextTick(() => window.reportMaps?.initGeo?.({{ Js::from($mapPoints) }}, { elementId: '{{ $mapId }}' }))"
>
    <x-ui.page-header
        eyebrow="Reports · Farms · Surveys"
        :title="'Survey '.($summary['date'] ?? '')"
        :description="$summary['description'] ?? null"
        :back="route('reports.farms.visits')"
        back-label="Farm visits report"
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
            @if (! empty($summary['farm_url']))
                <x-ui.button :href="$summary['farm_url']" variant="outline" size="sm" icon="wheat">
                    Open farm
                </x-ui.button>
            @endif
            <x-ui.button :href="route('reports.farms.visits')" variant="ghost" size="sm" icon="arrow-left">
                Back to list
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="grid gap-4 xl:grid-cols-3">
        <div class="flex flex-col gap-4">
            <x-ui.card title="Survey" :subtitle="$summary['type'] ?? null" icon="wheat">
                <div class="flex items-start gap-3">
                    <x-ui.avatar :name="$summary['farm_name'] ?? ''" size="lg" />
                    <div class="min-w-0">
                        <p class="truncate text-base font-semibold text-[color:var(--ink)]">{{ $summary['farm_name'] ?? '—' }}</p>
                        <p class="truncate text-xs text-[color:var(--ink-3)]">
                            {{ $summary['visit_type'] ?? '—' }} · {{ $summary['farm_type'] ?? '—' }} · {{ $summary['farm_market'] ?? '—' }}
                        </p>
                        <div class="mt-2 flex flex-wrap items-center gap-1.5">
                            <x-ui.badge :variant="$summary['status_variant'] ?? 'neutral'" dot>{{ $summary['status'] ?? '—' }}</x-ui.badge>
                            <x-ui.badge variant="brand">{{ $summary['type'] ?? 'Survey' }}</x-ui.badge>
                            <x-ui.badge variant="info">{{ $summary['visit_type'] ?? '—' }}</x-ui.badge>
                            @if ($summary['disease_present'] ?? false)
                                <x-ui.badge variant="danger">Disease</x-ui.badge>
                            @endif
                            @if ($summary['visit_geo_verified'] ?? false)
                                <x-ui.badge variant="success">Geo verified</x-ui.badge>
                            @endif
                        </div>
                    </div>
                </div>

                @if (! empty($summary['farm_url']) || ! empty($summary['dealer_url']))
                    <div class="mt-3 flex flex-wrap gap-1.5">
                        @if (! empty($summary['farm_url']))
                            <x-ui.button :href="$summary['farm_url']" variant="ghost" size="xs" icon="external-link">
                                Farm profile
                            </x-ui.button>
                        @endif
                        @if (! empty($summary['dealer_url']))
                            <x-ui.button :href="$summary['dealer_url']" variant="ghost" size="xs" icon="external-link">
                                Dealer profile
                            </x-ui.button>
                        @endif
                    </div>
                @endif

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

                <dl class="mt-4 grid grid-cols-2 gap-x-4 gap-y-2 border-t border-[color:var(--border)] pt-3">
                    <div>
                        <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Dealer</dt>
                        <dd class="truncate text-sm text-[color:var(--ink-2)]">{{ $summary['dealer_name'] ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Visit no</dt>
                        <dd class="truncate text-sm text-[color:var(--ink-2)]">{{ $summary['visit_no'] ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Visit status</dt>
                        <dd class="text-sm text-[color:var(--ink-2)]">{{ $summary['visit_status'] ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Surveyed by</dt>
                        <dd class="truncate text-sm text-[color:var(--ink-2)]">{{ $summary['employee'] ?? '—' }}</dd>
                    </div>
                </dl>

                @if (($summary['ratings'] ?? []) !== [])
                    <div class="mt-3 border-t border-[color:var(--border)] pt-3">
                        <p class="ui-section-title">Ratings</p>
                        <dl class="mt-2 grid grid-cols-2 gap-x-4 gap-y-2">
                            @foreach ($summary['ratings'] as $rating)
                                <div>
                                    <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">{{ $rating['label'] }}</dt>
                                    <dd class="text-sm text-[color:var(--ink-2)]">{{ $rating['value'] }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    </div>
                @endif
            </x-ui.card>

            <x-ui.card title="Findings" icon="file-text">
                @if ($findings === [])
                    <x-ui.empty-state icon="file-text" title="Nothing captured" description="This survey carries no findings, recommendation or notes." />
                @else
                    <dl class="space-y-3">
                        @foreach ($findings as $label => $value)
                            <div>
                                <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">{{ $label }}</dt>
                                <dd class="mt-0.5 text-sm leading-relaxed text-[color:var(--ink-2)]">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif

                <p class="mt-3 border-t border-[color:var(--border)] pt-3 text-[11px] text-[color:var(--ink-3)]">
                    Created {{ $summary['created_at'] ?? '—' }} · Updated {{ $summary['updated_at'] ?? '—' }}
                </p>
            </x-ui.card>
        </div>

        <x-ui.card class="overflow-hidden xl:col-span-2" body-class="p-0">
            <x-ui.map-toolbar title="Survey location" :subtitle="$geography['coords'] ?? 'No coordinates'">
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

                @if (($summary['context'] ?? []) !== [])
                    <div class="border-t border-[color:var(--border)] pt-3">
                        <p class="ui-section-title">Flock context</p>
                        <dl class="mt-2 grid grid-cols-2 gap-x-4 gap-y-2 sm:grid-cols-4">
                            @foreach ($summary['context'] as $row)
                                <div class="min-w-0">
                                    <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">{{ $row['label'] }}</dt>
                                    <dd class="truncate text-sm text-[color:var(--ink-2)]">{{ $row['value'] }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    </div>
                @endif

                @unless ($geography['has_geo'] ?? false)
                    <x-ui.empty-state icon="map-pin" title="No GPS captured" description="Neither the survey visit nor the farm carries usable coordinates." />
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
        <x-ui.card class="xl:col-span-2" title="Follow-ups" subtitle="Actions raised from this survey" icon="activity">
            @if ($timeline === [])
                <x-ui.empty-state icon="activity" title="No follow-ups" description="No follow-up action was raised from this survey visit." />
            @else
                <div class="ui-timeline">
                    @foreach ($timeline as $item)
                        <div class="ui-timeline-item" wire:key="farm-visit-timeline-{{ $item['key'] }}">
                            <span class="ui-timeline-dot" aria-hidden="true"></span>
                            <div class="flex flex-wrap items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <p class="flex flex-wrap items-center gap-2 text-sm font-semibold text-[color:var(--ink)]">
                                        <x-ui.icon :name="$item['icon']" class="h-3.5 w-3.5 text-[color:var(--ink-3)]" />
                                        {{ $item['title'] }}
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
                                    <p class="font-mono text-[11px] text-[color:var(--ink-3)]">{{ $item['date'] }}</p>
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
                <x-ui.empty-state icon="image" title="No photos" description="No images were uploaded for this survey or its visit." />
            @else
                <div class="grid grid-cols-2 gap-2">
                    @foreach ($photos as $photo)
                        <a
                            href="{{ $photo['url'] }}"
                            target="_blank"
                            rel="noopener"
                            class="group overflow-hidden rounded-lg border border-[color:var(--border)] bg-[color:var(--surface-2)]"
                        >
                            <img src="{{ $photo['url'] }}" alt="{{ $photo['caption'] ?? 'Survey photo' }}" loading="lazy" class="h-24 w-full object-cover transition group-hover:opacity-90">
                            @if (! empty($photo['caption']))
                                <span class="block truncate px-2 py-1 text-[11px] text-[color:var(--ink-3)]">{{ $photo['caption'] }}</span>
                            @endif
                        </a>
                    @endforeach
                </div>
            @endif
        </x-ui.card>
    </div>

    <x-ui.card title="Survey metrics" :subtitle="count($related).' extra metric'.(count($related) === 1 ? '' : 's').' captured'" icon="list" class="overflow-hidden" body-class="p-0">
        <x-ui.data-table
            class="rounded-none border-0 shadow-none"
            :columns="4"
            :is-empty="$related === []"
            empty-title="No extra metrics"
            empty-description="This survey carries only the standard farm fields shown above."
            empty-icon="list"
        >
            <x-slot:head>
                <tr>
                    <th>Metric</th>
                    <th>Value</th>
                    <th>Unit</th>
                    <th>Remarks</th>
                </tr>
            </x-slot:head>

            @foreach ($related as $row)
                <tr wire:key="farm-visit-metric-{{ $row['id'] }}">
                    <td class="font-medium text-[color:var(--ink)]">{{ $row['label'] }}</td>
                    <td class="whitespace-nowrap text-xs">{{ $row['value'] }}</td>
                    <td class="whitespace-nowrap text-xs">{{ $row['unit'] }}</td>
                    <td class="text-xs">{{ $row['remarks'] !== '' ? $row['remarks'] : '—' }}</td>
                </tr>
            @endforeach
        </x-ui.data-table>
    </x-ui.card>
</div>
