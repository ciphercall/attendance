<?php

namespace App\Services\Mobile;

use App\Models\MobileFcmToken;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Sends FCM HTTP v1 data-only geo wake messages using a Firebase service account.
 *
 * Env:
 * - GEO_FCM_WAKE_ENABLED=true
 * - FIREBASE_CREDENTIALS=/absolute/path/to/service-account.json
 * - FIREBASE_PROJECT_ID=optional-override (else project_id from JSON)
 */
class FirebaseGeoWakeService
{
    public function isEnabled(): bool
    {
        return (bool) config('zkteco.geo_fcm_wake.enabled', false);
    }

    /**
     * @return array{sent:int, failed:int, skipped:int, errors:list<string>}
     */
    public function wakeEnabledTokens(?int $employeeId = null, bool $pretend = false): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'errors' => []];

        if (! $this->isEnabled() && ! $pretend) {
            $result['errors'][] = 'GEO_FCM_WAKE_ENABLED is false.';

            return $result;
        }

        $query = MobileFcmToken::query()->where('geo_tracking_enabled', true);
        if ($employeeId !== null && $employeeId > 0) {
            $query->where('employee_id', $employeeId);
        }

        $tokens = $query->orderBy('id')->get();
        if ($tokens->isEmpty()) {
            $result['skipped'] = 1;

            return $result;
        }

        if ($pretend) {
            $result['sent'] = $tokens->count();

            return $result;
        }

        $credentialsPath = (string) config('zkteco.geo_fcm_wake.credentials');
        if ($credentialsPath === '' || ! is_readable($credentialsPath)) {
            $result['errors'][] = 'FIREBASE_CREDENTIALS path missing or unreadable.';

            return $result;
        }

        $json = json_decode((string) file_get_contents($credentialsPath), true);
        if (! is_array($json) || empty($json['client_email']) || empty($json['private_key'])) {
            $result['errors'][] = 'Invalid Firebase service account JSON.';

            return $result;
        }

        $projectId = (string) (config('zkteco.geo_fcm_wake.project_id') ?: ($json['project_id'] ?? ''));
        if ($projectId === '') {
            $result['errors'][] = 'FIREBASE_PROJECT_ID missing and not present in credentials JSON.';

            return $result;
        }

        try {
            $accessToken = $this->fetchAccessToken($json);
        } catch (\Throwable $e) {
            $result['errors'][] = 'OAuth token failed: '.$e->getMessage();

            return $result;
        }

        foreach ($tokens as $row) {
            try {
                $this->sendDataMessage($projectId, $accessToken, (string) $row->fcm_token);
                $result['sent']++;
                $row->forceFill(['last_seen_at' => now()])->save();
            } catch (\Throwable $e) {
                $result['failed']++;
                $result['errors'][] = "token#{$row->id}: ".$e->getMessage();
                Log::warning('FCM geo wake failed', [
                    'token_id' => $row->id,
                    'employee_id' => $row->employee_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $serviceAccount
     */
    private function fetchAccessToken(array $serviceAccount): string
    {
        $now = time();
        $header = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claim = $this->base64UrlEncode(json_encode([
            'iss' => $serviceAccount['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ]));

        $unsigned = $header.'.'.$claim;
        $privateKey = openssl_pkey_get_private($serviceAccount['private_key']);
        if ($privateKey === false) {
            throw new RuntimeException('Unable to parse service account private key.');
        }

        $signature = '';
        if (! openssl_sign($unsigned, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Unable to sign service account JWT.');
        }

        $jwt = $unsigned.'.'.$this->base64UrlEncode($signature);

        $response = Http::asForm()
            ->timeout(20)
            ->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('Google OAuth failed: '.$response->body());
        }

        $token = $response->json('access_token');
        if (! is_string($token) || $token === '') {
            throw new RuntimeException('Google OAuth response missing access_token.');
        }

        return $token;
    }

    private function sendDataMessage(string $projectId, string $accessToken, string $fcmToken): void
    {
        $url = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";

        $response = Http::withToken($accessToken)
            ->acceptJson()
            ->timeout(20)
            ->post($url, [
                'message' => [
                    'token' => $fcmToken,
                    'data' => [
                        'type' => 'geo_wake',
                    ],
                    // Data-only: wake app without showing a notification.
                    'android' => [
                        'priority' => 'high',
                    ],
                ],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('FCM send failed HTTP '.$response->status().': '.$response->body());
        }
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
