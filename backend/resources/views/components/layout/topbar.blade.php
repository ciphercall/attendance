@php
    $navigation = app(\App\Services\Navigation\NavigationService::class);
    $user = auth()->user();
    $trail = $navigation->currentTrail($user);
    $firstUrl = $navigation->firstUrl($user);
@endphp

<header class="app-topbar">
    <div class="flex min-w-0 items-center gap-2">
        <button type="button" class="ui-icon-btn lg:hidden" @click="sidebarOpen = true" aria-label="Open navigation">
            <x-ui.icon name="menu" class="h-5 w-5" />
        </button>
        <button
            type="button"
            class="ui-icon-btn hidden lg:inline-flex"
            @click="sidebarCollapsed = !sidebarCollapsed"
            :aria-label="sidebarCollapsed ? 'Expand sidebar' : 'Collapse sidebar'"
            title="Toggle sidebar"
        >
            <x-ui.icon name="chevron-left" class="h-4 w-4 transition" ::class="{ 'rotate-180': sidebarCollapsed }" />
        </button>
        <div class="min-w-0">
            <nav class="ui-breadcrumbs" aria-label="Breadcrumb">
                <a href="{{ $firstUrl }}">Workspace</a>
                @if (filled($trail['section']))
                    <x-ui.icon name="chevron-right" class="h-3 w-3 opacity-50" />
                    <span>{{ $trail['section'] }}</span>
                @endif
                @if (filled($trail['label']))
                    <x-ui.icon name="chevron-right" class="h-3 w-3 opacity-50" />
                    <span class="ui-truncate max-w-[16rem] font-medium text-[color:var(--ink)]">{{ $trail['label'] }}</span>
                @endif
            </nav>
        </div>
    </div>

    <div class="flex items-center gap-1.5 sm:gap-2">
        <x-layout.pcns-bell />

        <button
            type="button"
            class="ui-btn-secondary ui-btn-sm !px-2.5"
            @click="$dispatch('open-command-palette')"
            aria-label="Open command palette"
        >
            <x-ui.icon name="search" class="h-3.5 w-3.5" />
            <span class="hidden text-[11px] text-[color:var(--ink-3)] sm:inline">Search</span>
            <kbd class="hidden rounded border border-[color:var(--border)] bg-[color:var(--surface-2)] px-1 py-0.5 font-mono text-[10px] text-[color:var(--ink-3)] md:inline">⌘K</kbd>
        </button>

        <div class="hidden items-center gap-0.5 rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] p-0.5 sm:flex" role="group" aria-label="Theme">
            <button type="button" class="ui-icon-btn !h-7 !w-7" :class="{ 'bg-[color:var(--surface)] text-[color:var(--brand)] shadow-sm': theme === 'light' }" @click="setTheme('light')" title="Light mode">
                <x-ui.icon name="sun" class="h-3.5 w-3.5" />
            </button>
            <button type="button" class="ui-icon-btn !h-7 !w-7" :class="{ 'bg-[color:var(--surface)] text-[color:var(--brand)] shadow-sm': theme === 'system' }" @click="setTheme('system')" title="Follow system">
                <x-ui.icon name="monitor" class="h-3.5 w-3.5" />
            </button>
            <button type="button" class="ui-icon-btn !h-7 !w-7" :class="{ 'bg-[color:var(--surface)] text-[color:var(--brand)] shadow-sm': theme === 'dark' }" @click="setTheme('dark')" title="Dark mode">
                <x-ui.icon name="moon" class="h-3.5 w-3.5" />
            </button>
        </div>

        <div class="relative" x-data="{ userOpen: false }" @click.outside="userOpen = false">
            <button type="button" class="topbar-user-btn" @click="userOpen = !userOpen" :aria-expanded="userOpen" aria-haspopup="menu">
                <x-ui.avatar :name="$user?->name ?? 'Guest'" size="sm" />
                <span class="hidden text-left md:block">
                    <span class="topbar-user-name">{{ $user?->name }}</span>
                    <span class="topbar-user-email">{{ $user?->email }}</span>
                </span>
                <x-ui.icon name="chevron-down" class="h-3.5 w-3.5 text-[color:var(--ink-3)] transition" ::class="{ 'rotate-180': userOpen }" />
            </button>

            <div x-show="userOpen" x-cloak x-transition.opacity.duration.120ms class="topbar-dropdown" role="menu">
                <div class="border-b border-[color:var(--border)] px-4 py-3">
                    <p class="topbar-user-name">{{ $user?->name }}</p>
                    <p class="truncate topbar-user-email">{{ $user?->email }}</p>
                </div>
                <div class="p-1.5">
                    <a href="{{ $firstUrl }}" class="ui-dropdown-item" role="menuitem">
                        <x-ui.icon name="dashboard" class="h-4 w-4" />
                        Dashboard
                    </a>
                    @canPermission('masters.sync')
                        <form method="POST" action="{{ route('marketing.sync-companies') }}">
                            @csrf
                            <button type="submit" class="ui-dropdown-item w-full" role="menuitem">
                                <x-ui.icon name="refresh" class="h-4 w-4" />
                                Sync companies
                            </button>
                        </form>
                    @endcanPermission
                    <div class="ui-dropdown-divider"></div>
                    <button type="button" class="ui-dropdown-item" role="menuitem" @click="toggleTheme(); userOpen = false">
                        <x-ui.icon name="sun" class="h-4 w-4" x-show="resolvedTheme === 'dark'" x-cloak />
                        <x-ui.icon name="moon" class="h-4 w-4" x-show="resolvedTheme !== 'dark'" />
                        <span x-text="resolvedTheme === 'dark' ? 'Light mode' : 'Dark mode'"></span>
                    </button>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="ui-dropdown-item ui-dropdown-item-danger w-full" role="menuitem">
                            <x-ui.icon name="logout" class="h-4 w-4" />
                            Sign out
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</header>
