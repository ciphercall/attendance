<?php

namespace App\Console\Commands;

use App\Models\ZktecoAccessEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class ZktecoRestoreShiftedEventTimes extends Command
{
    protected $signature = 'zkteco:restore-shifted-event-times
        {--days=14 : Look back N days by recorded_at or event_time (Asia/Dhaka civil)}
        {--pretend : Show restores without writing}
        {--force : Apply restores (required when not using --pretend)}';

    protected $description = 'Restore event_time from payload.device_time_raw when a mixed-packet batch shift moved a punch further into the past. Does not undo ahead-of-receive clamp. Run repair afterwards.';

    public function handle(): int
    {
        $pretend = (bool) $this->option('pretend');
        $force = (bool) $this->option('force');

        if (! $pretend && ! $force) {
            $this->error('Refusing to write without --force. Use --pretend to preview first.');

            return self::FAILURE;
        }

        $timezone = (string) config('app.timezone');
        $days = max(1, (int) $this->option('days'));
        $since = Carbon::now($timezone)->subDays($days)->startOfDay();

        $scanned = 0;
        $restored = 0;

        ZktecoAccessEvent::query()
            ->where('event_category', 'access')
            ->where(function ($builder) use ($since) {
                $builder->where('recorded_at', '>=', $since)
                    ->orWhere('event_time', '>=', $since);
            })
            ->orderBy('id')
            ->chunkById(200, function ($events) use ($timezone, $pretend, &$scanned, &$restored) {
                foreach ($events as $event) {
                    $scanned++;
                    $raw = $this->deviceTimeRaw($event);
                    if ($raw === null || $event->recorded_at === null) {
                        continue;
                    }

                    try {
                        $stored = Carbon::parse($event->event_time, $timezone);
                        $deviceRaw = Carbon::parse($raw, $timezone);
                        $receive = Carbon::parse($event->recorded_at, $timezone);
                    } catch (\Throwable) {
                        continue;
                    }

                    $storedDay = $stored->copy()->startOfDay();
                    $rawDay = $deviceRaw->copy()->startOfDay();
                    $receiveDay = $receive->copy()->startOfDay();

                    if (! $storedDay->lt($rawDay)) {
                        continue;
                    }
                    if ($rawDay->gt($receiveDay)) {
                        continue;
                    }

                    $this->line(sprintf(
                        'pin=%s id=%d %s -> %s (raw on or before receive %s)',
                        $event->pin,
                        $event->id,
                        $stored->toDateTimeString(),
                        $deviceRaw->toDateTimeString(),
                        $receiveDay->toDateString()
                    ));

                    if ($pretend) {
                        $restored++;

                        continue;
                    }

                    $event->event_time = $deviceRaw->toDateTimeString();
                    $event->save();
                    $restored++;
                }
            });

        $mode = $pretend ? 'Pretend' : 'Applied';
        $this->info(sprintf('%s: scanned=%d restored=%d', $mode, $scanned, $restored));
        if ($restored > 0) {
            $this->line('Next: php artisan zkteco:repair-attendance-requests --force --days='.$days.' --skip-enrich --skip-master-sync');
        }

        return self::SUCCESS;
    }

    private function deviceTimeRaw(ZktecoAccessEvent $event): ?string
    {
        $payload = $event->payload;
        if (is_string($payload)) {
            $payload = json_decode($payload, true) ?: [];
        }
        if (! is_array($payload)) {
            return null;
        }
        $raw = trim((string) ($payload['device_time_raw'] ?? ''));

        return $raw !== '' ? $raw : null;
    }
}
