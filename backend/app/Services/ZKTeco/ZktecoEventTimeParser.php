<?php

namespace App\Services\ZKTeco;

use Illuminate\Support\Carbon;

class ZktecoEventTimeParser
{
    /**
     * @return array<string, string>
     */
    public function parseDeviceEventFields(string $line): array
    {
        $normalizedLine = preg_replace('/^transaction\s+/i', '', trim($line));
        $fields = $this->parseTabFields($normalizedLine);

        if ($fields === []) {
            return $fields;
        }

        $time = trim((string) ($fields['time'] ?? ''));
        if ($time !== '') {
            return $fields;
        }

        // Blank or missing time= must not block time_second decode.
        $timeSecond = trim((string) ($fields['time_second'] ?? ''));
        if ($timeSecond === '' || ! is_numeric($timeSecond)) {
            return $fields;
        }

        $eventTime = Carbon::create(1999, 7, 7, 0, 0, 0, config('app.timezone'))
            ->addSeconds((int) $timeSecond);

        return array_merge($fields, [
            'time' => $eventTime->format('Y-m-d H:i:s'),
            'event' => $fields['event'] ?? $fields['eventtype'] ?? null,
            'verifytype' => $fields['verifytype'] ?? $fields['verified'] ?? null,
            'inoutstatus' => $fields['inoutstatus'] ?? $fields['inoutstate'] ?? null,
            'eventaddr' => $fields['eventaddr'] ?? $fields['doorid'] ?? null,
            'index' => $fields['index'] ?? null,
        ]);
    }

    /**
     * Soft normalize with optional fallback (device status / non-attendance telemetry only).
     */
    public function normalizeEventTime(mixed $value, ?Carbon $fallback = null): string
    {
        $strict = $this->normalizeEventTimeStrict($value);
        if ($strict !== null) {
            return $strict;
        }

        return ($fallback ?: now())->timezone(config('app.timezone'))->toDateTimeString();
    }

    /**
     * Device wall-clock only. Returns null when time cannot be decoded (no server clock fallback).
     */
    public function normalizeEventTimeStrict(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse(trim($value), config('app.timezone'))->toDateTimeString();
        } catch (\Throwable) {
            return null;
        }
    }

    public function parseRtlogLineTime(string $line, ?Carbon $fallback = null): Carbon
    {
        $fields = $this->parseDeviceEventFields($line);
        $time = $fields['time'] ?? null;

        if (is_string($time) && trim($time) !== '') {
            return Carbon::parse($time, config('app.timezone'));
        }

        return ($fallback ?: now())->timezone(config('app.timezone'));
    }

    /**
     * @return array<string, string>
     */
    public function parseTabFields(string $body): array
    {
        if ($body === '') {
            return [];
        }

        $fields = [];
        foreach (preg_split('/\t+/', $body) ?: [] as $part) {
            if (! str_contains($part, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $part, 2);
            $fields[strtolower(trim($key))] = trim($value);
        }

        return $fields;
    }
}
