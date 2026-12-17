<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Something went wrong') · Attendance Automation</title>
    <script>
        (function () {
            try {
                var preference = localStorage.getItem('theme') || 'system';
                var dark = preference === 'dark'
                    || (preference === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
                document.documentElement.classList.toggle('dark', dark);
                document.documentElement.style.colorScheme = dark ? 'dark' : 'light';
            } catch (error) {}
        })();
    </script>
    <style>
        :root {
            --bg: #f4f6fb; --surface: #fff; --border: #e5e9f2; --ink: #0b1220; --ink-2: #44516a; --ink-3: #74829a;
            --brand: #4f46e5; --shadow: 0 24px 60px -30px rgba(15, 23, 42, .35);
        }
        html.dark {
            --bg: #070b14; --surface: #0d1424; --border: #1d2942; --ink: #f1f5fb; --ink-2: #a9b6cc; --ink-3: #7b8aa4;
            --brand: #818cf8; --shadow: 0 30px 70px -35px rgba(0, 0, 0, .9);
        }
        * { box-sizing: border-box; }
        body {
            margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 1.5rem;
            background: radial-gradient(900px 500px at 15% -10%, rgba(99,102,241,.12), transparent 60%), var(--bg);
            color: var(--ink); font-family: 'Instrument Sans', ui-sans-serif, system-ui, -apple-system, 'Segoe UI', sans-serif;
            -webkit-font-smoothing: antialiased;
        }
        .card { width: 100%; max-width: 34rem; border: 1px solid var(--border); border-radius: 1.4rem; background: var(--surface); padding: 2.5rem; box-shadow: var(--shadow); }
        .brand { display: flex; align-items: center; gap: .7rem; margin-bottom: 2rem; }
        .mark { display: inline-flex; height: 2.4rem; width: 2.4rem; align-items: center; justify-content: center; border-radius: .85rem; background: linear-gradient(135deg,#6366f1,#06b6d4); color: #fff; }
        .brand-name { font-size: .82rem; font-weight: 700; }
        .brand-sub { font-size: .68rem; color: var(--ink-3); }
        .code { font-size: 4rem; font-weight: 800; line-height: 1; letter-spacing: -.04em; background: linear-gradient(135deg,#6366f1,#06b6d4); -webkit-background-clip: text; background-clip: text; color: transparent; }
        h1 { margin: 1rem 0 .5rem; font-size: 1.45rem; letter-spacing: -.02em; }
        p { margin: 0; color: var(--ink-3); font-size: .88rem; line-height: 1.65; max-width: 46ch; }
        .actions { display: flex; flex-wrap: wrap; gap: .6rem; margin-top: 1.75rem; }
        .btn { display: inline-flex; align-items: center; gap: .4rem; border-radius: .75rem; border: 1px solid transparent; padding: .55rem 1rem; font-size: .82rem; font-weight: 600; text-decoration: none; cursor: pointer; }
        .btn-primary { background: linear-gradient(135deg,#6366f1,#4f46e5); color: #fff; }
        .btn-secondary { border-color: var(--border); background: var(--surface); color: var(--ink-2); }
        .footer { margin-top: 1.5rem; font-size: .68rem; color: var(--ink-3); }
    </style>
</head>
<body>
    <main class="card">
        <div class="brand">
            <span class="mark" aria-hidden="true">
                <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
            </span>
            <div>
                <div class="brand-name">Attendance Automation</div>
                <div class="brand-sub">Attendance Automation</div>
            </div>
        </div>

        <div class="code">@yield('code', '500')</div>
        <h1>@yield('heading', 'Something went wrong')</h1>
        <p>@yield('message', 'An unexpected error stopped this page from loading. Try again, or go back to the dashboard.')</p>

        <div class="actions">
            <a class="btn btn-primary" href="{{ url('/') }}">Back to workspace</a>
            <button class="btn btn-secondary" type="button" onclick="history.length > 1 ? history.back() : window.location.assign('{{ url('/') }}')">Go back</button>
        </div>

        <p class="footer">If this keeps happening, share the time of the error with your administrator. Reference: {{ now()->format('Y-m-d H:i') }}</p>
    </main>
</body>
</html>
