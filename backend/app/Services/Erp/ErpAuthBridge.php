<?php

namespace App\Services\Erp;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Session;
use Throwable;
use Illuminate\Support\Facades\Http;

class ErpAuthBridge
{
    private const SESSION_TOKEN_KEY = 'erp.auth.token';

    /**
     * @return array{
     *   bridged: bool,
     *   status: string,
     *   message: string,
     *   token?: string,
     *   token_type?: string,
     *   expires_in?: int|null
     * }
     */
    public function issueTokenForCredentials(string $email, string $password): array
    {
        if (! $this->isEnabled()) {
            return [
                'bridged' => false,
                'status' => 'disabled',
                'message' => 'ERP auth bridge is disabled.',
            ];
        }

        try {
            $response = Http::timeout(config('erp.auth_timeout'))
                ->acceptJson()
                ->baseUrl(config('erp.base_url'))
                ->post(config('erp.auth_login_path'), [
                    'email' => $email,
                    'password' => $password,
                ]);
        } catch (Throwable $exception) {
            return [
                'bridged' => false,
                'status' => 'failed',
                'message' => 'ERP auth bridge request failed.',
            ];
        }

        if (! $response->successful()) {
            return [
                'bridged' => false,
                'status' => 'failed',
                'message' => (string) ($response->json('message') ?? 'ERP login failed.'),
            ];
        }

        $token = $this->extractToken((array) $response->json());
        if (! $token) {
            return [
                'bridged' => false,
                'status' => 'failed',
                'message' => 'ERP login succeeded but no token was returned.',
            ];
        }

        return [
            'bridged' => true,
            'status' => 'ok',
            'message' => 'ERP token issued successfully.',
            'token' => $token,
            'token_type' => (string) ($response->json('token_type') ?? 'bearer'),
            'expires_in' => $response->json('expires_in'),
        ];
    }

    public function storeTokenInSession(Request $request, array $bridgeResult): bool
    {
        if (! $request->hasSession()) {
            return false;
        }

        $token = Arr::get($bridgeResult, 'token');
        if (! is_string($token) || $token === '') {
            return false;
        }

        $request->session()->put(self::SESSION_TOKEN_KEY, $token);

        return true;
    }

    public function getTokenFromSession(Request $request): ?string
    {
        if ($request->hasSession()) {
            $token = $request->session()->get(self::SESSION_TOKEN_KEY);

            if (is_string($token) && $token !== '') {
                return $token;
            }
        }

        $token = Session::get(self::SESSION_TOKEN_KEY);

        return is_string($token) && $token !== '' ? $token : null;
    }

    public function clearTokenFromSession(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget(self::SESSION_TOKEN_KEY);
        }
    }

    public function logoutWithToken(string $token): array
    {
        if (! $this->isEnabled()) {
            return [
                'status' => 'disabled',
                'message' => 'ERP auth bridge is disabled.',
            ];
        }

        if ($token === '') {
            return [
                'status' => 'skipped',
                'message' => 'No ERP token available in session.',
            ];
        }

        try {
            $response = Http::timeout(config('erp.auth_timeout'))
                ->acceptJson()
                ->baseUrl(config('erp.base_url'))
                ->withToken($token)
                ->post(config('erp.auth_logout_path'));
        } catch (Throwable $exception) {
            return [
                'status' => 'failed',
                'message' => 'ERP logout request failed.',
            ];
        }

        if (! $response->successful()) {
            return [
                'status' => 'failed',
                'message' => (string) ($response->json('message') ?? 'ERP logout failed.'),
            ];
        }

        return [
            'status' => 'ok',
            'message' => 'ERP logout completed.',
        ];
    }

    public function isEnabled(): bool
    {
        return (bool) config('erp.auth_bridge_enabled')
            && config('erp.base_url') !== ''
            && config('erp.auth_login_path') !== ''
            && config('erp.auth_logout_path') !== '';
    }

    private function extractToken(array $payload): ?string
    {
        $token = $payload['token'] ?? $payload['access_token'] ?? $payload['jwt'] ?? null;

        return is_string($token) && $token !== '' ? $token : null;
    }
}

