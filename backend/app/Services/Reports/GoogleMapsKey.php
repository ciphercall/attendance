<?php

namespace App\Services\Reports;

use App\Models\MobileAppEndpointConfig;

class GoogleMapsKey
{
    public const DB_KEY = 'web.google.maps_key';

    public function get(): string
    {
        $fromEnv = trim((string) config('services.google.maps_key'));
        if ($fromEnv !== '') {
            return $fromEnv;
        }

        return trim((string) MobileAppEndpointConfig::query()
            ->where('key', self::DB_KEY)
            ->value('path_or_value'));
    }

    public function save(string $key): void
    {
        MobileAppEndpointConfig::query()->updateOrCreate(
            ['key' => self::DB_KEY],
            [
                'category' => 'web',
                'label' => 'Google Maps API key',
                'path_or_value' => trim($key),
                'enabled' => true,
                'sort_order' => 90,
            ],
        );
    }

    public function isConfigured(): bool
    {
        return $this->get() !== '';
    }

    /**
     * Map ID backing Advanced Markers. Read from the environment only: a Map ID
     * is a public identifier, not a secret worth storing next to the key.
     */
    public function mapId(): string
    {
        return trim((string) config('services.google.maps_map_id'));
    }
}
