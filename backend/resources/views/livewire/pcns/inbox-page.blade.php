<div class="app-page zk-fade-in">
    <x-ui.page-header
        eyebrow="Notifications"
        title="Inbox"
        description="Device and attendance alerts delivered to your account."
    >
        <x-slot:actions>
            @if ($sandbox)
                <x-ui.badge variant="warning" dot>Sandbox</x-ui.badge>
            @endif
            @if ($manage)
                <a href="{{ route('pcns.notifications.rules') }}" class="ui-btn-secondary ui-btn-sm">
                    <x-ui.icon name="sliders" class="h-3.5 w-3.5" />
                    Rules
                </a>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    @if ($error !== '')
        <div class="pcns-notice pcns-notice-danger" role="alert">{{ $error }}</div>
    @endif

    @if (! $enabled)
        <div class="ui-card">
            <div class="ui-empty">
                <span class="ui-empty-icon"><x-ui.icon name="inbox" class="h-5 w-5" /></span>
                <p class="text-sm font-semibold text-[color:var(--ink)]">Notifications are switched off</p>
                <p class="max-w-md">
                    The PCNS integration is disabled for this environment
                    (<code class="ui-code">PCNS_ENABLED=false</code>). Enable it with this
                    instance's hub credentials to receive device and attendance alerts.
                </p>
            </div>
        </div>
    @else
        <div class="ui-card pcns-toolbar">
            <div class="pcns-tabs" role="tablist" aria-label="Inbox filter">
                <button type="button" role="tab" class="pcns-tab {{ $filter === 'all' ? 'pcns-tab-active' : '' }}"
                    aria-selected="{{ $filter === 'all' ? 'true' : 'false' }}" wire:click="$set('filter', 'all')">
                    All
                </button>
                <button type="button" role="tab" class="pcns-tab {{ $filter === 'unread' ? 'pcns-tab-active' : '' }}"
                    aria-selected="{{ $filter === 'unread' ? 'true' : 'false' }}" wire:click="$set('filter', 'unread')">
                    Unread
                    @if ($unread > 0)
                        <span class="pcns-count">{{ $unread > 99 ? '99+' : $unread }}</span>
                    @endif
                </button>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <label class="ui-label sr-only" for="pcns-priority">Priority</label>
                <select id="pcns-priority" class="ui-select pcns-select" wire:model.live="priority">
                    <option value="">All priorities</option>
                    @foreach ($priorities as $key => $labels)
                        <option value="{{ $key }}">{{ $labels[$lang] ?? $labels['en'] }}</option>
                    @endforeach
                </select>

                <button type="button" class="ui-btn-secondary ui-btn-sm" wire:click="refreshInbox" wire:loading.attr="disabled">
                    <x-ui.icon name="refresh" class="h-3.5 w-3.5" />
                    Refresh
                </button>
                <button type="button" class="ui-btn-primary ui-btn-sm" wire:click="markAllRead" wire:loading.attr="disabled">
                    <x-ui.icon name="check-circle" class="h-3.5 w-3.5" />
                    Mark all read
                </button>
            </div>
        </div>

        @if ($loaded && $items === [])
            <div class="ui-card">
                <div class="ui-empty">
                    <span class="ui-empty-icon"><x-ui.icon name="inbox" class="h-5 w-5" /></span>
                    <p class="text-sm font-semibold text-[color:var(--ink)]">Nothing to review</p>
                    <p>
                        {{ $filter === 'unread' ? 'Every notification has been read.' : 'Alerts appear here as soon as your rules fire.' }}
                    </p>
                </div>
            </div>
        @endif

        @if ($items !== [])
            <div class="ui-card pcns-list" wire:loading.class="pcns-list-loading">
                @foreach ($items as $item)
                    @php
                        $title = $item['title'][$lang] ?? $item['title']['en'] ?? '';
                        $title = $title !== '' ? $title : ($item['title']['en'] ?? '');
                        $body = $item['body'][$lang] ?? $item['body']['en'] ?? '';
                        $body = $body !== '' ? $body : ($item['body']['en'] ?? '');
                        $priorityLabels = $priorities[$item['priority']] ?? ['en' => $item['priority'], 'bn' => $item['priority']];
                        $linkable = $item['route_key'] !== null && $item['record_id'] !== null;
                    @endphp
                    <div class="pcns-row {{ $item['unread'] ? 'pcns-row-unread' : '' }}" wire:key="pcns-item-{{ $item['id'] }}">
                        <button
                            type="button"
                            class="pcns-row-main"
                            @if ($linkable)
                                wire:click="open({{ $item['id'] }}, @js($item['route_key']), @js($item['record_id']))"
                            @else
                                wire:click="markRead({{ $item['id'] }})"
                            @endif
                        >
                            <span class="pcns-row-icon" data-level="{{ $item['priority'] }}">
                                <x-ui.icon name="{{ $item['unread'] ? 'inbox' : 'check-circle' }}" class="h-4 w-4" />
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="pcns-row-title">
                                    {{ $title }}
                                    @if ($item['unread'])
                                        <span class="pcns-dot" aria-label="Unread"></span>
                                    @endif
                                </span>
                                @if ($body !== '')
                                    <span class="pcns-row-body">{{ $body }}</span>
                                @endif
                                <span class="pcns-row-meta">
                                    <span class="pcns-priority" data-level="{{ $item['priority'] }}">
                                        {{ $priorityLabels[$lang] ?? $priorityLabels['en'] }}
                                    </span>
                                    @if ($item['time'] !== '')
                                        <span title="{{ $item['created_at'] }}">{{ $item['time'] }}</span>
                                    @endif
                                    @if ($item['event_key'] !== '')
                                        <span class="ui-mono text-[10px] text-[color:var(--ink-3)]">{{ $item['event_key'] }}</span>
                                    @endif
                                </span>
                            </span>
                            @if ($linkable)
                                <x-ui.icon name="chevron-right" class="pcns-row-arrow h-4 w-4" />
                            @endif
                        </button>
                        @if ($item['unread'])
                            <button
                                type="button"
                                class="ui-icon-btn pcns-row-read"
                                title="Mark as read"
                                aria-label="Mark as read"
                                wire:click="markRead({{ $item['id'] }})"
                            >
                                <x-ui.icon name="check" class="h-4 w-4" />
                            </button>
                        @endif
                    </div>
                @endforeach
            </div>

            <div class="pcns-pager">
                <button type="button" class="ui-btn-secondary ui-btn-sm" wire:click="previousPage"
                    @disabled($cursorStack === [])>
                    <x-ui.icon name="chevron-left" class="h-3.5 w-3.5" />
                    Previous
                </button>
                <span class="ui-muted text-xs">
                    Page {{ count($cursorStack) + 1 }}
                </span>
                <button type="button" class="ui-btn-secondary ui-btn-sm" wire:click="nextPage" @disabled(! $nextCursor)>
                    Next
                    <x-ui.icon name="chevron-right" class="h-3.5 w-3.5" />
                </button>
            </div>
        @endif
    @endif
</div>
