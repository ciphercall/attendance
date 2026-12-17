<?php

namespace App\Services\Hikvision;

use App\Models\HikvisionDevice;
use Illuminate\Http\Request;

class HikvisionCrypto
{
    /**
     * Existing device rows are authoritative for login. The configured
     * credential only seeds a new row; a stale env or config cache cannot
     * override a terminal that is already registered.
     *
     * @return array{username: string, password: string, salt: string, iterations: int}
     */
    public function credentials(HikvisionDevice $device): array
    {
        $configuredUsername = (string) config('hikvision.auth.username', 'admin');
        $configuredPassword = (string) config('hikvision.auth.password', '');

        return [
            'username' => (string) ($device->push_username ?: $configuredUsername),
            'password' => (string) ($device->push_password ?: $configuredPassword),
            'salt' => (string) ($device->auth_salt ?: ''),
            'iterations' => max(500, min(5000, (int) ($device->auth_iterations ?: config('hikvision.auth.iterations', 500)))),
        ];
    }

    /**
     * HexTostring(SHA256(username + salt + password)). The hex digest is itself
     * used as the PBKDF2 password prefix (OTAP spec 5.3 / 7.2).
     */
    public function passwordHash(HikvisionDevice $device): string
    {
        $c = $this->credentials($device);

        return hash('sha256', $c['username'].$c['salt'].$c['password']);
    }

    public function expectedLoginPassword(HikvisionDevice $device, string $challenge): string
    {
        $c = $this->credentials($device);

        // OTAP expects the 64-byte derived key as 128 hex characters.
        // hash_pbkdf2(..., 64, false) returns only 64 hex characters, so
        // derive raw bytes first and hex-encode them.
        $derived = hash_pbkdf2(
            'sha256',
            $this->passwordHash($device).$challenge,
            $c['salt'],
            $c['iterations'],
            64,
            true
        );

        return bin2hex($derived);
    }

    public function expectedAuthHeader(HikvisionDevice $device, string $challenge): string
    {
        return hash('sha256', $this->passwordHash($device).$challenge);
    }

    /**
     * OTAP derives a 64-byte key; AES-128/256 uses the first 16/32 bytes.
     * The "random" query parameter changes on every interaction.
     */
    public function interactionKey(HikvisionDevice $device, string $random, int $security): string
    {
        $c = $this->credentials($device);
        $derived = hash_pbkdf2(
            'sha256',
            $this->passwordHash($device).$random,
            $c['salt'],
            $c['iterations'],
            64,
            true
        );

        return substr($derived, 0, $security === 4 ? 32 : 16);
    }

    /**
     * @return array{security: int, iv: string, random: string}|null
     */
    public function requestKeyMaterial(Request $request): ?array
    {
        $security = filter_var($request->query('security'), FILTER_VALIDATE_INT);
        if (! in_array($security, [3, 4], true)) {
            return null;
        }

        $iv = trim((string) $request->query('iv', ''));
        $random = trim((string) $request->query('random', ''));

        if ($iv === '' || $random === '' || strlen($iv) !== 32 || ! ctype_xdigit($iv)) {
            return null;
        }

        return ['security' => $security, 'iv' => $iv, 'random' => $random];
    }

    public function decryptPayload(string $ciphertext, HikvisionDevice $device, array $material): ?string
    {
        $key = $this->interactionKey($device, $material['random'], $material['security']);
        $iv = hex2bin($material['iv']);
        if ($iv === false || strlen($iv) !== 16) {
            return null;
        }

        $plain = openssl_decrypt(
            $ciphertext,
            $material['security'] === 4 ? 'aes-256-cbc' : 'aes-128-cbc',
            $key,
            OPENSSL_RAW_DATA,
            $iv
        );

        return $plain === false ? null : $plain;
    }

    public function encryptPayload(string $plaintext, HikvisionDevice $device, array $material): ?string
    {
        $key = $this->interactionKey($device, $material['random'], $material['security']);
        $iv = hex2bin($material['iv']);
        if ($iv === false || strlen($iv) !== 16) {
            return null;
        }

        $ciphertext = openssl_encrypt(
            $plaintext,
            $material['security'] === 4 ? 'aes-256-cbc' : 'aes-128-cbc',
            $key,
            OPENSSL_RAW_DATA,
            $iv
        );

        return $ciphertext === false ? null : $ciphertext;
    }

    public function randomHex(int $bytes = 32): string
    {
        return bin2hex(random_bytes($bytes));
    }
}
