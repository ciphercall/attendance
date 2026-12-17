<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Throwable;

class UiHealthCheck extends Command
{
    protected $signature = 'zkteco:ui-health
        {--user=superadmin@gmail.com : Email of the account used for the probe}
        {--include-extra : Also probe grid/print and record detail routes}';

    protected $description = 'Probe every sidebar (and optionally grid/detail) route and fail on any non-2xx response.';

    public function handle(): int
    {
        $user = User::query()->where('email', $this->option('user'))->first();

        if ($user === null) {
            $this->error("User [{$this->option('user')}] was not found.");

            return self::FAILURE;
        }

        Auth::guard('web')->login($user);
        $session = app('session.store');
        $session->put(Auth::guard('web')->getName(), $user->getAuthIdentifier());

        $kernel = app(Kernel::class);
        $rows = [];
        $failures = 0;

        foreach ($this->targets() as $label => $uri) {
            $started = microtime(true);
            $error = null;

            try {
                $request = Request::create($uri, 'GET');
                $request->setLaravelSession($session);
                $response = $kernel->handle($request);
                $status = $response->getStatusCode();
            } catch (Throwable $exception) {
                $status = 500;
                $error = class_basename($exception).': '.$exception->getMessage();
            }

            $elapsed = (int) round((microtime(true) - $started) * 1000);
            $passed = $status >= 200 && $status < 300;

            if (! $passed) {
                $failures++;
            }

            $rows[] = [
                $passed ? 'PASS' : 'FAIL',
                $label,
                (string) $status,
                $elapsed.' ms',
                $error ? mb_strimwidth($error, 0, 110, '…') : '',
            ];
        }

        $this->table(['', 'Route', 'Status', 'Time', 'Error'], $rows);

        $this->newLine();
        $total = count($rows);
        $passed = $total - $failures;

        if ($failures > 0) {
            $this->error("{$passed}/{$total} routes healthy — {$failures} failed.");

            return self::FAILURE;
        }

        $this->info("{$passed}/{$total} routes healthy.");

        return self::SUCCESS;
    }

    /**
     * @return array<string, string>
     */
    private function targets(): array
    {
        $targets = [];

        foreach (config('navigation', []) as $section) {
            foreach ($section['children'] ?? [] as $item) {
                $name = (string) ($item['route'] ?? '');

                if ($name !== '' && Route::has($name)) {
                    $targets[$name] = route($name, absolute: false);
                }
            }
        }

        if ($this->option('include-extra')) {
            foreach ([
                'reports.location-history.grid',
                'reports.marketing.grid',
                'reports.followups.grid',
                'reports.markets.grid',
                'reports.markets.visits.grid',
                'reports.dealers.grid',
                'reports.dealers.visits.grid',
                'reports.farms.grid',
                'reports.farms.visits.grid',
            ] as $name) {
                if (Route::has($name)) {
                    $targets[$name] = route($name, absolute: false);
                }
            }
        }

        return $targets;
    }
}
