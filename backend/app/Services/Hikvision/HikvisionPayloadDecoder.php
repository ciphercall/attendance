<?php

namespace App\Services\Hikvision;

use App\Models\HikvisionDevice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class HikvisionPayloadDecoder
{
    public function __construct(private HikvisionCrypto $crypto) {}

    /**
     * @return array<string, mixed>|null Null means the body could not be decrypted or parsed.
     */
    public function decodeRequest(Request $request, HikvisionDevice $device): ?array
    {
        $raw = $request->getContent();
        if ($raw === '') {
            return [];
        }

        $material = $this->crypto->requestKeyMaterial($request);
        if ($material !== null) {
            $plain = $this->crypto->decryptPayload($raw, $device, $material);
            if ($plain === null) {
                Log::warning('hikvision.decrypt_failed', ['device' => $device->device_id]);

                return null;
            }

            $raw = $plain;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function decodeData(?string $format, ?string $data): ?array
    {
        if (! is_string($data) || $data === '') {
            return null;
        }

        $format = strtolower((string) $format);

        if ($format === 'boundarydata') {
            return $this->decodeBoundary($data);
        }

        $text = $this->maybeBase64($data);

        if ($format === 'xmldata') {
            return $this->xmlToArray($text);
        }

        $decoded = json_decode($text, true);

        return is_array($decoded) ? $decoded : null;
    }

    public function maybeBase64(string $data): string
    {
        $decoded = base64_decode($data, true);
        if ($decoded === false || trim($decoded) === '') {
            return $data;
        }

        $trimmed = ltrim($decoded);

        // JSON/XML payloads may contain UTF-8 names, so do not restrict to ASCII.
        if ($trimmed !== '' && in_array($trimmed[0], ['{', '[', '<'], true)) {
            return $decoded;
        }

        return $data;
    }

    /**
     * boundaryData carries a JSON part plus a binary picture part. The JSON is
     * extracted by locating the first JSON object; the binary is left untouched.
     *
     * @return array<string, mixed>|null
     */
    private function decodeBoundary(string $data): ?array
    {
        $decoded = base64_decode($data, true);
        $raw = $decoded === false ? $data : $decoded;

        if (preg_match('/\{\s*"[^"]+"\s*:/', $raw, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $start = $match[0][1];
        $length = strlen($raw);
        $depth = 0;
        $inString = false;
        $escaped = false;

        for ($i = $start; $i < $length; $i++) {
            $char = $raw[$i];
            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $inString = false;
                }

                continue;
            }

            if ($char === '"') {
                $inString = true;
            } elseif ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                $depth--;
                if ($depth === 0) {
                    $decodedJson = json_decode(substr($raw, $start, $i - $start + 1), true);

                    return is_array($decodedJson) ? $decodedJson : null;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function xmlToArray(string $xml): ?array
    {
        $previous = libxml_use_internal_errors(true);
        $element = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($element === false) {
            return null;
        }

        $encoded = json_encode($element);
        $decoded = json_decode((string) $encoded, true);

        return is_array($decoded) ? $decoded : null;
    }
}
