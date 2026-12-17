<?php

namespace App\Services\Hikvision;

use App\Models\HikvisionDevice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class HikvisionProtocolAuthenticator
{
    public function __construct(private HikvisionCrypto $crypto) {}

    public function ensureCredentials(HikvisionDevice $device): HikvisionDevice
    {
        $dirty = false;

        if (! $device->auth_salt) {
            $device->auth_salt = $this->crypto->randomHex(32);
            $dirty = true;
        }

        if (! $device->push_username) {
            $device->push_username = (string) config('hikvision.auth.username', 'admin');
            $dirty = true;
        }

        // Seed a new row from config. Existing rows are authoritative so an
        // old env value or config cache cannot break a registered terminal.
        if ($device->push_password === null) {
            $effectivePassword = (string) config('hikvision.auth.password', '');
            if ($effectivePassword !== '') {
                $device->push_password = $effectivePassword;
                $dirty = true;
            }
        }

        $iterations = max(500, min(5000, (int) ($device->auth_iterations ?: config('hikvision.auth.iterations', 500))));
        if ((int) $device->auth_iterations !== $iterations) {
            $device->auth_iterations = $iterations;
            $dirty = true;
        }

        if ($dirty) {
            $device->save();
        }

        return $device;
    }

    public function issueChallenge(HikvisionDevice $device): string
    {
        $challenge = $this->nextChallenge();

        $device->forceFill([
            'auth_challenge' => $challenge,
            'auth_challenge_at' => Carbon::now(),
        ])->save();

        return $challenge;
    }

    public function rotateChallenge(HikvisionDevice $device): string
    {
        return $this->issueChallenge($device);
    }

    public function challengeTtlSeconds(): int
    {
        $interval = max(1, (int) config('hikvision.auth.command_interval', 5));
        $intervals = max(1, (int) config('hikvision.auth.challenge_intervals', 3));

        return $interval * $intervals;
    }

    private function staticChallenge(): string
    {
        return trim((string) config('hikvision.auth.static_challenge', ''));
    }

    private function nextChallenge(): string
    {
        return $this->staticChallenge() !== ''
            ? $this->staticChallenge()
            : $this->crypto->randomHex(32);
    }

    public function challengeValid(HikvisionDevice $device): bool
    {
        if ($this->staticChallenge() !== '') {
            return (bool) $device->auth_challenge;
        }

        if (! $device->auth_challenge || ! $device->auth_challenge_at) {
            return false;
        }

        return $device->auth_challenge_at->copy()
            ->addSeconds($this->challengeTtlSeconds())
            ->isFuture();
    }

    /**
     * Verify and consume the current challenge atomically. Returns the next
     * challenge on success; null when the header is invalid, expired or replayed.
     */
    public function consumeChallenge(HikvisionDevice $device, ?string $provided): ?string
    {
        return DB::transaction(function () use ($device, $provided): ?string {
            $fresh = HikvisionDevice::query()->whereKey($device->id)->lockForUpdate()->first();

            if ($fresh === null || ! $this->verifyAuthHeader($fresh, $provided)) {
                return null;
            }

            $challenge = $this->nextChallenge();
            $fresh->forceFill([
                'auth_challenge' => $challenge,
                'auth_challenge_at' => Carbon::now(),
            ])->save();

            return $challenge;
        });
    }

    public function verifyAuthHeader(HikvisionDevice $device, ?string $provided): bool
    {
        $provided = trim((string) $provided);
        if ($provided === '' || ! $this->challengeValid($device)) {
            return false;
        }

        $expected = $this->crypto->expectedAuthHeader($device, (string) $device->auth_challenge);

        return hash_equals($expected, $provided);
    }

    public function verifyLogin(HikvisionDevice $device, ?string $loginPassword): bool
    {
        $loginPassword = trim((string) $loginPassword);
        if ($loginPassword === '' || ! $device->auth_challenge) {
            return false;
        }

        // Fail closed until a platform password exists. Explicit unauthenticated
        // mode bypasses login entirely via authDisabled().
        if ($this->crypto->credentials($device)['password'] === '') {
            return false;
        }

        $expected = $this->crypto->expectedLoginPassword($device, (string) $device->auth_challenge);

        return hash_equals($expected, $loginPassword);
    }

    /**
     * OTAP allows an unauthenticated mode when no platform username/password is
     * configured. Production deployments should always set a password.
     */
    public function authDisabled(HikvisionDevice $device): bool
    {
        if (! config('hikvision.auth.allow_unauthenticated', false)) {
            return false;
        }

        $credentials = $this->crypto->credentials($device);

        return $credentials['password'] === '';
    }

    public function locked(HikvisionDevice $device): bool
    {
        return $device->locked_until !== null && $device->locked_until->isFuture();
    }

    public function recordFailedLogin(HikvisionDevice $device): void
    {
        $attempts = (int) $device->login_attempts + 1;
        $max = max(1, (int) config('hikvision.auth.max_login_attempts', 5));

        $device->login_attempts = $attempts;
        if ($attempts >= $max) {
            $device->locked_until = Carbon::now()->addSeconds(
                max(10, (int) config('hikvision.auth.lock_seconds', 60))
            );
        }
        $device->save();
    }

    public function recordSuccessfulLogin(HikvisionDevice $device): void
    {
        $device->forceFill([
            'login_attempts' => 0,
            'locked_until' => null,
            'last_registered_at' => Carbon::now(),
            'last_seen_at' => Carbon::now(),
            'status' => 'registered',
        ])->save();
    }
}
