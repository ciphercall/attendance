@php
    $isSecretRow = static function (array $row): bool {
        return (bool) preg_match('/key|token|secret|password/i', (string) ($row['key'] ?? '').' '.(string) ($row['label'] ?? ''));
    };

    $endpointCount = count($endpointRows);
@endphp

<div class="app-page zk-fade-in">
    <x-ui.page-header
        eyebrow="Settings"
        title="Mobile App API Settings"
        description="Configure API endpoints and feature flags consumed by the Attendance Android app. No hardcoded URLs in the app — all mappings are served from this dashboard."
    >
        <x-slot:actions>
            @if ($canEdit)
                <x-ui.button icon="check" wire:click="save">Save</x-ui.button>
            @endif
            @if ($canView)
                <x-ui.button variant="secondary" icon="file-text" wire:click="previewConfig">Preview config</x-ui.button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    @if (session('status'))
        <div class="flex items-start gap-2 rounded-xl border border-[color:var(--border)] bg-[color:var(--success-soft)] px-3 py-2 text-sm text-[color:var(--success-ink)]">
            <x-ui.icon name="check-circle" class="mt-0.5 h-4 w-4 shrink-0" />
            <span>{{ session('status') }}</span>
        </div>
    @endif

    @if (session('error'))
        <div class="flex items-start gap-2 rounded-xl border border-[color:var(--border)] bg-[color:var(--danger-soft)] px-3 py-2 text-sm text-[color:var(--danger-ink)]">
            <x-ui.icon name="alert-circle" class="mt-0.5 h-4 w-4 shrink-0" />
            <span>{{ session('error') }}</span>
        </div>
    @endif

    <div class="ui-kpi-grid">
        <x-ui.stat-card label="Endpoints" :value="$endpointCount" meta="served to the app" icon="list" accent="brand" />
        <x-ui.stat-card label="Enabled endpoints" :value="collect($endpointRows)->where('enabled', true)->count()" meta="active mappings" icon="check-circle" accent="emerald" />
        <x-ui.stat-card label="Geo interval" :value="$geoIntervalMinutes.' min'" meta="location push cadence" icon="map-pin" accent="cyan" />
    </div>

    <x-ui.card title="Base URLs" subtitle="HRM (leave, auth, face) and ZKTeco (attendance, geo, devices)" icon="server">
        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
            <div>
                <x-ui.field
                    label="HRM Base URL"
                    for="hrm_base_url"
                    hint="Health check calls /api/v1/mobile/app-config on this host."
                    :error="$errors->first('hrmBaseUrl')"
                >
                    <div class="flex items-center gap-1">
                        <input id="hrm_base_url" wire:model.defer="hrmBaseUrl" type="url" class="ui-input w-full" placeholder="http://127.0.0.1:8020" @disabled(!$canEdit)>
                        <x-ui.copy-button :value="$hrmBaseUrl" label="Copy HRM base URL" />
                    </div>
                </x-ui.field>
                <div class="mt-2 flex flex-wrap items-center gap-2">
                    @if ($canView)
                        <x-ui.button variant="secondary" size="xs" icon="bolt" wire:click="testHrmConnection">Test connection</x-ui.button>
                    @endif
                    @if (filled($hrmTestState))
                        <x-ui.badge :variant="$hrmTestState === 'ok' ? 'success' : 'danger'" dot>
                            {{ $hrmTestState === 'ok' ? 'Reachable' : 'Unreachable' }}
                        </x-ui.badge>
                    @endif
                </div>
                @if (filled($hrmTestMessage))
                    <p class="ui-hint">{{ $hrmTestMessage }}</p>
                @endif
            </div>

            <div>
                <x-ui.field
                    label="ZKTeco Base URL"
                    for="zkteco_base_url"
                    hint="Bootstrap URL the Android app uses on first launch."
                    :error="$errors->first('zktecoBaseUrl')"
                >
                    <div class="flex items-center gap-1">
                        <input id="zkteco_base_url" wire:model.defer="zktecoBaseUrl" type="url" class="ui-input w-full" placeholder="http://127.0.0.1:8111" @disabled(!$canEdit)>
                        <x-ui.copy-button :value="$zktecoBaseUrl" label="Copy ZKTeco base URL" />
                    </div>
                </x-ui.field>
                <div class="mt-2 flex flex-wrap items-center gap-2">
                    @if ($canView)
                        <x-ui.button variant="secondary" size="xs" icon="bolt" wire:click="testZktecoConnection">Test connection</x-ui.button>
                    @endif
                    @if (filled($zktecoTestState))
                        <x-ui.badge :variant="$zktecoTestState === 'ok' ? 'success' : 'danger'" dot>
                            {{ $zktecoTestState === 'ok' ? 'Reachable' : 'Unreachable' }}
                        </x-ui.badge>
                    @endif
                </div>
                @if (filled($zktecoTestMessage))
                    <p class="ui-hint">{{ $zktecoTestMessage }}</p>
                @endif
            </div>
        </div>
    </x-ui.card>

    <x-ui.card title="Feature switches" subtitle="Published to the Android app through GET /api/v1/mobile/app-config" icon="sliders">
        <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
            <div class="rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-3">
                <label class="flex items-start gap-2 text-sm text-[color:var(--ink)]">
                    <input type="checkbox" wire:model.defer="salesEnabled" class="ui-checkbox mt-0.5" @disabled(!$canEdit)>
                    <span>
                        <span class="font-medium">Sales module</span>
                        <span class="block text-xs text-[color:var(--ink-3)]">Enables dealer / market visit flows in the app.</span>
                    </span>
                </label>
            </div>
            <div class="rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-3">
                <label class="flex items-start gap-2 text-sm text-[color:var(--ink)]">
                    <input type="checkbox" wire:model.defer="paymentEnabled" class="ui-checkbox mt-0.5" @disabled(!$canEdit)>
                    <span>
                        <span class="font-medium">Payment module</span>
                        <span class="block text-xs text-[color:var(--ink-3)]">Shows payment collection screens.</span>
                    </span>
                </label>
            </div>
            <div class="rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-3">
                <label class="flex items-start gap-2 text-sm text-[color:var(--ink)]">
                    <input type="checkbox" wire:model.defer="geoTrackingEnabled" class="ui-checkbox mt-0.5" @disabled(!$canEdit)>
                    <span>
                        <span class="font-medium">Geo tracking</span>
                        <span class="block text-xs text-[color:var(--ink-3)]">Collects punch location + trail points.</span>
                    </span>
                </label>
            </div>
        </div>

        <div class="mt-4 max-w-xs">
            <x-ui.field
                label="Geo interval (minutes)"
                for="geo_interval_minutes"
                hint="How often the app pushes a location point (1 – 60)."
                :error="$errors->first('geoIntervalMinutes')"
            >
                <input id="geo_interval_minutes" wire:model.defer="geoIntervalMinutes" type="number" min="1" max="60" class="ui-input w-full" @disabled(!$canEdit)>
            </x-ui.field>
        </div>
    </x-ui.card>

    <div>
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 class="text-sm font-semibold text-[color:var(--ink)]">API Endpoints</h2>
                <p class="text-xs text-[color:var(--ink-3)]">Relative paths are combined with the base URLs above.</p>
            </div>
            <x-ui.badge variant="neutral">{{ $endpointCount }} endpoints</x-ui.badge>
        </div>

        <x-ui.data-table
            :columns="7"
            :isEmpty="$endpointCount === 0"
            empty-title="No endpoint mappings yet"
            empty-description="Endpoint rows are seeded with the mobile app config; reload the page if they are missing."
            empty-icon="list"
        >
            <x-slot:head>
                <tr>
                    <th>Key</th>
                    <th>Label</th>
                    <th>Backend</th>
                    <th>Method</th>
                    <th>Path</th>
                    <th>On</th>
                    <th class="text-right">Actions</th>
                </tr>
            </x-slot:head>

            @foreach ($endpointRows as $index => $row)
                @php
                    $secret = $isSecretRow($row);
                    $backend = strtolower((string) ($row['backend'] ?? ''));
                    $testMethod = $backend === 'hrm' ? 'testHrmConnection' : 'testZktecoConnection';
                @endphp
                <tr wire:key="endpoint-{{ $row['id'] }}">
                    <td class="font-mono text-xs text-[color:var(--ink-2)]">{{ $row['key'] }}</td>
                    <td class="text-[color:var(--ink)]">{{ $row['label'] }}</td>
                    <td>
                        <x-ui.badge variant="info">{{ $row['backend'] }}</x-ui.badge>
                    </td>
                    <td>
                        @if ($canEdit)
                            <x-ui.input wire:model.defer="endpointRows.{{ $index }}.method" type="text" class="!py-1 !text-xs w-20" />
                        @else
                            <span class="font-mono text-xs text-[color:var(--ink-2)]">{{ $row['method'] }}</span>
                        @endif
                    </td>
                    <td>
                        @if ($canEdit && $secret)
                            <div x-data="{ show: false }" class="flex items-center gap-1">
                                <input
                                    wire:model.defer="endpointRows.{{ $index }}.path_or_value"
                                    type="password"
                                    x-bind:type="show ? 'text' : 'password'"
                                    class="ui-input !py-1 !text-xs font-mono w-full min-w-[200px]"
                                    autocomplete="off"
                                >
                                <button type="button" class="ui-icon-btn" @click="show = !show" :aria-label="show ? 'Hide value' : 'Reveal value'">
                                    <x-ui.icon name="eye" class="h-3.5 w-3.5" x-show="!show" />
                                    <x-ui.icon name="eye-off" class="h-3.5 w-3.5" x-show="show" x-cloak />
                                </button>
                            </div>
                        @elseif ($canEdit)
                            <x-ui.input wire:model.defer="endpointRows.{{ $index }}.path_or_value" type="text" class="!py-1 !text-xs font-mono w-full min-w-[200px]" />
                        @elseif ($secret)
                            <div x-data="{ show: false }" class="flex items-center gap-1">
                                <span class="font-mono text-xs text-[color:var(--ink-2)]" x-show="!show">••••••••</span>
                                <span class="font-mono text-xs text-[color:var(--ink-2)]" x-show="show" x-cloak>{{ $row['path_or_value'] }}</span>
                                <button type="button" class="ui-icon-btn" @click="show = !show" :aria-label="show ? 'Hide value' : 'Reveal value'">
                                    <x-ui.icon name="eye" class="h-3.5 w-3.5" x-show="!show" />
                                    <x-ui.icon name="eye-off" class="h-3.5 w-3.5" x-show="show" x-cloak />
                                </button>
                            </div>
                        @else
                            <span class="font-mono text-xs text-[color:var(--ink-2)]">{{ $row['path_or_value'] }}</span>
                        @endif
                    </td>
                    <td>
                        @if ($canEdit)
                            <input type="checkbox" wire:model.defer="endpointRows.{{ $index }}.enabled" class="ui-checkbox">
                        @else
                            <x-ui.badge :variant="$row['enabled'] ? 'success' : 'danger'" dot>
                                {{ $row['enabled'] ? 'Yes' : 'No' }}
                            </x-ui.badge>
                        @endif
                    </td>
                    <td>
                        <div class="flex items-center justify-end gap-1">
                            <x-ui.copy-button :value="$row['path_or_value']" label="Copy path" />
                            @if ($canView)
                                <x-ui.button variant="ghost" size="xs" icon="bolt" wire:click="{{ $testMethod }}">Test</x-ui.button>
                            @endif
                        </div>
                    </td>
                </tr>
            @endforeach

            <x-slot:footer>
                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-[color:var(--border)] px-3 py-2">
                    <p class="ui-hint !mt-0">Relative paths are combined with the matching base URL. Values containing keys or tokens are masked.</p>
                    @if ($canEdit)
                        <x-ui.button size="sm" icon="check" wire:click="save">Save settings</x-ui.button>
                    @endif
                </div>
            </x-slot:footer>
        </x-ui.data-table>
    </div>

    <div class="grid grid-cols-1 gap-4 xl:grid-cols-2">
        <x-ui.card title="Google Maps (web reports)" subtitle="Geo Tracking trail map only. Never sent to the Android app." icon="map">
            <p class="text-sm text-[color:var(--ink-2)]">
                Save the Maps JavaScript API key on the dedicated page (GitHub apply does not copy
                <code class="rounded bg-[color:var(--surface-2)] px-1 font-mono text-xs">.env</code>). After apply, open that page first so php-fpm reloads, then Geo Tracking.
            </p>
            <x-slot:footer>
                <a href="/zkteco-maps-key.php" class="inline-flex items-center gap-1 text-sm font-medium text-[color:var(--brand)] hover:opacity-80">
                    <x-ui.icon name="key" class="h-4 w-4" />
                    Open /zkteco-maps-key.php
                    <x-ui.icon name="arrow-up-right" class="h-3.5 w-3.5" />
                </a>
            </x-slot:footer>
        </x-ui.card>

        <x-ui.card title="Android Bootstrap" subtitle="First-launch URL" icon="phone">
            <p class="text-sm text-[color:var(--ink-2)]">
                The Android app only needs this ZKTeco base URL once at first launch. It then fetches
                <code class="rounded bg-[color:var(--surface-2)] px-1 font-mono text-xs">GET /api/v1/mobile/app-config</code>
                to resolve all other endpoints dynamically.
            </p>
            <div class="mt-3 flex items-center gap-2 rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-2">
                <span class="min-w-0 flex-1 break-all font-mono text-xs text-[color:var(--brand)]">{{ rtrim($zktecoBaseUrl, '/') }}/api/v1/mobile/app-config</span>
                <x-ui.copy-button :value="rtrim($zktecoBaseUrl, '/').'/api/v1/mobile/app-config'" label="Copy bootstrap URL" />
            </div>
        </x-ui.card>
    </div>

    @if ($showConfigPreview)
        <x-ui.modal
            title="Config Preview"
            subtitle="GET /api/v1/mobile/app-config"
            max-width="max-w-3xl"
            close="closeConfigPreview"
        >
            <pre class="max-h-[60vh] overflow-auto rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-inset)] p-4 text-xs text-[color:var(--ink-2)]">{{ $configPreview ?? session('config_preview') }}</pre>
            <x-slot:footer>
                <x-ui.copy-button :value="$configPreview ?? session('config_preview')" label="Copy JSON" />
                <x-ui.button variant="secondary" icon="x" wire:click="closeConfigPreview">Close</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    @endif
</div>
