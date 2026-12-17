<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\SmsConfig;
use Livewire\Component;
use Livewire\WithPagination;

class SmsSettingsPage extends Component
{
    use InteractsWithAccessControl;
    use WithPagination;

    public string $provider = '';

    public string $api_key = '';

    public string $sender = '';

    /** Row waiting for a delete confirmation. */
    public ?int $deletingId = null;

    public function save(): void
    {
        $this->authorizePermission('settings.sms.manage');

        $validated = $this->validate([
            'provider' => ['required', 'string', 'max:255'],
            'api_key' => ['nullable', 'string'],
            'sender' => ['nullable', 'string', 'max:255'],
        ]);

        SmsConfig::query()->create($validated + ['is_active' => true]);
        $this->reset(['provider', 'api_key', 'sender']);

        $this->dispatch('toast', type: 'success', message: 'SMS provider added.');
    }

    public function toggle(int $id): void
    {
        $this->authorizePermission('settings.sms.manage');
        $row = SmsConfig::query()->findOrFail($id);
        $row->update(['is_active' => ! $row->is_active]);

        $this->dispatch(
            'toast',
            type: 'success',
            message: $row->is_active ? 'SMS provider activated.' : 'SMS provider deactivated.',
        );
    }

    public function confirmDelete(int $id): void
    {
        $this->deletingId = $id;
    }

    public function cancelDelete(): void
    {
        $this->deletingId = null;
    }

    public function deleteConfirmed(): void
    {
        if ($this->deletingId !== null) {
            $this->remove((int) $this->deletingId);
        }

        $this->deletingId = null;
    }

    public function remove(int $id): void
    {
        $this->authorizePermission('settings.sms.manage');
        SmsConfig::query()->whereKey($id)->delete();

        $this->dispatch('toast', type: 'success', message: 'SMS provider deleted.');
    }

    public function render()
    {
        $rows = SmsConfig::query()->latest()->paginate(20);

        return view('livewire.settings.sms-settings-page', [
            'rows' => $rows,
            'stats' => [
                'total' => SmsConfig::query()->count(),
                'active' => SmsConfig::query()->where('is_active', true)->count(),
            ],
            // Keys are never printed in full: the table shows a fixed-length mask
            // plus the last four characters of the stored key.
            'keyHints' => $rows->getCollection()
                ->mapWithKeys(fn (SmsConfig $row) => [
                    $row->id => $row->api_key ? substr((string) $row->api_key, -4) : null,
                ])
                ->all(),
            'deletingProvider' => $this->deletingId === null
                ? null
                : SmsConfig::query()->find($this->deletingId),
            'canManage' => $this->canPermission('settings.sms.manage'),
        ])->layout('layouts.app');
    }
}
