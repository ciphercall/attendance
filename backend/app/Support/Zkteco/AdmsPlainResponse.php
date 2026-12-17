<?php

namespace App\Support\Zkteco;

use Illuminate\Http\Response;

/**
 * Plain-text HTTP responses for ZKTeco embedded devices.
 *
 * SenseFace firmware often rejects chunked bodies, Laravel session cookies,
 * and responses without an explicit Content-Length. Security PUSH devices
 * (SenseFace 3.3.x) expect application/push when Accept requests it.
 */
final class AdmsPlainResponse
{
    /**
     * @param  array<string, string>  $extraHeaders
     */
    public static function make(string $body, int $status = 200, array $extraHeaders = [], ?string $accept = null): Response
    {
        $contentType = self::resolveContentType($accept);

        $headers = array_merge([
            'Content-Type' => $contentType,
            'Content-Length' => (string) strlen($body),
            'Connection' => 'close',
            'Cache-Control' => 'no-store',
        ], $extraHeaders);

        return response($body, $status, $headers);
    }

    private static function resolveContentType(?string $accept): string
    {
        if ($accept !== null && str_contains(strtolower($accept), 'application/push')) {
            return 'application/push;charset=UTF-8';
        }

        return 'text/plain; charset=UTF-8';
    }
}
