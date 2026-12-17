<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Services\Reports\ReportsHubQuery;
use Illuminate\Support\Carbon;
use Livewire\Component;

class ReportsHubPage extends Component
{
    use InteractsWithAccessControl;

    public function render()
    {
        $this->authorizePermission('reports.hub.view');

        $kpis = app(ReportsHubQuery::class)->kpis();

        $cards = array_values(array_filter([
            $this->canPermission('reports.attendance.view') || $this->canPermission('attendance.requests.view')
                ? [
                    'title' => 'Attendance Report',
                    'description' => 'Date-range punch timeline with status, device mix, and face-verify rates.',
                    'route' => 'reports.attendance',
                    'accent' => 'brand',
                    'icon' => 'calendar',
                    'category' => 'attendance',
                    'keywords' => 'punch in out timeline status device face verify sector employee',
                    'metric' => ['label' => 'Pending approvals', 'value' => $kpis['pending_approvals']],
                ]
                : null,
            $this->canPermission('reports.android.view')
                ? [
                    'title' => 'Android App Analytics',
                    'description' => 'Mobile punch quality, device roster, and geo/face coverage.',
                    'route' => 'reports.android',
                    'accent' => 'emerald',
                    'icon' => 'phone',
                    'category' => 'attendance',
                    'keywords' => 'android mobile punch device roster face geo coverage app',
                    'metric' => ['label' => 'Android punches today', 'value' => $kpis['android_punches_today']],
                ]
                : null,
            $this->canPermission('reports.geo.view')
                ? [
                    'title' => 'Geo Tracking',
                    'description' => 'Field force location trails and live app presence from the Attendance app.',
                    'route' => 'reports.geo',
                    'accent' => 'cyan',
                    'icon' => 'map',
                    'category' => 'geo',
                    'keywords' => 'geo tracking map trail presence ping location accuracy source',
                    'metric' => ['label' => 'Geo pings today', 'value' => $kpis['geo_pings_today']],
                ]
                : null,
            $this->canPermission('reports.geo.view')
                ? [
                    'title' => 'Location History',
                    'description' => 'Replay any user\'s captured location trail by date, time, source, and accuracy.',
                    'route' => 'reports.location-history',
                    'accent' => 'cyan',
                    'icon' => 'crosshairs',
                    'category' => 'geo',
                    'keywords' => 'location history trail replay user time source accuracy address',
                    'metric' => ['label' => 'Geo pings today', 'value' => $kpis['geo_pings_today']],
                ]
                : null,
            $this->canPermission('reports.marketing.view')
                ? [
                    'title' => 'Marketing Field',
                    'description' => 'Farm & Dealer visits, surveys, and follow-ups.',
                    'route' => 'reports.marketing',
                    'accent' => 'violet',
                    'icon' => 'sparkles',
                    'category' => 'field',
                    'keywords' => 'marketing field farm dealer visit survey follow up coverage',
                    'metric' => ['label' => 'Visits today', 'value' => $kpis['marketing_visits_today']],
                ]
                : null,
            $this->canPermission('reports.marketing.view')
                ? [
                    'title' => 'Follow-ups',
                    'description' => 'Open follow-up actions by due date, party, owner, and priority.',
                    'route' => 'reports.followups.index',
                    'accent' => 'violet',
                    'icon' => 'flag',
                    'category' => 'field',
                    'keywords' => 'follow ups open actions due date party owner priority queue',
                ]
                : null,
            $this->canPermission('reports.markets.view')
                ? [
                    'title' => 'Markets',
                    'description' => 'All markets captured from the Attendance app, with geography filters.',
                    'route' => 'reports.markets.index',
                    'accent' => 'violet',
                    'icon' => 'store',
                    'category' => 'field',
                    'keywords' => 'markets directory geography division district upazila coverage',
                ]
                : null,
            $this->canPermission('reports.markets.view')
                ? [
                    'title' => 'Market Visits',
                    'description' => 'Market visit trail map and visit grid from field check-ins.',
                    'route' => 'reports.markets.visits',
                    'accent' => 'violet',
                    'icon' => 'route',
                    'category' => 'field',
                    'keywords' => 'market visits trail map check in grid field',
                ]
                : null,
            $this->canPermission('reports.dealers.view')
                ? [
                    'title' => 'Dealers',
                    'description' => 'Dealer master list with market, status, and owner filters.',
                    'route' => 'reports.dealers.index',
                    'accent' => 'brand',
                    'icon' => 'briefcase',
                    'category' => 'field',
                    'keywords' => 'dealers dealer network contacts market status owner',
                ]
                : null,
            $this->canPermission('reports.dealers.view')
                ? [
                    'title' => 'Dealer Visits',
                    'description' => 'Dealer visit trail map and visit grid from field check-ins.',
                    'route' => 'reports.dealers.visits',
                    'accent' => 'brand',
                    'icon' => 'navigation',
                    'category' => 'field',
                    'keywords' => 'dealer visits trail map check in grid outcomes',
                ]
                : null,
            $this->canPermission('reports.farms.view')
                ? [
                    'title' => 'Farms',
                    'description' => 'Farm master list with market, type, and owner filters.',
                    'route' => 'reports.farms.index',
                    'accent' => 'emerald',
                    'icon' => 'wheat',
                    'category' => 'field',
                    'keywords' => 'farms farm profiles capacity type owner market',
                ]
                : null,
            $this->canPermission('reports.farms.view')
                ? [
                    'title' => 'Farm Visits',
                    'description' => 'Farm visit reports on a trail map with flock and shed summaries.',
                    'route' => 'reports.farms.visits',
                    'accent' => 'emerald',
                    'icon' => 'truck',
                    'category' => 'field',
                    'keywords' => 'farm visits survey flock shed trail map',
                ]
                : null,
        ]));

        // One entry per destination: a report reached through two different
        // permission branches must not show up twice in the hub.
        $cards = collect($cards)->unique('route')->values()->all();

        // Category sections keep the hub readable as more reports are added.
        // Section order is the order of the keys below.
        $sections = [
            'attendance' => [
                'title' => 'Attendance',
                'icon' => 'clock',
                'description' => 'Punch timelines, the approval workflow, and Android punch quality.',
            ],
            'geo' => [
                'title' => 'Geo intelligence',
                'icon' => 'map',
                'description' => 'Live app presence, map trails, and per-user location history.',
            ],
            'field' => [
                'title' => 'Field operations',
                'icon' => 'route',
                'description' => 'Markets, dealers, farms, field visits, and the follow-up queue.',
            ],
        ];

        return view('livewire.reports.reports-hub-page', [
            'kpis' => $kpis,
            'cards' => $cards,
            'sections' => $sections,
            'generatedAt' => Carbon::now()->format('Y-m-d H:i'),
        ])->layout('layouts.app', ['title' => 'Reports Hub']);
    }
}
