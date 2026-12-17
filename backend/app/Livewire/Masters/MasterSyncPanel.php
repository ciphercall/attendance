<?php

namespace App\Livewire\Masters;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\ErpDepartment;
use App\Models\ErpDesignation;
use App\Models\ErpEmployee;
use App\Models\ErpSector;
use App\Services\Erp\ErpMasterDataSyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Component;
use Throwable;

/**
 * The "Sync now" control embedded at the top of the Master Data pages.
 *
 * Covers the ERP master only. The marketing org master (zones / companies /
 * sectors) was retired: the officer now picks a company and the sector and
 * market cascade from it, so there is no longer a zone-to-sector map to keep
 * mirrored from another application.
 */
class MasterSyncPanel extends Component
{
    use InteractsWithAccessControl;

    /** Armed but not yet run, so a stray click cannot kick off a sync. */
    public bool $showConfirm = false;

    public bool $running = false;

    /** @var array<string, mixed>|null */
    public ?array $lastResult = null;

    public ?string $lastRunAt = null;

    public ?string $lastError = null;

    public function mount(): void
    {
        // Read-only masters users may open every master page; the sync button
        // itself is hidden by canSync(), and every mutating action re-checks
        // `masters.sync` in case it was revoked while the page was open.
        $this->authorizePermission('masters.view');
    }

    public function toggleConfirm(): void
    {
        $this->authorizePermission('masters.sync');
        $this->showConfirm = ! $this->showConfirm;
        $this->lastError = null;
    }

    public function cancel(): void
    {
        $this->showConfirm = false;
    }

    public function syncNow(): void
    {
        $this->authorizePermission('masters.sync');

        if ($this->running) {
            return;
        }

        $this->running = true;
        $this->lastError = null;

        try {
            $result = app(ErpMasterDataSyncService::class)->sync();

            $this->lastResult = $result;
            $this->lastRunAt = now()->toDateTimeString();
            $this->showConfirm = false;

            session()->flash('status', $this->erpSummary($result));

            // The toast stack lives outside this component, so the flash above
            // only reaches it on the next full page load. The event is what the
            // operator sees the moment the sync finishes.
            $this->dispatch('toast', type: 'success', message: $this->erpSummary($result));
        } catch (Throwable $exception) {
            // The detail goes to the log; the UI gets the headline, because a raw
            // exception message is noise for an admin and can carry an upstream URL.
            Log::error('Manual ERP master sync failed', ['message' => $exception->getMessage()]);

            $this->lastError = 'Sync failed. The application log has the details.';
            $this->showConfirm = false;

            session()->flash('error', 'ERP master sync failed.');

            $this->dispatch('toast', type: 'danger', message: 'ERP master sync failed. The application log has the details.');
        } finally {
            $this->running = false;
        }
    }

    /**
     * Live row counts, read fresh on every render so the panel reflects the
     * real state rather than a value cached when it mounted.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        return [
            'sectors' => ErpSector::query()->count(),
            'departments' => ErpDepartment::query()->count(),
            'designations' => ErpDesignation::query()->count(),
            'employees' => ErpEmployee::query()->count(),
        ];
    }

    /**
     * Newest `synced_at` on the ERP master, or null when nothing has ever synced.
     */
    public function lastSyncedAt(): ?string
    {
        $stamp = DB::table('erp_sectors')->max('synced_at');

        return $stamp ? (string) $stamp : null;
    }

    public function canSync(): bool
    {
        return $this->canPermission('masters.sync');
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function erpSummary(array $result): string
    {
        return sprintf(
            'ERP master synced: %d sectors, %d departments, %d designations, %d employees.',
            (int) ($result['sectors'] ?? 0),
            (int) ($result['departments'] ?? 0),
            (int) ($result['designations'] ?? 0),
            (int) ($result['employees'] ?? 0),
        );
    }

    public function render()
    {
        return view('livewire.masters.master-sync-panel');
    }
}
