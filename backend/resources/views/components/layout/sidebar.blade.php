@php
    $navigation = app(\App\Services\Navigation\NavigationService::class);
    $user = auth()->user();
    $sections = $navigation->tree($user);
    $trail = $navigation->currentTrail($user);
@endphp

<aside
    class="app-sidebar fixed inset-y-0 left-0 z-50 -translate-x-full transition-all duration-200 lg:translate-x-0"
    :class="{ 'translate-x-0': sidebarOpen, 'is-collapsed': sidebarCollapsed }"
    aria-label="Main navigation"
>
    <div class="app-sidebar-brand">
        <span class="app-sidebar-mark" aria-hidden="true">
            <x-ui.icon name="bolt" class="h-5 w-5" />
        </span>
        <div class="min-w-0" x-show="!sidebarCollapsed" x-cloak>
            <p class="truncate text-sm font-bold tracking-tight text-white">Attendance Automation</p>
            <p class="truncate text-[11px] font-medium text-[color:var(--sidebar-muted)]">Attendance Automation</p>
        </div>
        <button
            type="button"
            class="ml-auto rounded-lg p-1.5 text-[color:var(--sidebar-muted)] hover:bg-white/10 hover:text-white lg:hidden"
            @click="sidebarOpen = false"
            aria-label="Close navigation"
        >
            <x-ui.icon name="x" class="h-4 w-4" />
        </button>
    </div>

    <nav class="flex-1 overflow-y-auto overscroll-contain px-2 py-2">
        @foreach ($sections as $section)
            @php
                $sectionActive = collect($section['children'])->contains(fn ($item) => $navigation->isActive($item));
            @endphp

            <div class="mb-0.5" x-data="{ open: {{ $sectionActive || $loop->first ? 'true' : 'false' }} }">
                <button
                    type="button"
                    class="nav-group-btn"
                    :class="{ 'nav-group-btn-active': open || {{ $sectionActive ? 'true' : 'false' }} }"
                    @click="if (sidebarCollapsed) { sidebarCollapsed = false; open = true } else { open = !open }"
                    :title="sidebarCollapsed ? @js($section['label']) : null"
                >
                    <span class="nav-group-icon">
                        <x-ui.icon :name="$section['icon'] ?? 'grid'" class="h-4 w-4" />
                    </span>
                    <span x-show="!sidebarCollapsed" x-cloak class="flex-1 truncate text-left">{{ $section['label'] }}</span>
                    <x-ui.icon
                        name="chevron-down"
                        class="h-3.5 w-3.5 transition"
                        x-show="!sidebarCollapsed"
                        x-cloak
                        ::class="{ 'rotate-180': open }"
                    />
                </button>

                <div x-show="open && !sidebarCollapsed" x-cloak x-transition.opacity.duration.150ms class="mt-0.5 space-y-0.5">
                    @foreach ($section['children'] as $item)
                        <a
                            href="{{ $navigation->url($item) }}"
                            @class([
                                'nav-child-link',
                                'nav-child-link-active' => $navigation->isActive($item),
                            ])
                        >
                            <x-ui.icon :name="$item['icon'] ?? 'chevron-right'" class="h-3.5 w-3.5 shrink-0 opacity-80" />
                            <span class="truncate">{{ $item['label'] }}</span>
                        </a>
                    @endforeach
                </div>
            </div>
        @endforeach
    </nav>

    <div class="border-t border-[color:var(--sidebar-border)] p-2.5" x-show="!sidebarCollapsed" x-cloak>
        <div class="flex items-center gap-2.5 rounded-xl border border-[color:var(--sidebar-border)] bg-white/5 p-2.5">
            <x-ui.avatar :name="$user?->name ?? 'Guest'" size="sm" />
            <div class="min-w-0 flex-1">
                <p class="truncate text-xs font-semibold text-white">{{ $user?->name ?? 'Guest' }}</p>
                <p class="truncate text-[11px] text-[color:var(--sidebar-muted)]">{{ $user?->email }}</p>
            </div>
            @if ($trail['url'])
                <a href="{{ $trail['url'] }}" class="ui-icon-btn !h-7 !w-7 text-[color:var(--sidebar-muted)]" title="Current page">
                    <x-ui.icon name="arrow-up-right" class="h-3.5 w-3.5" />
                </a>
            @endif
        </div>
    </div>

    <div class="hidden justify-center border-t border-[color:var(--sidebar-border)] p-2.5 lg:flex" x-show="sidebarCollapsed" x-cloak>
        <x-ui.avatar :name="$user?->name ?? 'Guest'" size="sm" />
    </div>
</aside>

<div
    class="fixed inset-0 z-40 bg-slate-950/60 backdrop-blur-sm lg:hidden"
    x-show="sidebarOpen"
    x-cloak
    x-transition.opacity
    @click="sidebarOpen = false"
    aria-hidden="true"
></div>
