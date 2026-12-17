<?php

namespace App\Services\Integration;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ErpUserProxyClient
{
    public function forwardGet(Request $request, string $apiPath, array $query = [], bool $requireUserBearer = false, ?int $timeoutSeconds = null): Response
    {
        if (! config('erp.enabled')) {
            return response()->json(['message' => 'ERP API is not enabled.'], 503);
        }

        $baseUrl = rtrim((string) config('erp.base_url'), '/');
        if ($baseUrl === '') {
            return response()->json(['message' => 'ERP API is not configured.'], 503);
        }

        $token = $request->bearerToken();
        if ($requireUserBearer) {
            if (! is_string($token) || trim($token) === '') {
                return response()->json(['message' => 'Authorization Token not found'], 401);
            }
        } else {
            $token = is_string($token) && trim($token) !== ''
                ? $token
                : (string) config('erp.token');
        }

        if ($token === '') {
            return response()->json(['message' => 'Authorization Token not found'], 401);
        }

        $path = str_starts_with($apiPath, '/') ? $apiPath : '/'.$apiPath;
        $mergedQuery = $query !== [] ? $query : $request->query();

        try {
            $response = Http::timeout($timeoutSeconds ?? (int) config('erp.timeout', 15))
                ->acceptJson()
                ->withToken($token)
                ->get($baseUrl.$path, $mergedQuery);
        } catch (Throwable $exception) {
            Log::warning('ERP proxy request failed', [
                'path' => $path,
                'message' => $exception->getMessage(),
            ]);

            return response()->json(['message' => 'ERP proxy request failed.'], 502);
        }

        return response($response->body(), $response->status(), [
            'Content-Type' => $response->header('Content-Type', 'application/json'),
        ]);
    }
}
