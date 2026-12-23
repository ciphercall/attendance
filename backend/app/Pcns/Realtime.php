<?php

namespace App\Pcns;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class Realtime
{
    public static function config(): ?array
    {
        $key = config('reverb.apps.apps.0.key');
        $secret = config('reverb.apps.apps.0.secret');
        $id = config('reverb.apps.apps.0.app_id');
        if (! $key || ! $secret || ! $id) {
            return null;
        }

        return ['id' => (string) $id, 'key' => (string) $key, 'secret' => (string) $secret];
    }

    public static function enabled(): bool
    {
        return (bool) config('pcns.enabled') && self::config() !== null;
    }

    public static function browserUrl(): string
    {
        $override = config('pcns.reverb_url');
        if ($override) {
            return rtrim((string) $override, '/');
        }
        $request = request();
        $scheme = $request->isSecure() ? 'wss' : 'ws';
        $host = $request->getHost();
        $port = $request->getPort();
        if (! in_array($port, [80, 443], true)) {
            $host .= ':'.$port;
        }

        return $scheme.'://'.$host;
    }

    public static function token($user): string
    {
        $now = time();
        $claims = ['sub' => (int) $user->id, 'aud' => 'socket', 'iat' => $now, 'exp' => $now + 300];
        $data = rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');

        return $data.'.'.hash_hmac('sha256', 'pcns-socket.'.$data, self::signingKey());
    }

    public static function verifyToken(?string $token, $user): bool
    {
        $parts = explode('.', (string) $token);
        if (count($parts) !== 2) {
            return false;
        }
        [$data, $sig] = $parts;
        $expected = hash_hmac('sha256', 'pcns-socket.'.$data, self::signingKey());
        if (! hash_equals($expected, $sig)) {
            return false;
        }
        $claims = json_decode((string) base64_decode(strtr($data, '-_', '+/')), true);
        if (! is_array($claims)) {
            return false;
        }

        return ($claims['aud'] ?? null) === 'socket'
            && (int) ($claims['sub'] ?? 0) === (int) $user->id
            && (int) ($claims['exp'] ?? 0) >= time();
    }

    public static function authorize(string $socketId, string $channel): array
    {
        $c = self::config();
        abort_unless($c, 403);

        return ['auth' => $c['key'].':'.hash_hmac('sha256', $socketId.':'.$channel, $c['secret'])];
    }

    /** @param array<int,int|string> $userIds */
    public static function notify(array $userIds): void
    {
        $c = self::config();
        if (! $c || ! $userIds) {
            return;
        }
        $base = rtrim((string) config('pcns.reverb_internal_url', 'http://127.0.0.1:8080'), '/');
        foreach (array_unique(array_map('intval', $userIds)) as $uid) {
            $body = json_encode([
                'name' => 'inbox.changed',
                'channels' => ['private-user.'.$uid],
                'data' => '{}',
            ]);
            $path = '/apps/'.$c['id'].'/events';
            $query = http_build_query([
                'auth_key' => $c['key'],
                'auth_timestamp' => time(),
                'auth_version' => '1.0',
                'body_md5' => md5($body),
            ]);
            $sig = hash_hmac('sha256', "POST\n$path\n$query", $c['secret']);
            try {
                Http::withoutRedirecting()
                    ->timeout(2)
                    ->withBody($body, 'application/json')
                    ->post($base.$path.'?'.$query.'&auth_signature='.$sig);
            } catch (Throwable $e) {
                Log::warning('PCNS realtime signal failed', ['user' => $uid, 'error' => class_basename($e)]);
            }
        }
    }

    private static function signingKey(): string
    {
        $c = self::config();

        return (string) ($c['secret'] ?? config('app.key'));
    }
}
