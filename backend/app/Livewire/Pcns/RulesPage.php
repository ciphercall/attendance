<?php

namespace App\Livewire\Pcns;

use App\Pcns\Access;
use App\Pcns\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Notification rule editor (`/notifications/rules`), guarded by
 * `notification.manage` (super admin or an explicit role grant — the
 * `is_admin` flag alone is not enough). Reads and writes through
 * `App\Pcns\Controller` so validation, optimistic `version` checks and the
 * audit row are identical to the JSON API.
 */
class RulesPage extends Component
{
    /** @var array<int, array<string, mixed>> */
    public array $ruleRows = [];

    /** @var array<int, array<string, mixed>> */
    public array $events = [];

    /** @var array<int, array<string, mixed>> */
    public array $roles = [];

    /** @var array<int, array<string, mixed>> */
    public array $users = [];

    /** @var array<int, array<string, mixed>> */
    public array $sectors = [];

    /** @var array<int, array<string, mixed>> */
    public array $audit = [];

    /** @var array<int, array<string, mixed>> */
    public array $outbox = [];

    /** @var array<string, mixed> */
    public array $form = [];

    public bool $paused = false;

    public bool $manage = false;

    public string $previewRecordId = '';

    /** @var array<string, mixed>|null */
    public ?array $preview = null;

    public bool $dirty = false;

    public string $message = '';

    public string $error = '';

    public function mount(): void
    {
        $this->manage = Access::allows(auth()->user(), 'notification.manage');
        abort_unless($this->manage, 403);

        $this->load();
        $this->selectFirst();
    }

    public function refreshRules(): void
    {
        $this->load();
    }

    public function selectRule(int $id): void
    {
        foreach ($this->ruleRows as $row) {
            if ((int) ($row['id'] ?? 0) === $id) {
                $this->fillForm($row);

                return;
            }
        }
    }

    public function newRule(): void
    {
        $this->fillForm($this->blankRule($this->events[0]['event_key'] ?? ''));
        $this->message = '';
        $this->error = '';
    }

    /**
     * Switching the event resets everything event-specific: placeholders,
     * condition fields and recipient kinds all differ per event.
     */
    public function updatedFormEventKey(): void
    {
        $keepId = $this->form['id'] ?? null;
        $keepVersion = $this->form['version'] ?? null;
        $companyId = $this->form['company_id'] ?? null;
        $sectorId = $this->form['sector_id'] ?? null;

        $this->form = $this->blankRule((string) ($this->form['event_key'] ?? ''));
        $this->form['id'] = $keepId;
        $this->form['version'] = $keepVersion;
        $this->form['company_id'] = $companyId;
        $this->form['sector_id'] = $sectorId;
        $this->dirty = true;
        $this->preview = null;
        $this->message = '';
        $this->error = '';
    }

    public function addRecipient(): void
    {
        $kinds = $this->currentDef()['recipient_kinds'] ?? ['approver'];
        $this->form['recipients'][] = ['kind' => (string) ($kinds[0] ?? 'approver'), 'ref' => null];
        $this->dirty = true;
    }

    public function removeRecipient(int $index): void
    {
        $recipients = $this->form['recipients'] ?? [];
        if (count($recipients) <= 1) {
            return;
        }
        unset($recipients[$index]);
        $this->form['recipients'] = array_values($recipients);
        $this->dirty = true;
    }

    public function save(): void
    {
        $this->message = '';
        $this->error = '';

        $id = isset($this->form['id']) && $this->form['id'] ? (int) $this->form['id'] : null;
        $nullableInt = static function ($value): ?int {
            if ($value === null || $value === '' || ! is_numeric($value)) {
                return null;
            }

            return (int) $value;
        };
        $payload = [
            'event_key' => $this->form['event_key'] ?? '',
            'company_id' => $nullableInt($this->form['company_id'] ?? null),
            'sector_id' => $nullableInt($this->form['sector_id'] ?? null),
            'priority' => $this->form['priority'] ?? 'high',
            'enabled' => (bool) ($this->form['enabled'] ?? false),
            'cooldown' => (int) ($this->form['cooldown'] ?? 0),
            'reminder_minutes' => (int) ($this->form['reminder_minutes'] ?? 0),
            'escalate_minutes' => (int) ($this->form['escalate_minutes'] ?? 0),
            'conditions' => $this->form['conditions'] ?? [],
            'recipients' => array_values($this->form['recipients'] ?? []),
            'messages' => [
                'bn' => [
                    'title' => (string) ($this->form['messages']['bn']['title'] ?? ''),
                    'body' => (string) ($this->form['messages']['bn']['body'] ?? ''),
                ],
                'en' => [
                    'title' => (string) ($this->form['messages']['en']['title'] ?? ''),
                    'body' => (string) ($this->form['messages']['en']['body'] ?? ''),
                ],
            ],
        ];
        if ($id && isset($this->form['version'])) {
            $payload['version'] = (int) $this->form['version'];
        }
        foreach ($payload['recipients'] as $index => $target) {
            $payload['recipients'][$index]['ref'] = isset($target['ref']) && $target['ref'] !== '' && $target['ref'] !== null
                ? (int) $target['ref']
                : null;
        }

        try {
            $saved = app(Controller::class)->save($this->pcnsRequest($id ? 'PATCH' : 'POST', $payload), $id);
            $this->load();
            $this->fillForm($this->plain($saved));
            $this->message = 'Saved version '.($this->form['version'] ?? '?').'.';
            $this->dispatch('toast', type: 'success', message: 'Notification rule saved.');
        } catch (ValidationException $e) {
            $this->error = (string) collect($e->errors())->flatten()->first();
            $this->dispatch('toast', type: 'danger', message: $this->error ?: 'The rule could not be saved.');
        } catch (HttpExceptionInterface $e) {
            $this->error = match ($e->getStatusCode()) {
                403 => 'You do not have permission to change this rule.',
                409 => 'This rule was changed by someone else. Reopen it and try again.',
                422 => 'The rule was rejected by the server. Check the placeholders and recipient targets.',
                default => 'The rule could not be saved.',
            };
            $this->dispatch('toast', type: 'danger', message: $this->error);
        } catch (\Throwable) {
            $this->error = 'The rule could not be saved.';
            $this->dispatch('toast', type: 'danger', message: $this->error);
        }
    }

    public function previewRule(): void
    {
        $this->preview = null;
        $this->error = '';
        $id = isset($this->form['id']) && $this->form['id'] ? (int) $this->form['id'] : null;
        if (! $id) {
            $this->error = 'Save the rule before previewing it.';

            return;
        }
        try {
            $this->preview = $this->plain(app(Controller::class)->preview(
                $this->pcnsRequest('POST', ['record_id' => (int) $this->previewRecordId]),
                $id,
            ));
        } catch (ValidationException $e) {
            $this->error = (string) collect($e->errors())->flatten()->first();
        } catch (HttpExceptionInterface $e) {
            $this->error = match ($e->getStatusCode()) {
                403 => 'You do not have access to that record.',
                404 => 'No record exists with that ID for this event.',
                default => 'The preview could not be built.',
            };
        } catch (\Throwable) {
            $this->error = 'The preview could not be built.';
        }
    }

    public function render()
    {
        return view('livewire.pcns.rules-page', [
            'def' => $this->currentDef(),
            'lang' => str_starts_with(strtolower((string) app()->getLocale()), 'bn') ? 'bn' : 'en',
        ])->layout('layouts.app');
    }

    /* ------------------------------------------------------------------ */

    private function load(): void
    {
        try {
            $data = app(Controller::class)->rules();
        } catch (HttpExceptionInterface) {
            $this->error = 'You do not have permission to manage notification rules.';

            return;
        } catch (\Throwable) {
            $this->error = 'Notification service unavailable.';

            return;
        }

        $this->ruleRows = array_values(array_map(fn ($row) => $this->normalizeRule($this->plain($row)), (array) $this->plain($data['rules'] ?? [])));
        $this->events = array_values((array) $this->plain($data['events'] ?? []));
        $this->roles = array_values(array_map(fn ($row) => $this->plain($row), (array) $this->plain($data['roles'] ?? [])));
        $this->users = array_values(array_map(fn ($row) => $this->plain($row), (array) $this->plain($data['users'] ?? [])));
        $this->sectors = array_values(array_map(fn ($row) => $this->plain($row), (array) $this->plain($data['sectors'] ?? [])));
        $this->audit = array_values(array_map(fn ($row) => $this->plain($row), (array) $this->plain($data['audit'] ?? [])));
        $this->outbox = array_values(array_map(fn ($row) => $this->plain($row), (array) $this->plain($data['outbox'] ?? [])));
        $this->paused = (bool) ($data['paused'] ?? false);
        $this->error = '';
    }

    private function selectFirst(): void
    {
        if ($this->ruleRows !== []) {
            $this->fillForm($this->ruleRows[0]);

            return;
        }
        $this->fillForm($this->blankRule($this->events[0]['event_key'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $rule
     * @return array<string, mixed>
     */
    private function normalizeRule(array $rule): array
    {
        $rule['id'] = (int) ($rule['id'] ?? 0);
        $rule['version'] = (int) ($rule['version'] ?? 1);
        $rule['enabled'] = (bool) ($rule['enabled'] ?? false);
        $rule['company_id'] = $rule['company_id'] ?? null;
        $rule['sector_id'] = $rule['sector_id'] ?? null;
        $conditions = $rule['conditions'] ?? [];
        if (is_object($conditions)) {
            $conditions = (array) $conditions;
        }
        $rule['conditions'] = is_array($conditions) ? $conditions : [];
        $recipients = [];
        foreach ((array) ($rule['recipients'] ?? []) as $recipient) {
            $recipient = (array) $recipient;
            $recipients[] = [
                'kind' => (string) ($recipient['kind'] ?? 'approver'),
                'ref' => isset($recipient['ref']) ? (int) $recipient['ref'] : null,
            ];
        }
        $rule['recipients'] = $recipients !== [] ? $recipients : [['kind' => 'approver', 'ref' => null]];

        $messages = [];
        foreach (['bn', 'en'] as $locale) {
            $entry = (array) ($rule['messages'][$locale] ?? []);
            $messages[$locale] = [
                'title' => (string) ($entry['title'] ?? ''),
                'body' => (string) ($entry['body'] ?? ''),
            ];
        }
        $rule['messages'] = $messages;

        $def = $this->defFor((string) ($rule['event_key'] ?? ''));
        $rule['condition_fields'] = $def['condition_fields'] ?? [];
        $rule['placeholders'] = $def['placeholders'] ?? [];
        $rule['recipient_kinds'] = $def['recipient_kinds'] ?? ['approver'];
        $rule['reminder_allowed'] = (bool) ($def['reminder_allowed'] ?? false);
        $rule['label'] = (string) ($def['label'] ?? $rule['event_key'] ?? '');

        return $rule;
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private function fillForm(array $rule): void
    {
        $normalized = $this->normalizeRule($rule);
        $this->form = [
            'id' => $normalized['id'] ?: null,
            'version' => $normalized['id'] ? $normalized['version'] : null,
            'event_key' => (string) ($normalized['event_key'] ?? ''),
            'company_id' => $normalized['company_id'],
            'sector_id' => $normalized['sector_id'],
            'priority' => (string) ($normalized['priority'] ?? 'high'),
            'enabled' => (bool) $normalized['enabled'],
            'cooldown' => (int) ($normalized['cooldown'] ?? 0),
            'reminder_minutes' => (int) ($normalized['reminder_minutes'] ?? 0),
            'escalate_minutes' => (int) ($normalized['escalate_minutes'] ?? 0),
            'conditions' => $normalized['conditions'],
            'recipients' => $normalized['recipients'],
            'messages' => $normalized['messages'],
        ];
        $this->dirty = false;
        $this->preview = null;
        $this->error = '';
    }

    /**
     * @return array<string, mixed>
     */
    private function blankRule(string $eventKey): array
    {
        $def = $this->defFor($eventKey);
        $conditions = [];
        foreach (($def['condition_fields'] ?? []) as $key => $meta) {
            $conditions[$key] = 0;
        }

        return [
            'id' => null,
            'version' => null,
            'event_key' => $eventKey,
            'company_id' => (int) config('pcns.company_ref', '1'),
            'sector_id' => null,
            'priority' => (string) ($def['default_priority'] ?? 'high'),
            'enabled' => false,
            'cooldown' => 0,
            'reminder_minutes' => 0,
            'escalate_minutes' => 0,
            'conditions' => $conditions,
            'recipients' => [['kind' => (string) (($def['recipient_kinds'] ?? ['approver'])[0] ?? 'approver'), 'ref' => null]],
            'messages' => [
                'bn' => ['title' => '', 'body' => ''],
                'en' => ['title' => '', 'body' => ''],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function defFor(string $eventKey): array
    {
        foreach ($this->events as $event) {
            if ((string) ($event['event_key'] ?? '') === $eventKey) {
                return $event;
            }
        }

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private function currentDef(): array
    {
        return $this->defFor((string) ($this->form['event_key'] ?? ''));
    }

    /**
     * Flatten anything the controller returned (Eloquent models, query-builder
     * Collections, stdClass rows) into plain arrays so it can live in a public
     * Livewire property and survive dehydration.
     */
    private function plain(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value)) {
            return array_map(fn ($item) => $this->plain($item), $value);
        }
        if (is_object($value)) {
            return json_decode(json_encode($value) ?: 'null', true);
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function pcnsRequest(string $method, array $payload): Request
    {
        return Request::create('/pcns/rules', $method, $payload, [], [], ['HTTP_ACCEPT' => 'application/json']);
    }

    public function displayTime(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            return '';
        }
        try {
            return Carbon::parse($value)->format('Y-m-d H:i');
        } catch (\Throwable) {
            return (string) $value;
        }
    }
}
