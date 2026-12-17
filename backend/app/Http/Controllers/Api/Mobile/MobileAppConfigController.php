<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Services\Mobile\MobileAppConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MobileAppConfigController extends Controller
{
    public function __construct(
        private MobileAppConfigService $configService,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $config = $this->configService->buildPublicConfig();

        $etag = '"'.md5(json_encode($config)).'"';

        if ($request->header('If-None-Match') === $etag) {
            return response()->json(null, 304);
        }

        return response()
            ->json($config)
            ->header('Cache-Control', 'public, max-age=60')
            ->header('ETag', $etag);
    }
}
