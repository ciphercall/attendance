{{--
    Reference only — standalone ADMS shell from zkteco-adms-api.
    Runtime pages use layouts.app + zk-* components (app-page, panel-card, etc.).
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'ZKTeco ADMS' }} | Attendance Automation</title>
    @vite(['resources/css/app.css'])
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4"></script>
    @livewireStyles
    <style>
        [x-cloak] { display: none !important; }
        .zk-fade-in { animation: zkFadeIn .4s ease-out; }
        @keyframes zkFadeIn { from { opacity:0; transform:translateY(8px); } to { opacity:1; transform:translateY(0); } }
        .zk-pulse-dot { animation: zkPulseDot 2s infinite; }
        @keyframes zkPulseDot { 0%,100% { opacity:1; } 50% { opacity:.4; } }
        .zk-stat-card { transition: all .2s ease; }
        .zk-stat-card:hover { transform: translateY(-2px); box-shadow: 0 8px 25px rgba(0,0,0,.3); }
        .zk-tab-active { border-bottom: 2px solid #3b82f6; color: #3b82f6; }
        .zk-step-panel { transition: opacity .3s ease, transform .3s ease; }
        .zk-cmd-entry { animation: zkCmdSlide .3s ease-out; }
        @keyframes zkCmdSlide { from { opacity:0; transform:translateX(-8px); } to { opacity:1; transform:translateX(0); } }
    </style>
</head>
<body class="min-h-full bg-slate-900 font-sans text-slate-200">
    <div class="flex min-h-full flex-col">
        <header class="sticky top-0 z-50 border-b border-slate-700/50 bg-slate-800/80 backdrop-blur">
            <div class="mx-auto flex h-16 max-w-[1600px] items-center justify-between px-4 sm:px-6 lg:px-8">
                <div class="flex items-center gap-3">
                    <div class="flex h-9 w-9 items-center justify-center rounded-lg bg-brand-600">
                        <svg class="h-5 w-5 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 3v2m6-2v2M9 19v2m6-2v2M5 9H3m2 6H3m18-6h-2m2 6h-2M7 19h10a2 2 0 002-2V7a2 2 0 00-2-2H7a2 2 0 00-2 2v10a2 2 0 002 2zM9 9h6v6H9V9z"/>
                        </svg>
                    </div>
                    <div>
                        <h1 class="text-lg font-semibold text-white">ZKTeco ADMS</h1>
                        <p class="text-xs text-slate-400">{{ $subtitle ?? 'Security PUSH Protocol' }}</p>
                    </div>
                </div>

                <x-zkteco.page-nav />

                <div class="flex items-center gap-3">
                    <a href="{{ route('machines.attendance-devices') }}" class="hidden text-xs text-slate-400 hover:text-white sm:inline">Back to app</a>
                    <div class="flex items-center gap-2 rounded-full bg-slate-700/50 px-3 py-1.5 text-xs">
                        <span class="zk-pulse-dot h-2 w-2 rounded-full bg-emerald-400"></span>
                        <span class="text-slate-300">Server Active</span>
                    </div>
                    @isset($lastRefreshedAt)
                        <span class="hidden text-xs text-slate-500 lg:inline">{{ $lastRefreshedAt }}</span>
                    @endisset
                </div>
            </div>
        </header>

        <main class="mx-auto w-full max-w-[1600px] flex-1 px-4 py-6 sm:px-6 lg:px-8">
            <x-ui.flash />
            {{ $slot }}
        </main>

        <footer class="border-t border-slate-800 py-4 text-center text-xs text-slate-500">
            ZKTeco ADMS Server &bull; Security PUSH Protocol v3.1.2 &bull; Laravel {{ app()->version() }}
        </footer>
    </div>

    @livewireScripts
    @stack('scripts')
</body>
</html>
