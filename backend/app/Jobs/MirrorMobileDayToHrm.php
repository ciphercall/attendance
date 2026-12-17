<?php

namespace App\Jobs;

use App\Models\AttendanceRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Mirrors one stored attendance day (mobile OR machine) to HRM.
 *
 * The punch is already stored locally, so a rejected push is retried and logged
 * rather than rolled back; `mirrored_at` is stamped only on a 2xx so a failed
 * day stays in the outbox.
 */
class MirrorMobileDayToHrm implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public int $timeout = 30;

    public function __construct(public int $attendanceRequestId) {}

    public function handle(): void
    {
        $baseUrl = rtrim(trim((string) config('integration.hrm_base_url', '')), '/');
        $token = trim((string) config('integration.service_token', ''));

        // A deployment without a companion backend mirrors nothing. The token is
        // optional: it is sent when provisioned, and the receiver decides.
        if ($baseUrl === '') {
            return;
        }

        $row = AttendanceRequest::query()->find($this->attendanceRequestId);

        if ($row === null
            || ! in_array(strtolower((string) $row->request_type), ['self_punch', 'zkteco_daily_span', 'hikvision_daily_span'], true)
            || ! in_array(strtolower((string) $row->device_type), ['android', 'mixed', 'zkteco', 'hikvision'], true)) {
            return;
        }

        $deviceType = (string) $row->device_type;
        $deviceIdentifier = $row->device_identifier !== null ? (string) $row->device_identifier : null;

        try {
            $client = Http::acceptJson()->timeout(15);
            if ($token !== '') {
                $client = $client->withToken($token);
            }

            $response = $client
                ->post($baseUrl.'/api/v1/integration/mobile-attendance-day', [
                    'employeeId' => (int) $row->employee_id,
                    'attDate' => $row->request_date?->format('Y-m-d'),
                    'inTime' => $row->requested_in_time?->format('Y-m-d H:i:s'),
                    'outTime' => $row->requested_out_time?->format('Y-m-d H:i:s'),
                    'requestType' => (string) $row->request_type,
                    'origin' => 'zkteco',
                    'deviceType' => $deviceType,
                    'deviceIdentifier' => $deviceIdentifier,
                    'inDeviceType' => $row->requested_in_time !== null ? $deviceType : null,
                    'outDeviceType' => $row->requested_out_time !== null ? $deviceType : null,
                    'inDeviceIdentifier' => $row->requested_in_time !== null ? $deviceIdentifier : null,
                    'outDeviceIdentifier' => $row->requested_out_time !== null ? $deviceIdentifier : null,
                    'lat' => $row->lat !== null ? (float) $row->lat : null,
                    'lng' => $row->lng !== null ? (float) $row->lng : null,
                    'address' => $row->address,
                ]);

            if (! $response->successful()) {
                Log::warning('mobile_mirror.push_rejected', [
                    'attendance_request_id' => $row->id,
                    'employee_id' => (int) $row->employee_id,
                    'att_date' => $row->request_date?->format('Y-m-d'),
                    'status' => $response->status(),
                    'body' => mb_substr((string) $response->body(), 0, 500),
                ]);

                // A 3xx is not a delivery either: ->throw() only fires on 4xx/5xx,
                // so an explicit exception keeps a redirect (miss-typed base URL,
                // auth bounce) from stamping mirrored_at on an undelivered day.
                if ($response->redirect()) {
                    throw new \RuntimeException('HRM mirror answered with a redirect (status '.$response->status().'); the day was not delivered.');
                }

                $response->throw();
            }

            // toBase() so Eloquent does not also bump updated_at: the sweep
            // selects `mirrored_at < updated_at`, and a stamp that moved
            // updated_at would re-arm the job on every run.
            DB::table('new_attendance_requests')
                ->where('id', $row->id)
                ->update(['mirrored_at' => now()]);
        } catch (\Throwable $e) {
            Log::error('mobile_mirror.push_failed', [
                'attendance_request_id' => $row->id,
                'employee_id' => (int) $row->employee_id,
                'att_date' => $row->request_date?->format('Y-m-d'),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
