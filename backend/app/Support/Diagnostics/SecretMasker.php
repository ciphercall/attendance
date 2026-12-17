<?php

namespace App\Support\Diagnostics;

/**
 * Removes credential values before anything diagnostic is displayed, stored or
 * downloaded.
 *
 * The alternative — masking in each call site — is how a page and its download
 * end up disagreeing about what is safe to show.
 */
final class SecretMasker
{
    private const MASK = '[MASKED]';

    /**
     * Each pattern keeps the key and replaces only the value, so a line stays
     * readable: `"password":"[MASKED]"` still tells you the field was present.
     */
    private const PATTERNS = [
        // Authorization: Bearer abc / "authorization": "abc"
        '/(authorization["\']?\s*[:=]\s*["\']?)([^"\',}\s]+)/i',
        // JSON and header forms of the usual credential keys.
        '/((?:password|passwd|push_password|secret|api_key|apikey|access_token|refresh_token|token)["\']?\s*[:=]\s*["\']?)([^"\',}\s]+)/i',
        // Cookie / Set-Cookie header lines.
        '/((?:set-)?cookie\s*:\s*)(.+)$/im',
    ];

    public static function mask(string $text): string
    {
        if ($text === '') {
            return $text;
        }

        foreach (self::PATTERNS as $pattern) {
            $masked = preg_replace($pattern, '$1'.self::MASK, $text);

            if ($masked !== null) {
                $text = $masked;
            }
        }

        return $text;
    }

    /**
     * Shorten for display without cutting a multi-byte character in half.
     */
    public static function preview(string $text, int $limit = 400): string
    {
        $masked = self::mask($text);

        if (mb_strlen($masked) <= $limit) {
            return $masked;
        }

        return mb_substr($masked, 0, $limit).'…';
    }
}
