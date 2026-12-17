<?php

namespace App\Support\Zkteco;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Per-device Security PUSH session for SenseFace firmware.
 *
 * Protocol: token = MD5(RegistryCode + SerialNumber + SessionID) as lowercase hex.
 * SessionID must be separate from RegistryCode.
 */
final class ZktecoDeviceSession
{
    private const CACHE_TTL_SECONDS = 86400 * 365;

    public static function registryCode(string $sn): string
    {
        return md5('zkteco-adms-'.$sn);
    }

    public static function sessionId(string $sn): string
    {
        return Cache::remember(
            "zkteco:session:{$sn}",
            self::CACHE_TTL_SECONDS,
            fn () => strtoupper(md5('zkteco-session-'.$sn))
        );
    }

    public static function computeToken(string $sn): string
    {
        return md5(self::registryCode($sn).$sn.self::sessionId($sn));
    }

    public static function cookieHeader(Request $request, string $sn): string
    {
        return 'token='.self::resolveTokenFromRequest($request, $sn).'; Path=/iclock';
    }

    public static function resolveTokenFromRequest(Request $request, string $sn): string
    {
        $expected = self::computeToken($sn);
        $incoming = self::parseTokenCookie((string) ($request->cookie('token') ?? ''));

        if ($incoming === '') {
            return $expected;
        }

        if ($incoming !== $expected) {
            Log::info('ZKTeco: token cookie mismatch (echoing incoming)', [
                'device_sn' => $sn,
                'incoming' => $incoming,
                'expected' => $expected,
            ]);
        }

        return $incoming;
    }

    private static function parseTokenCookie(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }

        // Device may send "token=abc,timestamp=..." in the Cookie header.
        if (str_contains($raw, ',')) {
            $raw = explode(',', $raw, 2)[0];
        }

        if (str_starts_with(strtolower($raw), 'token=')) {
            return trim(substr($raw, 6));
        }

        return $raw;
    }
}
