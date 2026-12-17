<?php

namespace App\Console\Commands;

use App\Models\AttendanceRequest;
use App\Models\ZktecoAccessEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ZktecoAuditAttendanceDates extends Command
{
    protected $signature = 'zkteco:audit-attendance-dates
        {--days=14 : Look back N days by request_date or created_at (Asia/Dhaka civil)}
        {--employee-id= : Limit to one device PIN / employee_id}';

    protected $description = 'Report attendance request date anomalies vs access events (future dates, day mismatches, missing events)';

    public function handle(): int
    {
        $timezone = (string) config('app.timezone');
        $days = max(1, (int) $this->option('days'));
        $today = Carbon::now($timezone)->toDateString();
        $since = Carbon::now($timezone)->subDays($days)->startOfDay();

        $query = AttendanceRequest::query()
            ->where('device_type', 'zkteco')
            ->where(function ($builder) use ($since) {
                $builder->whereDate('request_date', '>=', $since->toDateString())
                    ->orWhere('created_at', '>=', $since);
            })
            ->orderBy('request_date')
            ->orderBy('employee_id');

        if ($this->option('employee-id')) {
            $query->where('employee_id', (int) $this->option('employee-id'));
        }

        $futureCount = 0;
        $punchAfterReceiveCount = 0;
        $mismatchCount = 0;
        $missingEventsCount = 0;
        $scanned = 0;
        $samples = [
            'future' => [],
            'punch_after_receive' => [],
            'mismatch' => [],
            'missing' => [],
        ];

        $query->chunkById(200, function ($requests) use (
            &$futureCount,
            &$punchAfterReceiveCount,
            &$mismatchCount,
            &$missingEventsCount,
            &$scanned,
            &$samples,
            $timezone,
            $today
        ) {
            foreach ($requests as $request) {
                $scanned++;
                $pin = (int) $request->employee_id;
                $requestDate = Carbon::parse($request->request_date, $timezone)->toDateString();

                if ($requestDate > $today) {
                    $futureCount++;
                    if (count($samples['future']) < 10) {
                        $samples['future'][] = sprintf('#%d pin=%d date=%s', $request->id, $pin, $requestDate);
                    }
                }

                if ($pin <= 0) {
                    $missingEventsCount++;
                    if (count($samples['missing']) < 10) {
                        $samples['missing'][] = sprintf('#%d pin=%d date=%s', $request->id, $pin, $requestDate);
                    }

                    continue;
                }

                $windowStart = Carbon::parse($requestDate, $timezone)->subDays(3)->startOfDay();
                $windowEnd = Carbon::parse($requestDate, $timezone)->addDays(3)->endOfDay();
                if ($request->created_at) {
                    $created = Carbon::parse($request->created_at, $timezone);
                    $windowStart = $windowStart->min($created->copy()->subDays(3)->startOfDay());
                    $windowEnd = $windowEnd->max($created->copy()->addDays(3)->endOfDay());
                }

                $eventsQuery = ZktecoAccessEvent::query()
                    ->where('pin', $pin)
                    ->where('event_category', 'access')
                    ->whereBetween('event_time', [$windowStart->toDateTimeString(), $windowEnd->toDateTimeString()]);

                if (filled($request->device_identifier)) {
                    $eventsQuery->where('device_sn', (string) $request->device_identifier);
                }

                $events = $eventsQuery->get(['event_time', 'recorded_at']);

                /** @var Collection<int, string> $eventDays */
                $eventDays = $events
                    ->map(fn (ZktecoAccessEvent $event) => Carbon::parse($event->event_time, $timezone)->toDateString())
                    ->unique()
                    ->values();

                foreach ($events as $event) {
                    if ($event->recorded_at === null) {
                        continue;
                    }

                    $eventDay = Carbon::parse($event->event_time, $timezone)->toDateString();
                    $recordedDay = Carbon::parse($event->recorded_at, $timezone)->toDateString();
                    if ($eventDay <= $recordedDay) {
                        continue;
                    }

                    $punchAfterReceiveCount++;
                    if (count($samples['punch_after_receive']) < 10) {
                        $delta = (int) Carbon::parse($recordedDay, $timezone)
                            ->diffInDays(Carbon::parse($eventDay, $timezone));
                        $samples['punch_after_receive'][] = sprintf(
                            'pin=%d event=%s recorded=%s delta=%d',
                            $pin,
                            $eventDay,
                            $recordedDay,
                            $delta
                        );
                    }
                }

                if ($eventDays->isEmpty()) {
                    $missingEventsCount++;
                    if (count($samples['missing']) < 10) {
                        $samples['missing'][] = sprintf('#%d pin=%d date=%s', $request->id, $pin, $requestDate);
                    }

                    continue;
                }

                if (! $eventDays->contains($requestDate)) {
                    $mismatchCount++;
                    if (count($samples['mismatch']) < 10) {
                        $samples['mismatch'][] = sprintf(
                            '#%d pin=%d request=%s events=%s',
                            $request->id,
                            $pin,
                            $requestDate,
                            $eventDays->implode(',')
                        );
                    }
                }
            }
        });

        $this->info(sprintf(
            'Audit (tz=%s today=%s days=%d): scanned=%d future=%d punch_after_receive=%d day_mismatch=%d no_events=%d',
            $timezone,
            $today,
            $days,
            $scanned,
            $futureCount,
            $punchAfterReceiveCount,
            $mismatchCount,
            $missingEventsCount
        ));

        foreach ([
            'future' => 'Future request_date',
            'punch_after_receive' => 'Punch day after receive day',
            'mismatch' => 'Day mismatch',
            'missing' => 'No access events',
        ] as $key => $label) {
            if ($samples[$key] === []) {
                continue;
            }
            $this->line($label.' samples:');
            foreach ($samples[$key] as $line) {
                $this->line('  '.$line);
            }
        }

        return self::SUCCESS;
    }
}
