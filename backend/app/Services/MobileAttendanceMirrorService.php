<?php

namespace App\Services;

use App\Models\AttendanceRequest;
use App\Models\ErpEmployee;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Mirror of an HRM mobile attendance day into this database.
 *
 * HRM stays the single mobile sink: this endpoint only copies a day it already
 * approved of, so a mirrored day is never forwarded back and never deletes
 * anything. The day is a span — earliest in, latest out — so an in-only or
 * out-only day is accepted and a repeated ingest is a no-op.
 */
class MobileAttendanceMirrorService
{
    public function employeeExists(int $employeeId): bool
    {
        return ErpEmployee::query()->where('erp_employee_id', $employeeId)->exists();
    }

    /**
     * @return array{employeeId: int, attDate: string, inTime: string|null, outTime: string|null, lat: float|null, lng: float|null, address: string|null, changed: bool}
     */
    public function merge(
        int $employeeId,
        string $attDate,
        ?string $inTime,
        ?string $outTime,
        string $requestType = 'self_punch',
        ?float $lat = null,
        ?float $lng = null,
        ?string $address = null,
        ?float $inLat = null,
        ?float $inLng = null,
        ?string $inAddress = null,
        ?float $outLat = null,
        ?float $outLng = null,
        ?string $outAddress = null,
    ): array {
        $incomingIn = $this->parse($inTime);
        $incomingOut = $this->parse($outTime);

        return DB::transaction(function () use ($employeeId, $attDate, $incomingIn, $incomingOut, $requestType, $lat, $lng, $address, $inLat, $inLng, $inAddress, $outLat, $outLng, $outAddress) {
            $request = AttendanceRequest::query()
                ->where('employee_id', $employeeId)
                ->whereDate('request_date', $attDate)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $created = $request === null;

            if ($created) {
                $request = new AttendanceRequest();
                $request->employee_id = $employeeId;
                $request->request_date = $attDate;
                $request->request_type = trim($requestType) !== '' ? $requestType : 'self_punch';
                $request->device_type = 'android';
            }

            $mergedIn = $this->earliest($incomingIn, $this->asCarbon($request->requested_in_time));
            $mergedOut = $this->latest($incomingOut, $this->asCarbon($request->requested_out_time));

            // The phone's own fix travels with the mirrored day so the attendance
            // grid can show where the punch happened. Only an empty column is
            // filled: a later mirror must never relocate an already-placed punch.
            $gpsFilled = false;
            if ($lat !== null && $lng !== null && $request->lat === null && $request->lng === null) {
                $request->lat = $lat;
                $request->lng = $lng;
                $gpsFilled = true;
            }
            if ($address !== null && $address !== '' && trim((string) $request->address) === '') {
                $request->address = $address;
                $gpsFilled = true;
            }

            // Each punch keeps its own fix; the shared pair stays as the check-in
            // location for readers that predate the directional columns.
            if ($inLat !== null && $inLng !== null && $request->requested_in_lat === null && $request->requested_in_lng === null) {
                $request->requested_in_lat = $inLat;
                $request->requested_in_lng = $inLng;
                $gpsFilled = true;
            }
            if ($inAddress !== null && trim($inAddress) !== '' && trim((string) $request->requested_in_address) === '') {
                $request->requested_in_address = $inAddress;
                $gpsFilled = true;
            }
            if ($outLat !== null && $outLng !== null && $request->requested_out_lat === null && $request->requested_out_lng === null) {
                $request->requested_out_lat = $outLat;
                $request->requested_out_lng = $outLng;
                $gpsFilled = true;
            }
            if ($outAddress !== null && trim($outAddress) !== '' && trim((string) $request->requested_out_address) === '') {
                $request->requested_out_address = $outAddress;
                $gpsFilled = true;
            }

            // A no-op mirror writes nothing at all, so a duplicate ingest cannot
            // reopen a day a supervisor or HR already decided.
            $changed = $created
                || $this->differs($request->requested_in_time, $mergedIn)
                || $this->differs($request->requested_out_time, $mergedOut)
                || $gpsFilled;

            if (! $changed) {
                return $this->contract($request, false);
            }

            $request->requested_in_time = $mergedIn;
            $request->requested_out_time = $mergedOut;

            $existingType = strtolower((string) ($request->device_type ?? ''));
            if (! $created && $existingType !== '' && ! in_array($existingType, ['android', 'mixed'], true)) {
                // Provenance: a day that now carries a mobile punch must not be
                // recomputed by either vendor's machine repair.
                $request->device_type = 'mixed';
            }

            if (! $request->sector_id) {
                $sectorId = ErpEmployee::query()
                    ->where('erp_employee_id', $employeeId)
                    ->value('sector_id');
                if (is_numeric($sectorId) && (int) $sectorId > 0) {
                    $request->sector_id = (int) $sectorId;
                }
            }

            $request->status = 'pending';
            $request->supervisor_status = 'pending';
            $request->hr_status = 'pending';
            $request->workflow_stage = 'Requested';
            // HRM already holds this day; stamping it keeps the outbox from
            // forwarding it straight back.
            $request->mirrored_at = now();

            $request->save();

            return $this->contract($request->fresh(), true);
        });
    }

    /**
     * @return array{employeeId: int, attDate: string, inTime: string|null, outTime: string|null, lat: float|null, lng: float|null, address: string|null, changed: bool}
     */
    private function contract(AttendanceRequest $request, bool $changed): array
    {
        return [
            'employeeId' => (int) $request->employee_id,
            'attDate' => $request->request_date?->format('Y-m-d'),
            'inTime' => $request->requested_in_time?->format('Y-m-d H:i:s'),
            'outTime' => $request->requested_out_time?->format('Y-m-d H:i:s'),
            'lat' => $request->lat !== null ? (float) $request->lat : null,
            'lng' => $request->lng !== null ? (float) $request->lng : null,
            'address' => $request->address,
            'inLat' => $request->requested_in_lat !== null ? (float) $request->requested_in_lat : null,
            'inLng' => $request->requested_in_lng !== null ? (float) $request->requested_in_lng : null,
            'inAddress' => $request->requested_in_address,
            'outLat' => $request->requested_out_lat !== null ? (float) $request->requested_out_lat : null,
            'outLng' => $request->requested_out_lng !== null ? (float) $request->requested_out_lng : null,
            'outAddress' => $request->requested_out_address,
            'changed' => $changed,
        ];
    }

    private function parse(?string $value): ?Carbon
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        return Carbon::parse($value, (string) config('app.timezone'));
    }

    private function asCarbon(mixed $value): ?Carbon
    {
        return $value === null ? null : Carbon::parse($value);
    }

    private function differs(mixed $stored, ?Carbon $merged): bool
    {
        $stored = $this->asCarbon($stored);

        if ($stored === null || $merged === null) {
            return $stored !== $merged;
        }

        return ! $stored->equalTo($merged);
    }

    private function earliest(?Carbon $candidate, ?Carbon $stored): ?Carbon
    {
        if ($candidate === null) {
            return $stored;
        }

        return $stored === null || $candidate->lt($stored) ? $candidate : $stored;
    }

    private function latest(?Carbon $candidate, ?Carbon $stored): ?Carbon
    {
        if ($candidate === null) {
            return $stored;
        }

        return $stored === null || $candidate->gt($stored) ? $candidate : $stored;
    }
}
