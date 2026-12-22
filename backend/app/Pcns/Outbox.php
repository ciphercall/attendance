<?php

namespace App\Pcns;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Transactional outbox. `emit()` writes pcns_outbox inside the caller's open
 * transaction, so a rolled-back business write never notifies anyone;
 * `dispatchOne()` leases one row and POSTs it to the hub, keeping the payload
 * bytes identical on every retry so the hub can dedupe by event UUID.
 */
final class Outbox
{
    public static function emit(string $eventKey, object $record, array $context = [], bool $reminder = false): void
    {
        if (! config('pcns.enabled')) {
            return;
        }
        $def = Events::get($eventKey);
        if (! $def) {
            return;
        }
        if (! Schema::hasTable('pcns_outbox')) {
            logger()->warning('PCNS migration is pending. Run php artisan migrate before enabling the integration.');

            return;
        }
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('PCNS requires the business transaction');
        }
        $recordId = $record->id ?? null;
        if (! $recordId) {
            return;
        }
        $companyRef = Events::companyRef($record);
        $age = 0;
        if (! empty($record->created_at)) {
            $age = max(0, (int) Carbon::parse($record->created_at)->diffInMinutes(now(), false));
        }
        $rules = DB::table('pcns_rules')
            ->where('enabled', true)
            ->where('event_key', $eventKey)
            ->orderByDesc('id')
            ->get();
        $sent = [];
        foreach ($rules as $rule) {
            if ($reminder && (
                ! $rule->reminder_minutes
                || $age < $rule->reminder_minutes
                || ! ($def['reminder_allowed'] ?? false)
            )) {
                continue;
            }
            $conditions = json_decode((string) $rule->conditions_json, true) ?: [];
            if (! Events::matches($eventKey, $record, $conditions)) {
                continue;
            }
            $targets = Access::resolve($rule, $eventKey, $record)->pluck('id')->diff($sent)->values();
            if ($targets->isEmpty()) {
                continue;
            }
            $suffix = $context['dedupe_suffix'] ?? null;
            $window = $reminder
                ? 'reminder:'.intdiv($age, max(1, (int) $rule->reminder_minutes))
                : ($suffix ?: 'initial');
            $key = $rule->id.':'.$recordId.':'.$window;
            if (! DB::table('pcns_dedupe')->insertOrIgnore([
                'dedupe_key' => $key,
                'created_at' => now(),
            ])) {
                continue;
            }
            if (
                $reminder
                && $rule->cooldown
                && DB::table('pcns_dedupe')
                    ->where('dedupe_key', 'like', $rule->id.':'.$recordId.':%')
                    ->where('dedupe_key', '!=', $key)
                    ->where('created_at', '>', now()->subMinutes($rule->cooldown))
                    ->exists()
            ) {
                continue;
            }
            $notification = self::render($rule, $eventKey, $record);
            $eventType = $eventKey;
            if (
                $reminder
                && $rule->escalate_minutes
                && $age >= $rule->escalate_minutes
                && ! empty($def['escalate_event'])
            ) {
                $eventType = $def['escalate_event'];
                $notification['priority'] = 'critical';
            }
            foreach ($targets->chunk(500) as $chunk) {
                $uuid = (string) Str::uuid();
                $body = [
                    'event_id' => $uuid,
                    'application' => (string) config('pcns.app'),
                    'event_type' => $eventType,
                    'schema_version' => $def['schema_version'],
                    'occurred_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
                    'company_ref' => $companyRef,
                    'record' => ['id' => (string) $recordId, 'type' => $def['record_type']],
                    'notification' => $notification,
                    'recipients' => $chunk->values()
                        ->map(static fn ($uid) => ['user_id' => (int) $uid])
                        ->all(),
                    'link' => ['route_key' => $def['route_key'], 'record_id' => (string) $recordId],
                ];
                if (auth()->id()) {
                    $body['actor_ref'] = (string) auth()->id();
                }
                DB::table('pcns_outbox')->insert([
                    'event_uuid' => $uuid,
                    'event_key' => $eventType,
                    'payload' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'status' => config('pcns.sandbox') ? 'sandbox' : 'pending',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            $sent = array_merge($sent, $targets->all());
        }
    }

    public static function render(object $rule, string $eventKey, object $record): array
    {
        $message = ['priority' => $rule->priority];
        $values = Events::placeholderValues($record);
        foreach (DB::table('pcns_rule_messages')->where('rule_id', $rule->id)->get() as $m) {
            foreach (['title', 'body'] as $field) {
                $message[$field][$m->locale] = strtr((string) $m->$field, $values);
            }
        }

        return $message;
    }

    public static function dispatchOne(bool $force = false, ?string $eventUuid = null): bool
    {
        if (
            ! config('pcns.enabled')
            || config('pcns.sandbox')
            || cache('pcns-paused')
            || ! Schema::hasTable('pcns_outbox')
        ) {
            return false;
        }
        $row = DB::transaction(function () use ($force, $eventUuid) {
            $q = DB::table('pcns_outbox')->where(function ($q) use ($force) {
                $q->where(fn ($q) => $q->where('status', 'pending')
                    ->when(! $force, fn ($q) => $q->where(fn ($q) => $q
                        ->whereNull('next_attempt_at')
                        ->orWhere('next_attempt_at', '<=', now()))))
                    ->orWhere(fn ($q) => $q->where('status', 'leased')
                        ->where('locked_until', '<=', now()));
            });
            if ($eventUuid !== null) {
                $q->where('event_uuid', $eventUuid);
            }
            $q->orderBy('id');
            if (in_array(DB::getDriverName(), ['pgsql', 'mysql'], true)) {
                $q->lock('FOR UPDATE SKIP LOCKED');
            } elseif (DB::getDriverName() !== 'sqlite') {
                $q->lockForUpdate();
            }
            $row = $q->first();
            if (! $row) {
                return null;
            }
            $row->lease = (string) Str::uuid();
            DB::table('pcns_outbox')->where('id', $row->id)->update([
                'status' => 'leased',
                'attempts' => ++$row->attempts,
                'locked_until' => now()->addMinute(),
                'lease' => $row->lease,
            ]);

            return $row;
        });
        if (! $row) {
            return false;
        }
        $code = 0;
        $delay = 0;
        $ok = false;
        try {
            $res = Client::signed('POST', 'events', $row->payload, $row->event_uuid);
            $code = $res->status();
            $delay = (int) $res->header('Retry-After');
            $ok = in_array($code, [200, 202])
                && $res->json('success') === true
                && $res->json('data.event_id') === $row->event_uuid;
        } catch (\Throwable) {
            $code = 0;
        }
        if (in_array($code, [401, 403])) {
            cache()->forever('pcns-paused', true);
            logger()->warning('PCNS credentials rejected. Dispatch paused.');
        }
        $dead = in_array($code, [400, 409, 413, 422]) || $row->attempts >= 10;
        $wait = max(
            min(86400, $delay),
            [30, 120, 300, 900, 3600][min(4, $row->attempts - 1)] + random_int(0, 10),
        );
        DB::table('pcns_outbox')
            ->where('id', $row->id)
            ->where('lease', $row->lease)
            ->update([
                'status' => $ok ? 'sent' : ($dead ? 'quarantined' : 'pending'),
                'lease' => null,
                'locked_until' => null,
                'sent_at' => $ok ? now() : null,
                'last_error' => $ok ? null : ($code ? "HTTP $code" : 'unavailable'),
                'next_attempt_at' => $ok || $dead ? null : now()->addSeconds($wait),
                'updated_at' => now(),
            ]);

        return true;
    }
}
