<?php

namespace App\Http\Controllers\Api\Attendance;

use App\Http\Controllers\Controller;
use App\Services\Attendance\TeamAttendanceDetailsAggregator;
use App\Services\Integration\ErpUserProxyClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class TeamAttendanceDetailsController extends Controller
{
    public function __construct(
        private ErpUserProxyClient $proxy,
        private TeamAttendanceDetailsAggregator $aggregator,
    ) {}

    public function index(Request $request)
    {
        $proxyResponse = $this->proxy->forwardGet(
            $request,
            '/api/v1/team-attendance-details',
            [],
            true,
            (int) config('erp.team_grid_timeout', 30)
        );
        if ($proxyResponse->getStatusCode() !== 200) {
            return $proxyResponse;
        }

        $payload = json_decode($proxyResponse->getContent(), true);
        if (! is_array($payload)) {
            return $proxyResponse;
        }

        try {
            $merged = $this->aggregator->mergeLocalAttendanceRequests($payload, $request);
        } catch (Throwable $e) {
            // The HRM grid must never be held hostage by the local punch
            // overlay: degrade to the unmerged ERP payload instead of a 500.
            Log::warning('Team attendance overlay failed; returning ERP grid unmerged', [
                'message' => $e->getMessage(),
            ]);

            return $proxyResponse;
        }

        return response()->json($merged, 200);
    }
}
