<?php

namespace App\Pcns;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Signed service calls to this instance's PCNS Hub plus the short-lived user
 * tokens the inbox/socket proxies are authorized with. The service secret never
 * leaves the server; the browser only ever sees a 300 s `inbox` or `socket`
 * token minted for the authenticated user.
 */
final class Client
{
    private static function http()
    {
        $url = rtrim((string) config('pcns.url'), '/');
        $secure = str_starts_with($url, 'https://');
        $local = app()->environment('local', 'testing')
            && preg_match('#^http://(localhost|127\.0\.0\.1)(:\d+)?$#D', $url);
        $internal = config('pcns.allow_http') && str_starts_with($url, 'http://');
        abort_unless(
            config('pcns.enabled')
                && config('pcns.key')
                && config('pcns.secret')
                && ($secure || $local || $internal),
            503,
            'Notification service unavailable',
        );

        return Http::baseUrl($url.'/api/v1')
            ->withHeaders(['X-PCNS-Key-Id' => config('pcns.key')])
            ->acceptJson()
            ->withoutRedirecting()
            ->connectTimeout(2)
            ->timeout(5);
    }

    public static function signed(string $method, string $path, string $raw, ?string $uuid = null)
    {
        $ts = (string) time();
        $input = $uuid ? $raw : $method."\n/api/v1/".$path."\n".$raw;
        $headers = [
            'X-PCNS-Timestamp' => $ts,
            'X-PCNS-Signature' => 'sha256='.hash_hmac('sha256', $ts.'.'.$input, config('pcns.secret')),
        ];
        if ($uuid) {
            $headers['Idempotency-Key'] = $uuid;
        }

        return self::http()->withHeaders($headers)->withBody($raw, 'application/json')->send($method, $path);
    }

    public static function sync(string $path, array $payload): array
    {
        $raw = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $res = self::signed('PUT', $path, $raw);
        abort_unless($res->successful(), 503, 'Notification registry sync failed (HTTP '.$res->status().')');

        return (array) $res->json();
    }

    public static function token($user, string $aud, array $refs)
    {
        abort_unless(Access::active($user) && $refs, 403);
        abort_unless(config('pcns.secret') && config('pcns.enabled'), 503);
        $now = time();
        $claims = [
            'sub' => (int) $user->id,
            'app' => (string) config('pcns.app'),
            'company_refs' => array_map('strval', $refs),
            'aud' => $aud,
            'iat' => $now,
            'exp' => $now + 300,
        ];
        $data = rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');

        return $data.'.'.hash_hmac('sha256', 'pcns.'.$data, config('pcns.secret'));
    }

    public static function authorize(string $token, string $socket, string $channel)
    {
        try {
            $r = self::http()
                ->withToken($token)
                ->withHeaders(['Origin' => config('pcns.origin')])
                ->post('socket/authorize', [
                    'socket_id' => $socket,
                    'channel_name' => $channel,
                ]);
        } catch (ConnectionException) {
            abort(503, 'Notification service unavailable');
        }
        abort_unless($r->successful(), 403);

        return $r->json();
    }

    public static function proxy($user, array $refs, string $method, string $path, array $params = [])
    {
        try {
            $res = self::http()
                ->withToken(self::token($user, 'inbox', $refs))
                ->send($method, $path, [$method === 'GET' ? 'query' : 'json' => $params]);
        } catch (ConnectionException) {
            abort(503, 'Notification service unavailable');
        }
        if (! $res->successful()) {
            abort(
                in_array($res->status(), [403, 404, 422, 429]) ? $res->status() : 503,
                'Inbox unavailable.',
            );
        }

        return $res->json();
    }
}
