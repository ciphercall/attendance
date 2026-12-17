<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Account recovery · Attendance Automation</title>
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
<body class="app-shell flex min-h-screen items-center justify-center p-5">
    <main class="w-full max-w-lg">
        <div class="rounded-[1.4rem] border border-[color:var(--border)] bg-[color:var(--surface)] p-7 shadow-[var(--shadow-lg)] sm:p-9">
            <span class="ui-empty-icon mb-5">
                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15 7a2 2 0 012 2m4-2a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 7z"/></svg>
            </span>

            <p class="ui-page-eyebrow">Account recovery</p>
            <h1 class="mt-2 text-2xl font-bold tracking-tight text-[color:var(--ink)]">Password reset is handled by an administrator</h1>
            <p class="mt-3 text-sm leading-relaxed text-[color:var(--ink-3)]">
                This workspace uses ERP-managed accounts, so passwords are reset by your system administrator rather than through an email link.
            </p>

            <div class="mt-6 rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] p-4">
                <p class="text-xs font-semibold uppercase tracking-[0.12em] text-[color:var(--ink-3)]">What to send</p>
                <ul class="mt-2 space-y-1.5 text-sm text-[color:var(--ink-2)]">
                    <li class="flex gap-2"><span aria-hidden="true">·</span> Your registered email address</li>
                    <li class="flex gap-2"><span aria-hidden="true">·</span> Your employee ID or PIN, if you have one</li>
                    <li class="flex gap-2"><span aria-hidden="true">·</span> The module you need access to (attendance, reports, admin)</li>
                </ul>
            </div>

            <div class="mt-6 flex flex-wrap gap-2">
                <a href="{{ route('login') }}" class="ui-btn-primary">Back to sign in</a>
                <a href="mailto:{{ config('mail.from.address', 'support@example.invalid') }}" class="ui-btn-secondary">Email support</a>
            </div>
        </div>

        <p class="mt-5 text-center text-[11px] text-[color:var(--ink-3)]">Attendance Automation · Attendance Automation</p>
    </main>
</body>
</html>
