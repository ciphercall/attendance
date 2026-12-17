<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in · Attendance Automation</title>
    <script>
        (function () {
            try {
                var preference = localStorage.getItem('theme') || 'system';
                var dark = preference === 'dark'
                    || (preference === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
                document.documentElement.classList.toggle('dark', dark);
                document.documentElement.style.colorScheme = dark ? 'dark' : 'light';
            } catch (error) {
                document.documentElement.style.colorScheme = 'light';
            }
        })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="app-shell min-h-screen">
    <main class="grid min-h-screen lg:grid-cols-[1.05fr_1fr]">
        <section class="relative hidden overflow-hidden lg:flex lg:flex-col lg:justify-between" style="background: linear-gradient(155deg, #0b1120 0%, #131c33 55%, #1e1b4b 100%);">
            <div class="pointer-events-none absolute -left-24 top-10 h-72 w-72 rounded-full opacity-30 blur-3xl" style="background: radial-gradient(circle, #6366f1, transparent 70%);"></div>
            <div class="pointer-events-none absolute -right-16 bottom-0 h-80 w-80 rounded-full opacity-25 blur-3xl" style="background: radial-gradient(circle, #06b6d4, transparent 70%);"></div>

            <div class="relative z-10 p-12 xl:p-16">
                <div class="flex items-center gap-3">
                    <span class="app-sidebar-mark" aria-hidden="true">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                    </span>
                    <div>
                        <p class="text-sm font-bold tracking-tight text-white">Attendance Automation</p>
                        <p class="text-[11px] text-slate-400">Demo Group · Attendance</p>
                    </div>
                </div>

                <p class="mt-16 text-[11px] font-bold uppercase tracking-[0.24em] text-indigo-300">Attendance operations platform</p>
                <h1 class="mt-4 max-w-xl text-4xl font-bold leading-tight text-white xl:text-5xl">
                    Every machine, punch and field visit in one beautiful workspace.
                </h1>
                <p class="mt-5 max-w-md text-sm leading-relaxed text-slate-300">
                    Live device health, supervisor and HR approvals, GPS geo-intelligence and marketing field reports — all driven by your ERP permissions.
                </p>

                <div class="mt-10 grid max-w-lg gap-3 sm:grid-cols-3">
                    <div class="rounded-xl border border-white/10 bg-white/5 p-3.5">
                        <p class="text-lg font-bold text-white">ADMS</p>
                        <p class="mt-1 text-[11px] leading-relaxed text-slate-400">Real-time device telemetry</p>
                    </div>
                    <div class="rounded-xl border border-white/10 bg-white/5 p-3.5">
                        <p class="text-lg font-bold text-white">Geo</p>
                        <p class="mt-1 text-[11px] leading-relaxed text-slate-400">Hover maps &amp; trails</p>
                    </div>
                    <div class="rounded-xl border border-white/10 bg-white/5 p-3.5">
                        <p class="text-lg font-bold text-white">RBAC</p>
                        <p class="mt-1 text-[11px] leading-relaxed text-slate-400">Sector-scoped access</p>
                    </div>
                </div>
            </div>

            <div class="relative z-10 flex items-center gap-4 border-t border-white/10 px-12 py-5 text-[11px] text-slate-400 xl:px-16">
                <span>© {{ date('Y') }} Attendance Automation</span>
                <span aria-hidden="true">·</span>
                <span>Attendance Automation</span>
            </div>
        </section>

        <section class="flex items-center justify-center p-5 sm:p-10">
            <div class="w-full max-w-md">
                <div class="mb-8 flex items-center gap-3 lg:hidden">
                    <span class="app-sidebar-mark" aria-hidden="true">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                    </span>
                    <div>
                        <p class="text-sm font-bold text-[color:var(--ink)]">Attendance Automation</p>
                        <p class="text-[11px] text-[color:var(--ink-3)]">Attendance Automation</p>
                    </div>
                </div>

                <div class="rounded-[1.4rem] border border-[color:var(--border)] bg-[color:var(--surface)] p-7 shadow-[var(--shadow-lg)] sm:p-9">
                    <p class="ui-page-eyebrow">Welcome back</p>
                    <h2 class="mt-2 text-2xl font-bold tracking-tight text-[color:var(--ink)]">Sign in to your workspace</h2>
                    <p class="mt-1.5 text-sm text-[color:var(--ink-3)]">Use your ERP credentials to continue.</p>

                    <form id="login-form" method="POST" action="{{ route('login.store') }}" class="mt-7 space-y-4">
                        @csrf

                        <div>
                            <label for="email" class="ui-label">Email address</label>
                            <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="email" class="ui-input" placeholder="you@company.com">
                            @error('email')
                                <p class="ui-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <div class="flex items-center justify-between">
                                <label for="password" class="ui-label">Password</label>
                                <a href="{{ route('password.request') }}" class="text-[11px] font-semibold text-[color:var(--brand)] hover:underline">Forgot password?</a>
                            </div>
                            <div class="relative">
                                <input id="password" name="password" type="password" required autocomplete="current-password" class="ui-input pr-11" placeholder="••••••••">
                                <button id="toggle-password" type="button" class="ui-icon-btn absolute right-1 top-1/2 -translate-y-1/2" aria-label="Show password" aria-controls="password">
                                    <svg data-icon="eye" aria-hidden="true" class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15 12a3 3 0 11-6 0 3 3 0 016 0zM2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                    <svg data-icon="eye-off" aria-hidden="true" class="h-4 w-4" style="display:none" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"/></svg>
                                </button>
                            </div>
                            @error('password')
                                <p class="ui-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <label class="inline-flex items-center gap-2 text-xs font-medium text-[color:var(--ink-2)]">
                            <input type="checkbox" name="remember" class="ui-checkbox" @checked(old('remember'))>
                            Keep me signed in on this device
                        </label>

                        <button id="login-submit" type="submit" class="ui-btn-primary w-full" aria-busy="false">
                            <svg id="login-spinner" aria-hidden="true" class="h-4 w-4 animate-spin" style="display:none" fill="none" viewBox="0 0 24 24"><circle class="opacity-30" cx="12" cy="12" r="9" stroke="currentColor" stroke-width="3"/><path class="opacity-90" fill="currentColor" d="M12 3a9 9 0 019 9h-3a6 6 0 00-6-6V3z"/></svg>
                            <span id="login-submit-label">Sign in</span>
                        </button>
                    </form>
                </div>

                <p class="mt-5 text-center text-[11px] text-[color:var(--ink-3)]">
                    Need access or a password reset? Contact your system administrator.
                </p>
            </div>
        </section>
    </main>

    <script>
        (function () {
            var form = document.getElementById('login-form');
            var submit = document.getElementById('login-submit');
            var spinner = document.getElementById('login-spinner');
            var label = document.getElementById('login-submit-label');
            var password = document.getElementById('password');
            var toggle = document.getElementById('toggle-password');
            var eyeOpen = toggle.querySelector('[data-icon="eye"]');
            var eyeOff = toggle.querySelector('[data-icon="eye-off"]');

            function setBusy(busy) {
                spinner.style.display = busy ? 'inline' : 'none';
                label.textContent = busy ? 'Signing in…' : 'Sign in';
                submit.disabled = busy;
                submit.setAttribute('aria-busy', busy ? 'true' : 'false');
            }

            form.addEventListener('submit', function () {
                if (submit.disabled) {
                    return;
                }

                setBusy(true);
            });

            function setRevealed(reveal) {
                password.type = reveal ? 'text' : 'password';
                eyeOpen.style.display = reveal ? 'none' : 'inline';
                eyeOff.style.display = reveal ? 'inline' : 'none';
                toggle.setAttribute('aria-label', reveal ? 'Hide password' : 'Show password');
            }

            toggle.addEventListener('click', function () {
                setRevealed(password.type === 'password');
            });

            window.addEventListener('pageshow', function (event) {
                if (event.persisted) {
                    setBusy(false);
                    setRevealed(false);
                }
            });

            setBusy(false);
        })();
    </script>
</body>
</html>
