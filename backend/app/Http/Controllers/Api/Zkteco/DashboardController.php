<?php

namespace App\Http\Controllers\Api\Zkteco;

use App\Http\Controllers\Controller;
use App\Http\Presenters\Integration\ZktecoIntegrationPresenter;
use App\Http\Support\IntegrationRequestNormalizer;
use App\Services\ZKTeco\ZktecoDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(
        private ZktecoDashboardService $dashboardService,
        private ZktecoIntegrationPresenter $presenter,
    ) {}

    public function stats(): JsonResponse
    {
        return response()->json(
            $this->presenter->stats($this->dashboardService->stats(null))
        );
    }

    public function accessEvents(Request $request): JsonResponse
    {
        $request = IntegrationRequestNormalizer::normalizeDashboardRequest($request);

        return response()->json(
            $this->presenter->paginatedTab(
                $this->dashboardService->accessEvents($request, null),
                'events'
            )
        );
    }

    public function deviceStatus(Request $request): JsonResponse
    {
        $request = IntegrationRequestNormalizer::normalizeDashboardRequest($request);

        return response()->json(
            $this->presenter->paginatedTab(
                $this->dashboardService->deviceStatus($request, null),
                'states'
            )
        );
    }

    public function users(Request $request): JsonResponse
    {
        $request = IntegrationRequestNormalizer::normalizeDashboardRequest($request);

        return response()->json(
            $this->presenter->paginatedTab(
                $this->dashboardService->users($request, null),
                'users'
            )
        );
    }

    public function rawLogs(Request $request): JsonResponse
    {
        $request = IntegrationRequestNormalizer::normalizeDashboardRequest($request);

        return response()->json(
            $this->presenter->rawLogs($this->dashboardService->rawLogs($request, null))
        );
    }

    public function timeline(Request $request): JsonResponse
    {
        return response()->json($this->dashboardService->timeline($request, null));
    }
}
