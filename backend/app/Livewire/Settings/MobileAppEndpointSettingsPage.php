<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\MobileAppEndpointConfig;
use App\Services\Mobile\MobileAppConfigService;
use Illuminate\Support\Facades\Http;
use Livewire\Component;

class MobileAppEndpointSettingsPage extends Component
{
    use InteractsWithAccessControl;

    public string $hrmBaseUrl = '';

    public string $zktecoBaseUrl = '';

    public bool $salesEnabled = false;

    public bool $paymentEnabled = false;

    public bool $geoTrackingEnabled = true;

    public int $geoIntervalMinutes = 5;

    /** @var array<int, array<string, mixed>> */
    public array $endpointRows = [];

    /** Config preview modal. */
    public bool $showConfigPreview = false;

    public ?string $configPreview = null;

    /** Inline result badges for the two "test connection" buttons. */
    public ?string $hrmTestState = null;

    public ?string $hrmTestMessage = null;

    public ?string $zktecoTestState = null;

    public ?string $zktecoTestMessage = null;

    public function mount(): void
    {
        $this->loadFromDatabase();
    }

    public function loadFromDatabase(): void
    {
        $hrm = MobileAppEndpointConfig::query()->where('key', 'base.hrm')->first();
        $zkteco = MobileAppEndpointConfig::query()->where('key', 'base.zkteco')->first();
        $sales = MobileAppEndpointConfig::query()->where('key', 'feature.sales.enabled')->first();
        $payment = MobileAppEndpointConfig::query()->where('key', 'feature.payment.enabled')->first();
        $geo = MobileAppEndpointConfig::query()->where('key', 'feature.geo.tracking.enabled')->first();

        $this->hrmBaseUrl = (string) ($hrm?->path_or_value ?? '');
        $this->zktecoBaseUrl = (string) ($zkteco?->path_or_value ?? '');
        $this->salesEnabled = (bool) ($sales?->enabled ?? false);
        $this->paymentEnabled = (bool) ($payment?->enabled ?? false);
        $this->geoTrackingEnabled = (bool) ($geo?->enabled ?? true);
        $this->geoIntervalMinutes = (int) (($geo?->meta['interval_minutes'] ?? 5));

        $this->endpointRows = MobileAppEndpointConfig::query()
            ->where('category', 'endpoint')
            ->orderBy('sort_order')
            ->get()
            ->map(fn (MobileAppEndpointConfig $row) => [
                'id' => $row->id,
                'key' => $row->key,
                'label' => $row->label,
                'backend' => $row->backend,
                'method' => $row->method,
                'path_or_value' => $row->path_or_value,
                'enabled' => $row->enabled,
            ])
            ->values()
            ->all();
    }

    public function save(): void
    {
        $this->authorizePermission('settings.mobile_app.edit');

        $this->validate([
            'hrmBaseUrl' => ['required', 'url', 'max:500'],
            'zktecoBaseUrl' => ['required', 'url', 'max:500'],
            'geoIntervalMinutes' => ['required', 'integer', 'min:1', 'max:60'],
        ]);

        MobileAppEndpointConfig::query()->updateOrCreate(
            ['key' => 'base.hrm'],
            [
                'category' => 'base',
                'label' => 'HRM Base URL',
                'path_or_value' => rtrim($this->hrmBaseUrl, '/'),
                'enabled' => true,
                'sort_order' => 1,
            ],
        );

        MobileAppEndpointConfig::query()->updateOrCreate(
            ['key' => 'base.zkteco'],
            [
                'category' => 'base',
                'label' => 'ZKTeco Base URL',
                'path_or_value' => rtrim($this->zktecoBaseUrl, '/'),
                'enabled' => true,
                'sort_order' => 2,
            ],
        );

        MobileAppEndpointConfig::query()->updateOrCreate(
            ['key' => 'feature.sales.enabled'],
            [
                'category' => 'feature',
                'label' => 'Sales Module',
                'enabled' => $this->salesEnabled,
                'sort_order' => 10,
            ],
        );

        MobileAppEndpointConfig::query()->updateOrCreate(
            ['key' => 'feature.payment.enabled'],
            [
                'category' => 'feature',
                'label' => 'Payment Module',
                'enabled' => $this->paymentEnabled,
                'sort_order' => 11,
            ],
        );

        MobileAppEndpointConfig::query()->updateOrCreate(
            ['key' => 'feature.geo.tracking.enabled'],
            [
                'category' => 'feature',
                'label' => 'Geo Tracking',
                'enabled' => $this->geoTrackingEnabled,
                'sort_order' => 12,
                'meta' => ['interval_minutes' => $this->geoIntervalMinutes],
            ],
        );

        foreach ($this->endpointRows as $index => $row) {
            if (! isset($row['id'])) {
                continue;
            }

            $this->validate([
                "endpointRows.{$index}.path_or_value" => ['required', 'string', 'max:500'],
                "endpointRows.{$index}.method" => ['required', 'string', 'max:10'],
            ]);

            MobileAppEndpointConfig::query()
                ->whereKey($row['id'])
                ->update([
                    'path_or_value' => $row['path_or_value'],
                    'method' => $row['method'],
                    'enabled' => (bool) ($row['enabled'] ?? true),
                ]);
        }

        session()->flash('status', 'Mobile app API settings saved.');
        $this->resetTestResults();
        $this->loadFromDatabase();
        $this->dispatch('toast', type: 'success', message: 'Mobile app API settings saved.');
    }

    public function testHrmConnection(): void
    {
        $this->authorizePermission('settings.mobile_app.view');
        $result = $this->pingBase($this->hrmBaseUrl, 'HRM');

        $this->hrmTestState = $result['ok'] ? 'ok' : 'failed';
        $this->hrmTestMessage = $result['message'];
    }

    public function testZktecoConnection(): void
    {
        $this->authorizePermission('settings.mobile_app.view');
        $result = $this->pingBase($this->zktecoBaseUrl, 'ZKTeco');

        $this->zktecoTestState = $result['ok'] ? 'ok' : 'failed';
        $this->zktecoTestMessage = $result['message'];
    }

    public function previewConfig(): void
    {
        $this->authorizePermission('settings.mobile_app.view');
        $config = app(MobileAppConfigService::class)->buildPublicConfig();
        $this->configPreview = (string) json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $this->showConfigPreview = true;
        session()->flash('config_preview', $this->configPreview);
    }

    public function closeConfigPreview(): void
    {
        $this->showConfigPreview = false;
        $this->configPreview = null;
    }

    private function resetTestResults(): void
    {
        $this->hrmTestState = null;
        $this->hrmTestMessage = null;
        $this->zktecoTestState = null;
        $this->zktecoTestMessage = null;
    }

    /**
     * @return array{ok: bool, message: string}
     */
    private function pingBase(string $baseUrl, string $label): array
    {
        $url = rtrim($baseUrl, '/').'/api/v1/mobile/app-config';

        try {
            $response = Http::timeout(5)->get($url);
            if ($response->successful() || $response->status() === 304) {
                $message = "{$label} connection OK ({$url}).";
                session()->flash('status', $message);

                return ['ok' => true, 'message' => $message];
            }

            $message = "{$label} returned HTTP {$response->status()}.";
            session()->flash('error', $message);

            return ['ok' => false, 'message' => $message];
        } catch (\Throwable $e) {
            $message = "{$label} connection failed: ".$e->getMessage();
            session()->flash('error', $message);

            return ['ok' => false, 'message' => $message];
        }
    }

    public function render()
    {
        return view('livewire.settings.mobile-app-endpoint-settings-page', [
            'canEdit' => $this->canPermission('settings.mobile_app.edit'),
            'canView' => $this->canPermission('settings.mobile_app.view'),
        ])->layout('layouts.app');
    }
}
