@php
    // The bell is rendered on every authenticated page (topbar). `enabled` is
    // the server-side truth the browser starts from: when it is false the
    // popover shows the static demo list and pcns.js makes no inbox calls.
    $pcnsEnabled = (bool) config('pcns.enabled');
    $pcnsConfig = [
        'enabled' => $pcnsEnabled,
        'base' => url('pcns'),
        'inboxUrl' => route('pcns.notifications'),
    ];
    $pcnsDemoItems = [
        [
            'priority' => 'critical',
            'title' => ['en' => 'Device offline', 'bn' => 'ডিভাইস অফলাইন'],
            'body' => [
                'en' => 'Main gate terminal (ZK-101) has not reported since 09:12.',
                'bn' => 'মেইন গেট টার্মিনাল (ZK-101) ০৯:১২ থেকে কোনো রিপোর্ট দেয়নি।',
            ],
            'meta' => ['en' => 'Critical · 12 min ago', 'bn' => 'জরুরি · ১২ মিনিট আগে'],
        ],
        [
            'priority' => 'high',
            'title' => ['en' => 'Employee absent', 'bn' => 'কর্মী অনুপস্থিত'],
            'body' => [
                'en' => 'Rahim Uddin (104) has no attendance record for today.',
                'bn' => 'রহিম উদ্দিন (১০৪) আজ কোনো হাজিরা দেননি।',
            ],
            'meta' => ['en' => 'High · 1 hour ago', 'bn' => 'উচ্চ · ১ ঘণ্টা আগে'],
        ],
        [
            'priority' => 'normal',
            'title' => ['en' => 'Device offline', 'bn' => 'ডিভাইস অফলাইন'],
            'body' => [
                'en' => 'Store room terminal (HIK-202) is offline.',
                'bn' => 'স্টোর রুম টার্মিনাল (HIK-202) অফলাইন রয়েছে।',
            ],
            'meta' => ['en' => 'Normal · yesterday', 'bn' => 'সাধারণ · গতকাল'],
        ],
    ];
    $pcnsLang = str_starts_with(strtolower((string) app()->getLocale()), 'bn') ? 'bn' : 'en';
@endphp

<div
    class="pcns-bell"
    x-data="pcnsBell(@js($pcnsConfig))"
    @click.outside="open = false"
    @keydown.escape.window="open = false"
>
    <button
        type="button"
        class="ui-icon-btn pcns-bell-btn"
        @click="open = !open"
        :aria-expanded="open"
        aria-haspopup="dialog"
        aria-label="Notifications"
        title="Notifications"
    >
        {{-- bell icon (kept inline so the shared icon set stays untouched) --}}
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M15 17h5l-1.4-1.4A2 2 0 0118 14.2V11a6 6 0 10-12 0v3.2a2 2 0 01-.6 1.4L4 17h5m6 0a3 3 0 11-6 0m6 0H9" />
        </svg>
        <span class="pcns-bell-badge" x-show="!demo && unread > 0" x-cloak x-text="unread > 99 ? '99+' : unread"></span>
        <span class="pcns-bell-badge pcns-bell-badge-demo" x-show="demo" x-cloak>Demo</span>
    </button>

    <div class="pcns-popover" x-show="open" x-cloak x-transition.opacity.duration.120ms role="dialog" aria-label="Notifications">
        <header class="pcns-popover-head">
            <p class="text-[13px] font-semibold text-[color:var(--ink)]">Notifications</p>
            <div class="flex items-center gap-2">
                <span class="pcns-tag-demo" x-show="demo" x-cloak>Demo</span>
                <button
                    type="button"
                    class="pcns-link"
                    x-show="!demo && unread > 0"
                    x-cloak
                    :disabled="busy"
                    @click="markAll()"
                >Mark all read</button>
            </div>
        </header>

        {{-- Live list: loaded from /pcns/inbox (latest 5). --}}
        <div class="pcns-popover-body" x-show="!demo" x-cloak>
            <template x-if="loaded && items.length === 0">
                <p class="pcns-empty">You are all caught up.</p>
            </template>
            <template x-for="item in items" :key="item.id">
                <div class="pcns-pop-item" :class="{ 'is-unread': item.unread }">
                    <button type="button" class="pcns-pop-main" @click="openItem(item)">
                        <span class="pcns-pop-title">
                            <span x-text="text(item.title)"></span>
                            <span class="pcns-dot" x-show="item.unread" aria-label="Unread"></span>
                        </span>
                        <span class="pcns-pop-body" x-text="text(item.body)"></span>
                        <span class="pcns-pop-meta">
                            <span class="pcns-priority" :data-level="item.priority" x-text="priorityLabel(item.priority)"></span>
                            <span x-text="item.time"></span>
                        </span>
                    </button>
                    <button
                        type="button"
                        class="ui-icon-btn pcns-pop-read"
                        x-show="item.unread"
                        @click.stop="markRead(item)"
                        title="Mark as read"
                        aria-label="Mark as read"
                    >
                        <x-ui.icon name="check" class="h-3.5 w-3.5" />
                    </button>
                </div>
            </template>
        </div>

        {{-- Demo list: server-rendered, static, never calls the inbox API. --}}
        <div class="pcns-popover-body" x-show="demo" x-cloak>
            @foreach ($pcnsDemoItems as $demo)
                <div class="pcns-pop-item is-unread">
                    <div class="pcns-pop-main">
                        <span class="pcns-pop-title">
                            <span>{{ $demo['title'][$pcnsLang] ?? $demo['title']['en'] }}</span>
                            <span class="pcns-dot" aria-label="Unread"></span>
                        </span>
                        <span class="pcns-pop-body">{{ $demo['body'][$pcnsLang] ?? $demo['body']['en'] }}</span>
                        <span class="pcns-pop-meta">
                            <span class="pcns-priority" data-level="{{ $demo['priority'] }}">{{ $demo['meta'][$pcnsLang] ?? $demo['meta']['en'] }}</span>
                        </span>
                    </div>
                </div>
            @endforeach
        </div>

        <footer class="pcns-popover-foot">
            <span class="pcns-pop-error" x-show="error !== ''" x-cloak x-text="error"></span>
            <a href="{{ route('pcns.notifications') }}" class="pcns-link">View all</a>
        </footer>
    </div>
</div>
