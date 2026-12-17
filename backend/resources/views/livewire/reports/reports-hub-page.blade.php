@php
    $cardsBySection = collect($cards)->groupBy('category');

    $searchIndex = collect($cards)->map(fn (array $card): array => [
        'route' => $card['route'],
        'section' => $card['category'] ?? 'field',
        'haystack' => mb_strtolower(implode(' ', array_filter([
            $card['title'] ?? '',
            $card['description'] ?? '',
            $card['keywords'] ?? '',
            $sections[$card['category'] ?? 'field']['title'] ?? '',
        ]))),
    ])->values()->all();
@endphp

<div
    class="app-page zk-fade-in report-page"
    x-data="{
        q: '',
        index: {{ Js::from($searchIndex) }},
        matches(route) {
            const term = this.q.trim().toLowerCase();
            if (term === '') return true;
            const card = this.index.find((item) => item.route === route);
            return card ? card.haystack.includes(term) : true;
        },
        sectionHas(section) {
            const term = this.q.trim().toLowerCase();
            if (term === '') return true;
            return this.index.some((item) => item.section === section && item.haystack.includes(term));
        },
        get noMatches() {
            const term = this.q.trim().toLowerCase();
            return term !== '' && ! this.index.some((item) => item.haystack.includes(term));
        }
    }"
>
    <x-reports.print-header
        title="Reports Hub"
        subtitle="Android Attendance app intelligence for operations"
        :generated-at="$generatedAt"
    />

    {{-- Hero ---------------------------------------------------------------- --}}
    <x-ui.card class="overflow-hidden" body-class="flex flex-col gap-4 sm:gap-5">
        <x-ui.page-header
            eyebrow="Reports Hub"
            title="Field & attendance intelligence"
            description="Live summaries from punches, Android devices, geo trails, and Farm & Dealer activity captured by Attandance_App."
        >
            <x-slot:actions>
                <x-ui.badge variant="neutral" dot>Updated {{ $generatedAt }}</x-ui.badge>
                <x-ui.button variant="ghost" size="sm" icon="refresh" href="{{ route('reports.hub') }}">Refresh</x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>

        <div class="flex flex-col gap-3 border-t border-[color:var(--border)] pt-4 print:hidden sm:flex-row sm:items-center sm:justify-between">
            <div class="relative w-full sm:max-w-sm">
                <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[color:var(--ink-3)]">
                    <x-ui.icon name="search" class="h-4 w-4" />
                </span>
                <input
                    type="search"
                    x-model.debounce.120ms="q"
                    class="ui-input pl-9 pr-9"
                    placeholder="Search reports — attendance, geo, markets…"
                    aria-label="Search reports"
                    autocomplete="off"
                >
                <button
                    type="button"
                    class="ui-icon-btn absolute right-1.5 top-1/2 -translate-y-1/2"
                    x-show="q !== ''"
                    x-cloak
                    @click="q = ''"
                    aria-label="Clear search"
                >
                    <x-ui.icon name="x" class="h-3.5 w-3.5" />
                </button>
            </div>
            <p class="text-xs text-[color:var(--ink-3)]">
                <span class="font-semibold text-[color:var(--ink-2)]">{{ count($cards) }}</span>
                {{ count($cards) === 1 ? 'report' : 'reports' }} available to your role
            </p>
        </div>
    </x-ui.card>

    {{-- Live KPI strip ------------------------------------------------------ --}}
    <div class="ui-kpi-grid">
        <x-ui.stat-card label="Android punches today" :value="$kpis['android_punches_today']" meta="device_type=android" accent="brand" icon="phone" />
        <x-ui.stat-card label="Android punches (7d)" :value="$kpis['android_punches_7d']" meta="last 7 days" accent="emerald" icon="chart" />
        <x-ui.stat-card label="Pending approvals" :value="$kpis['pending_approvals']" meta="all device types" accent="amber" icon="clock" />
        <x-ui.stat-card label="Approved Android devices" :value="$kpis['android_devices_active']" meta="active roster" accent="cyan" icon="cpu" />
        <x-ui.stat-card label="Geo pings today" :value="$kpis['geo_pings_today']" meta="mobile_location_pings" accent="violet" icon="map" />
        <x-ui.stat-card label="Marketing visits today" :value="$kpis['marketing_visits_today']" meta="Farm & Dealer" accent="rose" icon="sparkles" />
    </div>

    {{-- Category sections -------------------------------------------------- --}}
    @foreach ($sections as $sectionKey => $section)
        @php $sectionCards = $cardsBySection->get($sectionKey, collect()); @endphp
        @continue($sectionCards->isEmpty())

        <section class="print:hidden" x-show="sectionHas('{{ $sectionKey }}')">
            <div class="mb-3 flex flex-wrap items-end justify-between gap-2">
                <div class="min-w-0">
                    <h2 class="ui-section-title">
                        <x-ui.icon :name="$section['icon']" class="h-3.5 w-3.5" />
                        {{ $section['title'] }}
                    </h2>
                    <p class="mt-1 text-xs text-[color:var(--ink-3)]">{{ $section['description'] }}</p>
                </div>
                <x-ui.badge variant="neutral">{{ $sectionCards->count() }}</x-ui.badge>
            </div>

            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                @foreach ($sectionCards as $card)
                    <a
                        href="{{ route($card['route']) }}"
                        class="report-hub-card group"
                        x-show="matches('{{ $card['route'] }}')"
                        wire:key="hub-card-{{ $card['route'] }}"
                    >
                        <div class="report-hub-card-accent report-hub-card-accent--{{ $card['accent'] }}"></div>

                        <div class="flex items-start justify-between gap-3">
                            <span class="report-hub-card-icon report-hub-card-icon--{{ $card['accent'] }}">
                                <x-ui.icon :name="$card['icon'] ?? 'chart'" class="h-5 w-5" />
                            </span>

                            @if (! empty($card['metric']))
                                <div class="text-right">
                                    <p class="text-[10px] font-bold uppercase tracking-[0.12em] text-[color:var(--ink-3)]">{{ $card['metric']['label'] }}</p>
                                    <p class="text-xl font-semibold tabular-nums text-[color:var(--ink)]">{{ $card['metric']['value'] }}</p>
                                </div>
                            @endif
                        </div>

                        <h3 class="mt-3 text-[15px] font-semibold text-[color:var(--ink)]">{{ $card['title'] }}</h3>
                        <p class="mt-1.5 text-sm leading-relaxed text-[color:var(--ink-3)]">{{ $card['description'] }}</p>

                        <span class="mt-4 inline-flex items-center gap-1 text-xs font-semibold text-[color:var(--brand)]">
                            Open report
                            <x-ui.icon name="arrow-right" class="h-3.5 w-3.5 transition-transform duration-200 group-hover:translate-x-0.5" />
                        </span>
                    </a>
                @endforeach
            </div>
        </section>
    @endforeach

    @if (count($cards) === 0)
        <div class="print:hidden">
            <x-ui.empty-state
                icon="lock"
                title="No reports available"
                description="Your account does not have permission to open report pages. Ask an administrator for a reports permission."
            />
        </div>
    @endif

    <div class="print:hidden" x-show="noMatches" x-cloak>
        <x-ui.empty-state
            icon="search"
            title="No reports match your search"
            description="Try a different word — for example “attendance”, “geo”, “markets”, or “visits”."
        />
    </div>

    <x-reports.print-signatures />
</div>
