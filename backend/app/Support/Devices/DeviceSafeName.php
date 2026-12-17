<?php

namespace App\Support\Devices;

/**
 * Normalises an ERP display name into something a terminal will actually store.
 *
 * The ERP name is "Abdul Karim (233)". ZKTeco firmware keeps the name in a fixed
 * byte buffer and expects ASCII, so a longer or non-ASCII value comes back
 * truncated. That made a rename look permanently out of date and re-queued it on
 * every sync, so the name is normalised once here and both stored and sent.
 *
 * The employee number in parentheses is what operators need on the terminal, so
 * it survives truncation; the human name gives up the bytes instead.
 */
final class DeviceSafeName
{
    public static function forZkteco(string $name): string
    {
        // Fallback matches config/zkteco.php's default. They disagreed once
        // (24 here, 40 there), so a missing config entry silently reintroduced
        // the short cut. A test asserts the two agree.
        return self::format($name, (int) config('zkteco.device_name_max_bytes', 40), true);
    }

    /**
     * Whether a stored name still uses a legacy format.
     *
     * Shares the patterns with split() so the detector and the normaliser can
     * never disagree about what "legacy" means. Used to find roster rows that
     * were written before the `Name (233)` format and never re-pushed.
     */
    public static function isLegacyFormat(string $name): bool
    {
        return self::split(trim($name)) !== null && ! self::isCurrentFormat($name);
    }

    /** Whether a name already reads exactly `Label (233)`. */
    private static function isCurrentFormat(string $name): bool
    {
        $parts = self::split($name);

        if ($parts === null) {
            return false;
        }

        [$label, $number] = $parts;

        return trim($name) === trim($label.' ('.$number.')') || preg_match('/^\s*\(\s*\d+\s*\)\s*$/', $label) === 1;
    }

    public static function forHikvision(string $name): string
    {
        return self::format($name, (int) config('zkteco.hikvision_name_max_bytes', 32), false);
    }

    private static function format(string $name, int $maxBytes, bool $asciiOnly): string
    {
        $maxBytes = max(8, $maxBytes);
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);

        // Parse the "(233)" tail before rewriting characters, since the ERP
        // separators are exactly the non-ASCII ones being replaced.
        $parts = self::split($name);

        if ($parts === null) {
            $label = $asciiOnly ? self::toAscii($name) : $name;

            if ($label === '') {
                return 'Employee';
            }

            if (strlen($label) <= $maxBytes) {
                return $label;
            }

            return self::truncate($label, $maxBytes) ?: 'Employee';
        }

        [$label, $number] = $parts;
        $label = $asciiOnly ? self::toAscii($label) : $label;

        $suffix = " ({$number})";
        $budget = $maxBytes - strlen($suffix);

        if ($label === '' || $budget <= 0) {
            return self::truncate('('.$number.')', $maxBytes) ?: $number;
        }

        if (strlen($label) <= $budget) {
            return $label.$suffix;
        }

        $trimmed = self::truncate($label, $budget);

        return $trimmed === '' ? self::truncate('('.$number.')', $maxBytes) : $trimmed.$suffix;
    }

    /**
     * Split "Abdul Karim (233)" into its label and employee number.
     *
     * The two legacy shapes are still accepted so a roster row written before
     * this change normalises to the current format instead of being sent as-is.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function split(string $name): ?array
    {
        $patterns = [
            // Current format: "Abdul Karim (233)".
            '/^(.+?)\s*\(\s*(\d+)\s*\)$/u',
            // Legacy with emp code: "Abu Hanif (#94 · emp-193)" → 193. The
            // separator is required so "#94" cannot be split into "#9" + "4".
            '/^(.+?)\s*\(\s*#\d+\s*[-·•\/]\s*(?:emp-)?(\d+)\s*\)$/u',
            // Legacy without emp code: "Abu Hanif (#94)" → 94.
            '/^(.+?)\s*\(\s*#(\d+)\s*\)$/u',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $name, $m) !== 1) {
                continue;
            }

            $number = ltrim($m[2], '0');

            if ($number === '') {
                continue;
            }

            return [trim($m[1]), $number];
        }

        return null;
    }

    private static function toAscii(string $value): string
    {
        if ($value === '') {
            return '';
        }

        // A transliteration pass keeps "José" as "Jose" rather than "Jos-".
        if (function_exists('iconv')) {
            $transliterated = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
            if (is_string($transliterated) && $transliterated !== '') {
                $value = $transliterated;
            }
        }

        $stripped = preg_replace('/[^\x20-\x7E]/u', '-', $value);
        if ($stripped === null) {
            // Invalid UTF-8: fall back to a byte-wise pass so the result is
            // still printable ASCII rather than a mangled buffer.
            $stripped = preg_replace('/[^\x20-\x7E]/', '-', $value) ?? '';
        }

        $stripped = preg_replace('/-{2,}/', '-', $stripped) ?? $stripped;
        $stripped = preg_replace("/\s*'\s*/", "'", $stripped) ?? $stripped;

        return trim(preg_replace('/\s+/', ' ', $stripped) ?? $stripped);
    }

    /** Byte-safe truncation that never splits a multibyte character. */
    private static function truncate(string $value, int $maxBytes): string
    {
        if ($maxBytes <= 0) {
            return '';
        }

        if (strlen($value) <= $maxBytes) {
            return trim($value);
        }

        return trim(mb_strcut($value, 0, $maxBytes, 'UTF-8'));
    }
}
