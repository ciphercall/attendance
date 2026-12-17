<?php

namespace App\Services\Reports;

use App\Models\AttendanceDevice;
use App\Models\AttendanceRequest;
use App\Models\Marketing\MktVisit;
use App\Models\MobileLocationPing;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Carbon;

class ReportsHubQuery
{
    /**
     * @return array{
     *     android_punches_today: int,
     *     android_punches_7d: int,
     *     pending_approvals: int,
     *     android_devices_active: int,
     *     geo_pings_today: int,
     *     marketing_visits_today: int
     * }
     */
    public function kpis(?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $today = $now->toDateString();
        $from7 = $now->copy()->subDays(6)->toDateString();

        return [
            'android_punches_today' => AttendanceRequest::query()
                ->whereDate('request_date', $today)
                ->where('device_type', 'android')
                ->count(),
            'android_punches_7d' => AttendanceRequest::query()
                ->whereDate('request_date', '>=', $from7)
                ->whereDate('request_date', '<=', $today)
                ->where('device_type', 'android')
                ->count(),
            'pending_approvals' => AttendanceRequest::query()
                ->where('status', 'pending')
                ->count(),
            'android_devices_active' => AttendanceDevice::query()
                ->where('device_type', 'android')
                ->where('status', 'approved')
                ->count(),
            'geo_pings_today' => MobileLocationPing::query()
                ->whereDate('captured_at', $today)
                ->count(),
            'marketing_visits_today' => Schema::hasTable('mkt_visits')
                ? MktVisit::query()->whereDate('visit_date', $today)->count()
                : 0,
        ];
    }
}
