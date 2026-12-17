<?php

namespace App\Console\Commands;

use App\Models\AttendanceRequest;
use App\Services\Erp\ErpApiClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Copy a punch's GPS fix from HRM onto rows mirrored before it travelled.
 *
 * HRM is the mobile sink and refuses an Android punch without coordinates, so
 * it always holds the fix. Rows mirrored before the coordinates were carried
 * over arrive here empty, and the grid then shows "No GPS" for a punch whose
 * location is known — that is the Head Office Wing symptom.
 *
 * Opt-in and idempotent: only an empty column is filled, so running it twice
 * changes nothing and it can never relocate a punch that already has a fix.
 */
class ZktecoBackfillMobileGps extends Command
{
    protected $signature = 'zkteco:backfill-mobile-gps
        {--days=30 : How many days back to inspect}
        {--sector= : Limit to one ERP sector id}
        {--dry-run : Report what would be filled without writing}';

    protected $description = 'Backfill missing punch GPS on mirrored mobile attendance days from HRM';

    public function handle(ErpApiClient $erp): int
    {
        $days = max(1, (int) $this->option('days'));
        $sectorId = $this->option('sector') !== null ? (int) $this->option('sector') : null;
        $dryRun = (bool) $this->option('dry-run');

        $from = now()->subDays($days)->toDateString();
        $to = now()->toDateString();

        $query = AttendanceRequest::query()
            ->whereDate('request_date', '>=', $from)
            ->whereDate('request_date', '<=', $to)
            // Only days that still lack a fix in every place it could live.
            ->where(function ($q) {
                $q->where(function ($inner) {
                    $inner->whereNull('lat')->orWhereNull('lng');
                })
                    ->orWhere(function ($inner) {
                        $inner->whereNotNull('requested_out_time')
                            ->where(function ($out) {
                                $out->whereNull('requested_out_lat')->orWhereNull('requested_out_lng');
                            });
                    });
            });

        if ($sectorId !== null) {
            $query->where('sector_id', $sectorId);
        }

        $rows = $query->orderBy('request_date')->get();

        if ($rows->isEmpty()) {
            $this->info("No mirrored days missing a GPS fix in the last {$days} day(s).");

            return self::SUCCESS;
        }

        $employeeIds = $rows->pluck('employee_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        // One HRM read for the whole window; the client chunks and caches it.
        $punchMap = $erp->fetchMobileAttendanceRequests(null, $employeeIds, $from, $to, $sectorId);

        $filled = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $employeeId = (int) $row->employee_id;
            $date = $row->request_date?->format('Y-m-d');
            $day = $date !== null ? ($punchMap[(string) $employeeId][$date] ?? null) : null;

            if ($day === null) {
                $skipped++;

                continue;
            }

            $updates = $this->updatesFor($row, $day);

            if ($updates === []) {
                $skipped++;

                continue;
            }

            if ($dryRun) {
                $this->line(sprintf(
                    'would fill employee %d %s: %s',
                    $employeeId,
                    $date,
                    implode(', ', array_keys($updates))
                ));

                $filled++;

                continue;
            }

            DB::table('new_attendance_requests')
                ->where('id', $row->id)
                ->update($updates);

            $filled++;
        }

        $this->info(sprintf(
            '%s filled %d of %d row(s) since %s; %d skipped.',
            $dryRun ? 'Dry run:' : 'Backfill:',
            $filled,
            $rows->count(),
            $from,
            $skipped
        ));

        return self::SUCCESS;
    }

    /**
     * Only empty columns are written, so a later run cannot move a punch.
     *
     * @param  array<string, mixed>  $day
     * @return array<string, mixed>
     */
    private function updatesFor(AttendanceRequest $row, array $day): array
    {
        $updates = [];

        $inLat = $day['inLat'] ?? $day['lat'] ?? null;
        $inLng = $day['inLng'] ?? $day['lng'] ?? null;
        $inAddress = $day['inAddress'] ?? $day['address'] ?? null;

        $outLat = $day['outLat'] ?? null;
        $outLng = $day['outLng'] ?? null;
        $outAddress = $day['outAddress'] ?? null;

        if ($row->lat === null && $row->lng === null && $inLat !== null && $inLng !== null) {
            $updates['lat'] = (float) $inLat;
            $updates['lng'] = (float) $inLng;
            if ($inAddress !== null && trim((string) $row->address) === '') {
                $updates['address'] = (string) $inAddress;
            }
        }

        if ($row->requested_in_lat === null && $row->requested_in_lng === null && $inLat !== null && $inLng !== null) {
            $updates['requested_in_lat'] = (float) $inLat;
            $updates['requested_in_lng'] = (float) $inLng;
            if ($inAddress !== null && trim((string) $row->requested_in_address) === '') {
                $updates['requested_in_address'] = (string) $inAddress;
            }
        }

        if ($row->requested_out_lat === null && $row->requested_out_lng === null && $outLat !== null && $outLng !== null) {
            $updates['requested_out_lat'] = (float) $outLat;
            $updates['requested_out_lng'] = (float) $outLng;
            if ($outAddress !== null && trim((string) $row->requested_out_address) === '') {
                $updates['requested_out_address'] = (string) $outAddress;
            }
        }

        return $updates;
    }
}
