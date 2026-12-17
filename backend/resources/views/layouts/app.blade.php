<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'Attendance Automation — Attendance' }}</title>
    <script>
        (function () {
            try {
                var preference = localStorage.getItem('theme') || 'system';
                var isDark = preference === 'dark'
                    || (preference === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
                document.documentElement.classList.toggle('dark', isDark);
                document.documentElement.style.colorScheme = isDark ? 'dark' : 'light';
            } catch (error) {
                document.documentElement.style.colorScheme = 'light';
            }
        })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    {{-- Injected globally: any page can render <x-ui.punch-location> (or call
         window.reportMaps), not only the report pages that assign it per view. --}}
    @php($googleMaps = app(\App\Services\Reports\GoogleMapsKey::class))
    <script>
        window.zktecoGoogleMapsKey = @json($googleMaps->get());
        window.zktecoGoogleMapsMapId = @json($googleMaps->mapId());
    </script>
    @livewireStyles
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4"></script>
    <style>[x-cloak]{display:none!important}</style>
</head>
<body
    class="app-shell"
    x-data="{
        sidebarOpen: false,
        sidebarCollapsed: localStorage.getItem('sidebarCollapsed') === '1',
        theme: localStorage.getItem('theme') || 'system',
        get resolvedTheme() {
            return this.theme === 'system'
                ? (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
                : this.theme;
        },
        init() {
            const media = window.matchMedia('(prefers-color-scheme: dark)');
            media.addEventListener?.('change', () => {
                if (this.theme === 'system') this.applyTheme(false);
            });
            this.$watch('theme', () => this.applyTheme(true));
            this.$watch('sidebarCollapsed', (value) => localStorage.setItem('sidebarCollapsed', value ? '1' : '0'));
            this.applyTheme(false);
        },
        applyTheme(persist) {
            const resolved = this.resolvedTheme;
            document.documentElement.classList.toggle('dark', resolved === 'dark');
            document.documentElement.style.colorScheme = resolved;
            if (persist) localStorage.setItem('theme', this.theme);
            window.dispatchEvent(new CustomEvent('theme-changed', { detail: { theme: this.theme, resolved } }));
        },
        setTheme(value) {
            this.theme = value;
        },
        toggleTheme() {
            this.theme = this.resolvedTheme === 'dark' ? 'light' : 'dark';
        }
    }"
>
    <a href="#app-main" class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-[100] focus:rounded-lg focus:bg-white focus:px-3 focus:py-2 focus:text-sm focus:font-semibold focus:text-slate-900">
        Skip to content
    </a>

    <x-layout.sidebar />

    <div class="app-layout-main" :class="{ 'is-sidebar-collapsed': sidebarCollapsed }">
        <x-layout.topbar />

        <main class="app-main" id="app-main">
            <div class="app-content">
                {{ $slot }}
            </div>
        </main>

        <footer class="print:hidden mx-auto flex max-w-[1600px] flex-wrap items-center justify-between gap-2 border-t border-[color:var(--border)] px-5 py-3 font-mono text-[10px] text-[color:var(--ink-3)]">
            <span>Attendance Automation · Attendance</span>
            <span class="flex flex-wrap items-center gap-2">
                <span title="Git SHA after PHP/Blade rsync">{{ $backendShaLabel ?? 'Backend: waiting for GitHub apply' }}</span>
                <span aria-hidden="true">·</span>
                <span title="Git SHA after npm run build">{{ $frontendShaLabel ?? 'Frontend: waiting for GitHub apply' }}</span>
                @if (! empty($deployShaMismatch))
                    <span class="font-sans font-semibold text-[color:var(--warning-ink)]">Backend and frontend SHAs do not match</span>
                @endif
            </span>
        </footer>
    </div>

    <x-ui.toast />
    <x-layout.command-palette />

    @livewireScripts
    @stack('scripts')
</body>
</html>
