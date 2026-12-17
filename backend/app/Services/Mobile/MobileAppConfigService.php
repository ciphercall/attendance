<?php

namespace App\Services\Mobile;

use App\Models\MobileAppEndpointConfig;
use Illuminate\Support\Collection;

class MobileAppConfigService
{
    /**
     * @return array<string, mixed>
     */
    public function buildPublicConfig(): array
    {
        $rows = MobileAppEndpointConfig::query()
            ->where('category', '!=', 'web')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty()) {
            return $this->emptyConfig();
        }

        $bases = $this->resolveBases($rows);
        $features = $this->resolveFeatures($rows);
        $endpoints = $this->resolveEndpoints($rows, $bases);

        $latest = $rows->max('updated_at');

        return [
            'version' => $this->configVersion($rows),
            'updated_at' => $latest?->toIso8601String(),
            'bases' => $bases,
            'endpoints' => $endpoints,
            'features' => $features,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function resolveBases(Collection $rows): array
    {
        $bases = [];

        foreach ($rows->where('category', 'base') as $row) {
            if (! $row->enabled) {
                continue;
            }

            $key = match ($row->key) {
                'base.hrm' => 'hrm',
                'base.zkteco' => 'zkteco',
                default => str_replace('base.', '', $row->key),
            };

            $bases[$key] = rtrim((string) $row->path_or_value, '/');
        }

        return $bases;
    }

    /**
     * @return array<string, bool|int|array<string, mixed>>
     */
    private function resolveFeatures(Collection $rows): array
    {
        $features = [];

        foreach ($rows->where('category', 'feature') as $row) {
            $featureKey = str_replace('feature.', '', $row->key);
            $features[$featureKey] = $row->enabled;

            if (is_array($row->meta)) {
                foreach ($row->meta as $metaKey => $metaValue) {
                    $features[$metaKey] = $metaValue;
                }
            }
        }

        return $features;
    }

    /**
     * @param  array<string, string>  $bases
     * @return array<string, array<string, mixed>>
     */
    private function resolveEndpoints(Collection $rows, array $bases): array
    {
        $endpoints = [];

        foreach ($rows->where('category', 'endpoint') as $row) {
            if (! $row->enabled) {
                continue;
            }

            $base = $bases[$row->backend] ?? '';
            $path = (string) $row->path_or_value;
            $url = $this->buildUrl($base, $path);

            $entry = [
                'method' => $row->method,
                'url' => $url,
                'backend' => $row->backend,
            ];

            if (is_array($row->meta) && $row->meta !== []) {
                $entry['meta'] = $row->meta;
            }

            $endpoints[$row->key] = $entry;
        }

        return $endpoints;
    }

    private function buildUrl(string $base, string $path): string
    {
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return rtrim($base, '/').'/'.ltrim($path, '/');
    }

    private function configVersion(Collection $rows): int
    {
        return (int) $rows->max('updated_at')?->timestamp ?: 1;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyConfig(): array
    {
        return [
            'version' => 0,
            'updated_at' => null,
            'bases' => [],
            'endpoints' => [],
            'features' => [],
        ];
    }
}
