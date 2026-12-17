@php
    $mapId = 'marketVisitDetailMap';
    $narrative = array_filter([
        'Purpose' => $summary['purpose'] ?? '',
        'Objective' => $summary['objective'] ?? '',
        'Findings' => $summary['findings'] ?? '',
        'Feed findings' => $summary['feed_findings'] ?? '',
        'Chicks findings' => $summary['chicks_findings'] ?? '',
        'Result' => $summary['result'] ?? '',
        'Outcome' => $summary['outcome'] ?? '',
        'Next plan' => $summary['next_plan'] ?? '',
        'Notes' => $summary['notes'] ?? '',
    ], fn ($value) => trim((string) $value) !== '');
@endphp

<div
    class="app-page zk-fade-in"
    x-data
    x-init="window.zktecoGoogleMapsKey = {{ Js::from($googleMapsKey) }}; $nextTick(() => window.reportMaps?.initGeo?.({{ Js::from($mapPoints) }}, { elementId: '{{ $mapId }}' }))"
>
    <x-ui.page-header
        eyebrow="Reports · Markets · Visits"
        :title="$summary['visit_no'] ?? 'Visit'"
        :description="$summary['description'] ?? null"
        :back="route('reports.markets.visits')"
        back-label="Market visits report"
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
            @if (! empty($summary['party_url']))
                <x-ui.button :href="$summary['party_url']" variant="outline" size="sm" icon="external-link">
                    Open party
                </x-ui.button>
            @endif
            <x-ui.button :href="route('reports.markets.visits')" variant="ghost" size="sm" icon="arrow-left">
                Back to list
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="grid gap-4 xl:grid-cols-3">
        <div class="flex flex-col gap-4">
            <x-ui.card title="Visit" :subtitle="$summary['date'] ?? null" icon="route">
                <div class="flex items-start gap-3">
                    <x-ui.avatar :name="$summary['party_name'] ?? ''" size="lg" />
                    <div class="min-w-0">
                        <p class="truncate text-base font-semibold text-[color:var(--ink)]">{{ $summary['party_name'] ?? '—' }}</p>
                        <p class="truncate text-xs text-[color:var(--ink-3)]">
                            {{ $summary['party_type'] ?? '—' }} · {{ $summary['market_name'] ?? '—' }}
                        </p>
                        <div class="mt-2 flex flex-wrap items-center gap-1.5">
                            <x-ui.badge :variant="$summary['status_variant'] ?? 'neutral'" dot>{{ $summary['status'] ?? '—' }}</x-ui.badge>
                            <x-ui.badge variant="info">{{ $summary['type'] ?? 'Visit' }}</x-ui.badge>
                            @if ($summary['geo_verified'] ?? false)
                                <x-ui.badge variant="success">Geo verified</x-ui.badge>
                            @else
                                <x-ui.badge variant="neutral">Geo unverified</x-ui.badge>
                            @endif
                        </div>
                    </div>
                </div>

                @if (! empty($summary['party_url']))
                    <x-ui.button :href="$summary['party_url']" variant="ghost" size="xs" icon="external-link" class="mt-3">
                        Open {{ strtolower($summary['party_type'] ?? 'party') }} profile
                    </x-ui.button>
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
            </x-ui.card>

            <x-ui.card title="Plan &amp; outcome" icon="clipboard">
                @if ($narrative === [])
                    <x-ui.empty-state icon="file-text" title="Nothing captured" description="This visit has no purpose, findings or outcome text." />
                @else
                    <dl class="space-y-3">
                        @foreach ($narrative as $label => $value)
                            <div>
                                <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">{{ $label }}</dt>
                                <dd class="mt-0.5 text-sm leading-relaxed text-[color:var(--ink-2)]">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif

                @if (! empty($summary['next_visit_date']))
                    <p class="mt-3 flex items-center gap-2 border-t border-[color:var(--border)] pt-3 text-xs text-[color:var(--ink-3)]">
                        <x-ui.icon name="calendar" class="h-3.5 w-3.5" />
                        Next visit planned {{ $summary['next_visit_date'] }}
                    </p>
                @endif

                <p class="mt-3 text-[11px] text-[color:var(--ink-3)]">
                    Created {{ $summary['created_at'] ?? '—' }} · Updated {{ $summary['updated_at'] ?? '—' }}
                </p>
            </x-ui.card>
        </div>

        <x-ui.card class="overflow-hidden xl:col-span-2" body-class="p-0">
            <x-ui.map-toolbar title="Trail" :subtitle="$geography['coords'] ?? 'No coordinates'">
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
                        label="Visit location"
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
                    <x-ui.empty-state icon="map-pin" title="No GPS captured" description="Neither the check-in, the check-out nor the party carries usable coordinates." />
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
        <x-ui.card class="xl:col-span-2" title="Follow-ups &amp; surveys" subtitle="Everything recorded against this visit" icon="activity">
            @if ($timeline === [])
                <x-ui.empty-state icon="activity" title="Nothing recorded" description="No follow-ups or farm surveys were logged for this visit." />
            @else
                <div class="ui-timeline">
                    @foreach ($timeline as $item)
                        <div class="ui-timeline-item" wire:key="market-visit-timeline-{{ $item['key'] }}">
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
                <x-ui.empty-state icon="image" title="No photos" description="No images were uploaded for this visit." />
            @else
                <div class="grid grid-cols-2 gap-2">
                    @foreach ($photos as $photo)
                        <a
                            href="{{ $photo['url'] }}"
                            target="_blank"
                            rel="noopener"
                            class="group overflow-hidden rounded-lg border border-[color:var(--border)] bg-[color:var(--surface-2)]"
                        >
                            <img src="{{ $photo['url'] }}" alt="{{ $photo['caption'] ?? 'Visit photo' }}" loading="lazy" class="h-24 w-full object-cover transition group-hover:opacity-90">
                            @if (! empty($photo['caption']))
                                <span class="block truncate px-2 py-1 text-[11px] text-[color:var(--ink-3)]">{{ $photo['caption'] }}</span>
                            @endif
                        </a>
                    @endforeach
                </div>
            @endif
        </x-ui.card>
    </div>

    <x-ui.card title="Products observed" :subtitle="count($related).' product line'.(count($related) === 1 ? '' : 's')" icon="package" class="overflow-hidden" body-class="p-0">
        <x-ui.data-table
            class="rounded-none border-0 shadow-none"
            :columns="6"
            :is-empty="$related === []"
            empty-title="No product lines"
            empty-description="No feed or chick observations were recorded on this visit."
            empty-icon="package"
        >
            <x-slot:head>
                <tr>
                    <th>Product</th>
                    <th>Brand / competitor</th>
                    <th>Observation</th>
                    <th>Qty</th>
                    <th>Price</th>
                    <th>Amount</th>
                </tr>
            </x-slot:head>

            @foreach ($related as $row)
                <tr wire:key="market-visit-product-{{ $row['id'] }}">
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
                    <td><x-ui.badge variant="neutral">{{ $row['observation'] }}</x-ui.badge></td>
                    <td class="whitespace-nowrap text-xs">{{ $row['quantity'] }} {{ $row['unit'] !== '—' ? $row['unit'] : '' }}</td>
                    <td class="whitespace-nowrap text-xs">{{ $row['price'] }}</td>
                    <td class="whitespace-nowrap text-xs font-semibold">{{ $row['amount'] }}</td>
                </tr>
            @endforeach
        </x-ui.data-table>
    </x-ui.card>

    <x-ui.card title="Farm surveys in this visit" :subtitle="count($surveys).' survey'.(count($surveys) === 1 ? '' : 's')" icon="wheat" class="overflow-hidden" body-class="p-0">
        <x-ui.data-table
            class="rounded-none border-0 shadow-none"
            :columns="6"
            :is-empty="$surveys === []"
            empty-title="No farm surveys"
            empty-description="No farm survey was captured during this visit."
            empty-icon="wheat"
        >
            <x-slot:head>
                <tr>
                    <th>Farm</th>
                    <th>Date</th>
                    <th>Survey type</th>
                    <th>Farm type</th>
                    <th>Quantity</th>
                    <th>Status</th>
                </tr>
            </x-slot:head>

            @foreach ($surveys as $row)
                <tr wire:key="market-visit-survey-{{ $row['id'] }}">
                    <td>
                        @if (! empty($row['url']))
                            <a href="{{ $row['url'] }}" class="font-medium text-[color:var(--brand)] hover:underline">{{ $row['farm'] }}</a>
                        @else
                            <span class="font-medium text-[color:var(--ink)]">{{ $row['farm'] }}</span>
                        @endif
                    </td>
                    <td class="whitespace-nowrap text-xs">{{ $row['date'] }}</td>
                    <td class="text-xs">{{ $row['type'] }}</td>
                    <td class="text-xs">{{ $row['farm_type'] }}</td>
                    <td class="whitespace-nowrap text-xs">{{ $row['quantity'] }}</td>
                    <td><x-ui.badge :variant="$row['status_variant']" dot>{{ $row['status'] }}</x-ui.badge></td>
                </tr>
            @endforeach
        </x-ui.data-table>
    </x-ui.card>
</div>
