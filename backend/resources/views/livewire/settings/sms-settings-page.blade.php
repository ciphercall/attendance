<div class="app-page zk-fade-in">
    <x-ui.page-header
        eyebrow="Settings"
        title="SMS Settings"
        description="Configure outbound SMS providers and sender identities."
    />

    <div class="ui-kpi-grid">
        <x-ui.stat-card
            label="Providers"
            :value="number_format($stats['total'])"
            icon="phone"
            accent="brand"
            meta="Configured gateways"
        />
        <x-ui.stat-card
            label="Active"
            :value="number_format($stats['active'])"
            icon="check-circle"
            accent="emerald"
            meta="Available for sending"
        />
    </div>

    @if ($canManage)
        <x-ui.card title="Add provider" icon="phone" subtitle="API keys are stored as entered and never shown in full in the table.">
            <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                <x-ui.field label="Provider" for="sms-provider" :error="$errors->first('provider')">
                    <x-ui.input id="sms-provider" type="text" wire:model.defer="provider" placeholder="e.g. Semaphore" autocomplete="off" />
                </x-ui.field>

                <x-ui.field label="API key" for="sms-api-key" hint="Toggle the eye to check what you typed." :error="$errors->first('api_key')">
                    <div class="relative" x-data="{ reveal: false }">
                        <x-ui.input
                            id="sms-api-key"
                            type="password"
                            x-bind:type="reveal ? 'text' : 'password'"
                            wire:model.defer="api_key"
                            placeholder="••••••••"
                            class="pr-11 font-mono"
                            autocomplete="new-password"
                        />
                        <button
                            type="button"
                            class="ui-icon-btn absolute right-1 top-1/2 -translate-y-1/2"
                            @click="reveal = !reveal"
                            :aria-label="reveal ? 'Hide API key' : 'Show API key'"
                        >
                            <x-ui.icon name="eye" class="h-4 w-4" x-show="!reveal" />
                            <x-ui.icon name="eye-off" class="h-4 w-4" x-show="reveal" x-cloak />
                        </button>
                    </div>
                </x-ui.field>

                <x-ui.field label="Sender ID" for="sms-sender" hint="Optional. Shown to recipients." :error="$errors->first('sender')">
                    <x-ui.input id="sms-sender" type="text" wire:model.defer="sender" placeholder="Attendance" autocomplete="off" />
                </x-ui.field>
            </div>

            <div class="mt-4 flex flex-wrap justify-end gap-2">
                <x-ui.button icon="plus" wire:click="save" wire:loading.attr="disabled">Add provider</x-ui.button>
            </div>
        </x-ui.card>
    @endif

    <x-ui.data-table
        :columns="$canManage ? 5 : 4"
        :isEmpty="$rows->isEmpty()"
        :loading="true"
        empty-title="No SMS providers"
        empty-description="Add a provider above to start sending messages."
        empty-icon="phone"
    >
        <x-slot:head>
            <tr>
                <th scope="col">Provider</th>
                <th scope="col">API key</th>
                <th scope="col">Sender</th>
                <th scope="col">Status</th>
                @if ($canManage)
                    <th scope="col" class="text-right">Actions</th>
                @endif
            </tr>
        </x-slot:head>

        @foreach ($rows as $row)
            <tr wire:key="sms-row-{{ $row->id }}">
                <td>
                    <div class="flex items-center gap-2.5">
                        <span class="ui-stat-icon ui-accent-cyan h-8 w-8 rounded-lg">
                            <x-ui.icon name="send" class="h-4 w-4" />
                        </span>
                        <div class="min-w-0">
                            <p class="font-semibold text-[color:var(--ink)]">{{ $row->provider }}</p>
                            <p class="text-[11px] text-[color:var(--ink-3)]">Added {{ $row->created_at?->format('d M Y') ?? '—' }}</p>
                        </div>
                    </div>
                </td>

                <td x-data="{ reveal: false }">
                    @if ($row->api_key)
                        <div class="flex items-center gap-1.5">
                            <span class="ui-code" x-show="!reveal">••••••••{{ $keyHints[$row->id] ?? '' }}</span>
                            <span class="ui-code" x-show="reveal" x-cloak>{{ $row->api_key }}</span>
                            <button
                                type="button"
                                class="ui-icon-btn h-6 w-6"
                                @click="reveal = !reveal"
                                :aria-label="reveal ? 'Hide API key' : 'Show API key'"
                            >
                                <x-ui.icon name="eye" class="h-3.5 w-3.5" x-show="!reveal" />
                                <x-ui.icon name="eye-off" class="h-3.5 w-3.5" x-show="reveal" x-cloak />
                            </button>
                        </div>
                    @else
                        <span class="ui-muted text-xs">Not set</span>
                    @endif
                </td>

                <td>
                    @if ($row->sender)
                        <span class="ui-code">{{ $row->sender }}</span>
                    @else
                        <span class="ui-muted text-xs">—</span>
                    @endif
                </td>

                <td>
                    <div class="flex items-center gap-2">
                        @if ($canManage)
                            <x-ui.switch :on="$row->is_active" click="toggle({{ $row->id }})" label="Toggle provider" />
                        @endif
                        <x-ui.badge :variant="$row->is_active ? 'success' : 'danger'" dot>
                            {{ $row->is_active ? 'Active' : 'Inactive' }}
                        </x-ui.badge>
                    </div>
                </td>

                @if ($canManage)
                    <td class="text-right">
                        <x-ui.action-menu>
                            <x-ui.action-menu-item icon="refresh" wire-click="toggle({{ $row->id }})">
                                {{ $row->is_active ? 'Deactivate' : 'Activate' }}
                            </x-ui.action-menu-item>
                            <div class="ui-dropdown-divider"></div>
                            <x-ui.action-menu-item icon="trash" danger wire-click="confirmDelete({{ $row->id }})">
                                Delete provider
                            </x-ui.action-menu-item>
                        </x-ui.action-menu>
                    </td>
                @endif
            </tr>
        @endforeach

        <x-slot:footer>
            <x-zkteco.pager :paginator="$rows" />
        </x-slot:footer>
    </x-ui.data-table>

    {{-- Delete confirmation ----------------------------------------------- --}}
    @if ($deletingId)
        <x-ui.modal
            title="Delete SMS provider?"
            subtitle="Outbound messages will stop using this gateway."
            max-width="max-w-md"
            close="cancelDelete"
        >
            <p class="text-sm text-[color:var(--ink-2)]">
                You are about to delete
                <strong class="text-[color:var(--ink)]">{{ $deletingProvider?->provider ?? 'this provider' }}</strong>.
                This action cannot be undone.
            </p>

            <x-slot:footer>
                <x-ui.button variant="secondary" wire:click="cancelDelete">Cancel</x-ui.button>
                <x-ui.button variant="danger" icon="trash" wire:click="deleteConfirmed">Delete provider</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    @endif
</div>
