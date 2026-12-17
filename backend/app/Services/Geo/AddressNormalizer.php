<?php

namespace App\Services\Geo;

class AddressNormalizer
{
    /**
     * Leading Google Plus Code (Open Location Code alphabet), ported from the
     * HRM attendance SPA so a raw code like "Q734+4J4, Rangpur" is not shown
     * as if it were a street address.
     */
    private const PLUS_CODE = '/^[2-9CFGHJMPQRVWX]{2,}\+[2-9CFGHJMPQRVWX]{2,}[,\s]*/u';

    private const PLUS_CODE_ANYWHERE = '/\b[2-9CFGHJMPQRVWX]{2,}\+[2-9CFGHJMPQRVWX]{2,}\b[,\s]*/u';

    /**
     * Values Android's Geocoder (and sparse rural reverse geocoding) returns
     * when there is no real address.
     */
    private const JUNK = [
        'location address',
        'unnamed road',
        'unnamed',
        'no address',
        'address not found',
        'unknown',
        'unknown road',
        'null',
        'undefined',
        'n/a',
        'na',
        'none',
        '-',
        '—',
        '–',
        '...',
        '…',
    ];

    public function clean(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $value = preg_replace('/\s+/u', ' ', $raw) ?? $raw;
        $value = preg_replace(self::PLUS_CODE_ANYWHERE, '', $value) ?? $value;
        $value = trim($value);
        $value = trim($value, " \t\n\r\0\x0B,-–—·|;:");

        if ($value === '') {
            return null;
        }

        $normalized = mb_strtolower(preg_replace('/\s+/u', ' ', $value) ?? $value);

        if (in_array($normalized, self::JUNK, true)) {
            return null;
        }

        if ($this->isCoordinateString($value) || $this->isPostalOnly($value)) {
            return null;
        }

        // A value with no letters at all (postcode fragments, punctuation,
        // house numbers) is not a usable human-readable address.
        if (! preg_match('/\p{L}/u', $value)) {
            return null;
        }

        return $value;
    }

    /**
     * @param  array<int, array{formatted_address?: string, address_components?: array}>|null  $results
     */
    public function fromGeocoderResults(?array $results): ?string
    {
        $results = array_values(array_filter($results ?? [], 'is_array'));

        if ($results === []) {
            return null;
        }

        $streetLed = null;

        foreach ($results as $result) {
            $formatted = trim((string) ($result['formatted_address'] ?? ''));

            if ($formatted !== '' && ! preg_match(self::PLUS_CODE, $formatted)) {
                $streetLed = $formatted;
                break;
            }
        }

        $raw = $streetLed
            ?? (string) ($results[0]['formatted_address'] ?? '');

        return $this->clean($raw);
    }

    /**
     * Display ladder: geocoded street address -> cleaned stored address ->
     * rebuilt address components -> coordinates.
     *
     * @param  array<int, array{formatted_address?: string, address_components?: array}>|null  $geocoderResults
     */
    public function display(?string $stored, ?array $geocoderResults = null, mixed $lat = null, mixed $lng = null): ?string
    {
        return $this->fromGeocoderResults($geocoderResults)
            ?? $this->clean($stored)
            ?? $this->fromComponents($geocoderResults)
            ?? $this->formatCoords($lat, $lng);
    }

    /**
     * @param  array<int, array{address_components?: array}>|null  $results
     */
    public function fromComponents(?array $results): ?string
    {
        $components = $results[0]['address_components'] ?? [];

        if (! is_array($components) || $components === []) {
            return null;
        }

        $pick = static function (string ...$types) use ($components): ?string {
            foreach ($types as $type) {
                foreach ($components as $component) {
                    if (in_array($type, $component['types'] ?? [], true) && filled($component['long_name'] ?? null)) {
                        return trim((string) $component['long_name']);
                    }
                }
            }

            return null;
        };

        $streetLine = trim(implode(' ', array_filter([
            $pick('street_number'),
            $pick('route'),
        ])));

        $parts = array_filter([
            $pick('premise') ?? ($streetLine !== '' ? $streetLine : null),
            $pick('sublocality_level_1', 'sublocality', 'neighborhood'),
            $pick('locality', 'administrative_area_level_2'),
            $pick('administrative_area_level_1'),
            $pick('country'),
        ], static fn ($part) => filled($part));

        // Remove neighbouring duplicates such as "Rangpur, Rangpur Division".
        $unique = [];
        foreach ($parts as $part) {
            if (! in_array(mb_strtolower($part), array_map('mb_strtolower', $unique), true)) {
                $unique[] = $part;
            }
        }

        return $unique === [] ? null : trim(implode(', ', $unique), " ,");
    }

    public function isJunk(?string $value): bool
    {
        return $this->clean($value) === null;
    }

    public function formatCoords(mixed $lat, mixed $lng): ?string
    {
        if (! is_numeric($lat) || ! is_numeric($lng)) {
            return null;
        }

        $latitude = (float) $lat;
        $longitude = (float) $lng;

        if (abs($latitude) > 90 || abs($longitude) > 180) {
            return null;
        }

        if ($latitude === 0.0 && $longitude === 0.0) {
            return null;
        }

        $format = static function (float $value): string {
            $formatted = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');

            return $formatted === '' ? '0' : $formatted;
        };

        return $format($latitude).', '.$format($longitude);
    }

    private function isCoordinateString(string $value): bool
    {
        if (preg_match('/^-?\d{1,3}(\.\d+)?\s*[,;]\s*-?\d{1,3}(\.\d+)?$/', $value) === 1) {
            return true;
        }

        return preg_match('/^-?\d{1,3}°\s*\d{1,2}[\'′]\s*[\d.]+["″]?\s*[NSEW]?/iu', $value) === 1;
    }

    private function isPostalOnly(string $value): bool
    {
        return preg_match('/^[A-Z]{0,2}-?\d{3,6}$/i', $value) === 1;
    }
}
