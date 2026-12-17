<?php

namespace App\Http\Controllers;

use App\Services\Marketing\MarketingCompanySyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs the company sync from the profile dropdown.
 *
 * A plain controller rather than a Livewire page, because the dropdown item is a
 * `<form method="POST">`: the topbar renders outside the page's Livewire root
 * (`layouts/app.blade.php` emits `<x-layout.topbar />` at line 49 and
 * `{{ $slot }}` at line 54), so a `wire:click` there has nothing to bind to.
 *
 * Routing a Livewire component to a full-page POST would not have worked either —
 * Livewire calls `render()` on the mounted component and expects a view, not a
 * response object.
 */
class MarketingSyncCompaniesController extends Controller
{
    public function __invoke(MarketingCompanySyncService $sync): RedirectResponse
    {
        $fallback = redirect()->back();

        try {
            $stats = $sync->sync();
        } catch (Throwable $exception) {
            // The detail goes to the log; the banner gets the headline, because a
            // raw exception message is noise for an admin and can carry an
            // upstream URL.
            Log::error('Manual company sync failed', ['message' => $exception->getMessage()]);

            return $fallback->with('error', 'Company sync failed. The application log has the details.');
        }

        // A failed upstream read is reported, not thrown: the local master is
        // untouched either way, and the banner says so.
        if (! empty($stats['sales_error'])) {
            return $fallback->with('error', 'Company sync did not run. '.$stats['sales_error']);
        }

        // The company list is cached; a sync that did not invalidate it would
        // leave the app showing the pre-sync list until the TTL expired.
        Cache::forget('marketing.sales_organisations');

        return $fallback->with('status', $sync->summary($stats));
    }
}