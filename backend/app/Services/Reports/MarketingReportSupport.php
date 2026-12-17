<?php

namespace App\Services\Reports;

use Illuminate\Support\Carbon;

class MarketingReportSupport
{
    /**
     * @return array{0: string, 1: string}
     */
    public static function dateRange(array $filters, int $defaultDaysBack = 13): array
    {
        $from = self::parseDate($filters['date_from'] ?? null)
            ?? Carbon::now()->subDays($defaultDaysBack)->toDateString();
        $to = self::parseDate($filters['date_to'] ?? null)
            ?? Carbon::now()->toDateString();

        return [$from, $to];
    }

    public static function parseDate(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array{lat: float, lng: float}|null
     */
    public static function usableCoord(mixed $lat, mixed $lng): ?array
    {
        if ($lat === null || $lng === null || $lat === '' || $lng === '') {
            return null;
        }

        $latF = (float) $lat;
        $lngF = (float) $lng;
        if (! is_finite($latF) || ! is_finite($lngF)) {
            return null;
        }
        if ($latF == 0.0 && $lngF == 0.0) {
            return null;
        }
        if (abs($latF) > 90 || abs($lngF) > 180) {
            return null;
        }

        return ['lat' => $latF, 'lng' => $lngF];
    }

    /**
     * @param  array{lat: float, lng: float}|null  $point
     * @return array{lat: float, lng: float, label: string, captured_at: string, accuracy_m: float|null}|null
     */
    public static function mapPoint(?array $point, string $label, string $capturedAt): ?array
    {
        if ($point === null) {
            return null;
        }

        return [
            'lat' => $point['lat'],
            'lng' => $point['lng'],
            'label' => $label,
            'captured_at' => $capturedAt,
            'accuracy_m' => null,
        ];
    }

    public static function formatCoord(?float $lat, ?float $lng): string
    {
        $point = self::usableCoord($lat, $lng);
        if ($point === null) {
            return '—';
        }

        return number_format($point['lat'], 5).', '.number_format($point['lng'], 5);
    }

    /**
     * A record's photos as url/caption pairs for the report tables.
     *
     * The marketing report pages render a thumbnail (and a lightbox for the
     * rest) on every row, so their queries eager-load `attachments` and map
     * them through here. Only entries the browser can load as images are kept;
     * a record with no uploads yields an empty list and the cell falls back to
     * the paperclip.
     *
     * @param  iterable<int, mixed>|null  $attachments
     * @return list<array{url: string, caption: string|null}>
     */
    public static function photos(?iterable $attachments): array
    {
        $photos = [];

        foreach ($attachments ?? [] as $attachment) {
            $url = trim((string) ($attachment->url ?? ''));
            if ($url === '') {
                continue;
            }

            $mime = (string) ($attachment->mime_type ?? '');
            if ($mime !== '' && ! str_starts_with($mime, 'image/')) {
                continue;
            }

            $caption = trim((string) ($attachment->caption ?? ''));

            $photos[] = [
                'url' => $url,
                'caption' => $caption !== '' ? $caption : null,
            ];
        }

        return $photos;
    }
}
