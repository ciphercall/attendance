<?php

namespace App\Livewire\Pcns;

use App\Pcns\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Full notification inbox (`/notifications`). Every action goes through the
 * same `App\Pcns\Controller` the JSON endpoints use, so the hub proxy, the
 * authenticated identity and the permission checks cannot drift between the
 * two transports. Nothing here talks to the hub directly.
 */
class InboxPage extends Component
{
    public const PAGE_SIZE = 20;

    public const PRIORITIES = [
        'critical' => ['en' => 'Critical', 'bn' => 'জরুরি'],
        'high' => ['en' => 'High', 'bn' => 'উচ্চ'],
        'normal' => ['en' => 'Normal', 'bn' => 'সাধারণ'],
        'low' => ['en' => 'Low', 'bn' => 'কম'],
    ];

    /** all | unread */
    public string $filter = 'all';

    /** '', low, normal, high, critical */
    public string $priority = '';

    public string $cursor = '';

    /** @var array<int, string> cursor stack, so Previous is one click */
    public array $cursorStack = [];

    /** @var array<int, array<string, mixed>> */
    public array $items = [];

    public int $unread = 0;

    public ?string $nextCursor = null;

    public string $error = '';

    public bool $enabled = false;

    public bool $sandbox = false;

    public bool $manage = false;

    public bool $loaded = false;

    public function mount(): void
    {
        try {
            $context = app(Controller::class)->context();
            $this->enabled = (bool) ($context['enabled'] ?? false);
            $this->sandbox = (bool) ($context['sandbox'] ?? false);
            $this->manage = (bool) ($context['manage'] ?? false);
        } catch (HttpExceptionInterface) {
            $this->error = 'You do not have access to notifications.';

            return;
        } catch (\Throwable) {
            $this->error = 'Notification service unavailable.';

            return;
        }

        if ($this->enabled) {
            $this->load();
        }
    }

    public function updatedFilter(): void
    {
        $this->resetPaging();
        $this->load();
    }

    public function updatedPriority(): void
    {
        $this->resetPaging();
        $this->load();
    }

    public function refreshInbox(): void
    {
        $this->load();
    }

    public function nextPage(): void
    {
        if (! $this->nextCursor) {
            return;
        }
        $this->cursorStack[] = $this->cursor;
        $this->cursor = $this->nextCursor;
        $this->load();
    }

    public function previousPage(): void
    {
        if ($this->cursorStack === []) {
            return;
        }
        $this->cursor = (string) array_pop($this->cursorStack);
        $this->load();
    }

    public function markRead(int $id): void
    {
        if ($id <= 0 || ! $this->enabled) {
            return;
        }
        try {
            $this->controller()->inbox($this->pcnsRequest('PATCH'), $id.'/read');
        } catch (\Throwable) {
            $this->toast('danger', 'Could not update the notification. Please try again.');
        }
        $this->load();
    }

    public function markAllRead(): void
    {
        if (! $this->enabled) {
            return;
        }
        $params = [];
        if ($this->priority !== '') {
            $params['priority'] = $this->priority;
        }
        try {
            $this->controller()->inbox($this->pcnsRequest('POST', $params), 'read-all');
        } catch (\Throwable) {
            $this->toast('danger', 'Could not update notifications. Please try again.');
        }
        $this->resetPaging();
        $this->load();
    }

    /**
     * Open one item: mark it read, resolve its deep link through the hub and
     * the record check, then navigate. A revoked record answers 403 and is
     * reported instead of navigating.
     */
    public function open(int $id, ?string $routeKey = null, ?string $recordId = null)
    {
        if (! $this->enabled) {
            return null;
        }
        if ($id > 0) {
            try {
                $this->controller()->inbox($this->pcnsRequest('PATCH'), $id.'/read');
            } catch (\Throwable) {
                // Best effort: resolving the link matters more than the read flag.
            }
        }
        if (! $routeKey || ! $recordId) {
            $this->load();

            return null;
        }
        try {
            $resolved = $this->controller()->inbox(
                $this->pcnsRequest('GET', ['route_key' => $routeKey, 'record_id' => $recordId]),
                'resolve',
            );
            $path = (string) ($resolved['path'] ?? '');
            if (str_starts_with($path, '/') && ! str_starts_with($path, '//')) {
                return $this->redirect($path, navigate: false);
            }
            $this->toast('danger', 'This notification link is not available.');
        } catch (HttpExceptionInterface $e) {
            $this->toast(
                'danger',
                $e->getStatusCode() === 403
                    ? 'You no longer have access to this record.'
                    : 'This notification link is not available.',
            );
        } catch (\Throwable) {
            $this->toast('danger', 'Notification service unavailable.');
        }
        $this->load();

        return null;
    }

    public function render()
    {
        return view('livewire.pcns.inbox-page', [
            'lang' => $this->isBangla() ? 'bn' : 'en',
            'priorities' => self::PRIORITIES,
        ])->layout('layouts.app');
    }

    private function controller(): Controller
    {
        return app(Controller::class);
    }

    /**
     * A fresh request carrying only the PCNS payload. `Controller::inbox()`
     * validates the request it is handed, and a Livewire update payload must
     * never leak into those rules.
     */
    private function pcnsRequest(string $method, array $params = []): Request
    {
        return Request::create('/pcns/inbox', $method, $params, [], [], ['HTTP_ACCEPT' => 'application/json']);
    }

    private function resetPaging(): void
    {
        $this->cursor = '';
        $this->cursorStack = [];
    }

    private function load(): void
    {
        if (! $this->enabled) {
            return;
        }
        $params = ['limit' => self::PAGE_SIZE];
        if ($this->filter === 'unread') {
            $params['unread'] = 1;
        }
        if ($this->priority !== '') {
            $params['priority'] = $this->priority;
        }
        if ($this->cursor !== '') {
            $params['cursor'] = $this->cursor;
        }

        try {
            $page = $this->controller()->inbox($this->pcnsRequest('GET', $params));
            $count = $this->controller()->inbox($this->pcnsRequest('GET'), 'unread-count');
            $rows = $page['data'] ?? [];
            $this->items = array_values(array_map(fn ($row) => $this->normalizeItem((array) $row), is_array($rows) ? $rows : []));
            $next = $page['next_cursor'] ?? null;
            $this->nextCursor = is_string($next) && $next !== '' ? $next : null;
            $this->unread = (int) ($count['data']['unread'] ?? 0);
            $this->loaded = true;
            $this->error = '';
        } catch (HttpExceptionInterface $e) {
            $this->items = [];
            $this->nextCursor = null;
            $this->error = $e->getStatusCode() === 403
                ? 'You do not have access to notifications.'
                : 'Notification service unavailable.';
        } catch (\Throwable) {
            $this->items = [];
            $this->nextCursor = null;
            $this->error = 'Notification service unavailable.';
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeItem(array $row): array
    {
        $recordId = (string) ($row['record_id'] ?? '');
        $createdAt = $row['created_at'] ?? null;

        return [
            'id' => (int) ($row['id'] ?? 0),
            'event_key' => (string) ($row['event_key'] ?? ''),
            'title' => $this->localized($row['title'] ?? ''),
            'body' => $this->localized($row['body'] ?? ($row['message'] ?? '')),
            'priority' => in_array(($row['priority'] ?? ''), ['critical', 'high', 'normal', 'low'], true)
                ? (string) $row['priority']
                : 'normal',
            'unread' => array_key_exists('unread', $row) ? (bool) $row['unread'] : empty($row['read_at']),
            'created_at' => is_string($createdAt) ? $createdAt : null,
            'time' => $this->displayTime($createdAt),
            'route_key' => is_string($row['route_key'] ?? null) ? $row['route_key'] : null,
            'record_id' => preg_match('/^[A-Za-z0-9_-]{1,64}$/', $recordId) ? $recordId : null,
        ];
    }

    /**
     * @return array{en: string, bn: string}
     */
    private function localized(mixed $value): array
    {
        if (is_object($value)) {
            $value = (array) $value;
        }
        if (is_array($value)) {
            $en = (string) ($value['en'] ?? '');
            $bn = (string) ($value['bn'] ?? '');

            return ['en' => $en, 'bn' => $bn !== '' ? $bn : $en];
        }
        $text = (string) ($value ?? '');

        return ['en' => $text, 'bn' => $text];
    }

    private function displayTime(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            return '';
        }
        try {
            return Carbon::parse($value)->diffForHumans();
        } catch (\Throwable) {
            return '';
        }
    }

    private function isBangla(): bool
    {
        return str_starts_with(strtolower((string) app()->getLocale()), 'bn');
    }

    private function toast(string $type, string $message): void
    {
        $this->dispatch('toast', type: $type, message: $message);
    }
}
