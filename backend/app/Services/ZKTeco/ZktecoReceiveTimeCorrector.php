<?php

namespace App\Services\ZKTeco;

use Illuminate\Support\Carbon;

class ZktecoReceiveTimeCorrector
{
    /**
     * Days to subtract from every punch only when the whole packet is strictly
     * after the receive civil day (offline dump). Mixed packets (some punches
     * on or before receive) return 0 so per-event correctEventTime shifts only
     * the ahead days.
     *
     * @param  list<string>  $eventTimes
     */
    public function batchDayDelta(array $eventTimes, ?Carbon $recordedAt, ?string $timezone = null): int
    {
        $timezone = $timezone ?? (string) config('app.timezone');

        if ($recordedAt === null || $eventTimes === []) {
            return 0;
        }

        $recordedDate = Carbon::parse($recordedAt, $timezone)->startOfDay();
        $maxDeviceDate = null;

        foreach ($eventTimes as $eventTime) {
            $day = Carbon::parse($eventTime, $timezone)->startOfDay();
            if ($day->lte($recordedDate)) {
                return 0;
            }
            if ($maxDeviceDate === null || $day->gt($maxDeviceDate)) {
                $maxDeviceDate = $day;
            }
        }

        if ($maxDeviceDate === null || ! $maxDeviceDate->gt($recordedDate)) {
            return 0;
        }

        return (int) $recordedDate->diffInDays($maxDeviceDate);
    }

    /**
     * Shift event_time back when its civil day is strictly after recorded_at's civil day,
     * or by a forced batch delta (multi-day ahead dump). Device HH:MM:SS is always preserved.
     *
     * @return array{event_time: string, corrected: bool, delta_days: int, future_clock_clamped: bool}
     */
    public function correctEventTime(
        string $eventTime,
        ?Carbon $recordedAt,
        ?string $timezone = null,
        ?int $forcedDeltaDays = null,
    ): array {
        $timezone = $timezone ?? (string) config('app.timezone');

        if ($forcedDeltaDays !== null && $forcedDeltaDays >= 1) {
            $event = Carbon::parse($eventTime, $timezone)->subDays($forcedDeltaDays);

            return [
                'event_time' => $event->toDateTimeString(),
                'corrected' => true,
                'delta_days' => $forcedDeltaDays,
                'future_clock_clamped' => false,
            ];
        }

        if ($recordedAt === null) {
            return [
                'event_time' => $eventTime,
                'corrected' => false,
                'delta_days' => 0,
                'future_clock_clamped' => false,
            ];
        }

        $event = Carbon::parse($eventTime, $timezone);
        $recorded = Carbon::parse($recordedAt, $timezone);

        $corrected = false;
        $deltaDays = 0;

        $eventDate = $event->copy()->startOfDay();
        $recordedDate = $recorded->copy()->startOfDay();

        if ($eventDate->gt($recordedDate)) {
            $deltaDays = (int) $recordedDate->diffInDays($eventDate);
            if ($deltaDays >= 1) {
                $event = $event->copy()->subDays($deltaDays);
                $corrected = true;
            }
        }

        return [
            'event_time' => $event->toDateTimeString(),
            'corrected' => $corrected,
            'delta_days' => $deltaDays,
            // Reserved for API compatibility; clock is never rewritten to recorded_at.
            'future_clock_clamped' => false,
        ];
    }
}
