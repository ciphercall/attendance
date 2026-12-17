<?php

namespace App\Http\Middleware;

use App\Models\ZktecoRawLog;
use App\Support\Diagnostics\SecretMasker;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records what we answered for an ADMS request.
 *
 * Placed on the whole /iclock group rather than each action: the handlers have
 * eleven return points between them, and a diagnostic that only covers the
 * paths someone remembered to instrument is worse than none.
 */
class LogAdmsResponse
{
    private const PREVIEW_BYTES = 1024;

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $logId = $request->attributes->get('zkteco_raw_log_id');
        if (! is_numeric($logId)) {
            return $response;
        }

        try {
            $preview = SecretMasker::preview((string) $response->getContent(), self::PREVIEW_BYTES);

            ZktecoRawLog::query()->whereKey((int) $logId)->update([
                'response_status' => $response->getStatusCode(),
                'response_preview' => $preview !== '' ? $preview : null,
            ]);
        } catch (\Throwable) {
            // Diagnostics must never be the reason a device upload fails.
        }

        return $response;
    }
}
