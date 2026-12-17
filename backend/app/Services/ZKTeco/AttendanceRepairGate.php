<?php

namespace App\Services\ZKTeco;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

class AttendanceRepairGate
{
    private ?string $lastFailureDetail = null;

    public function lastFailureDetail(): ?string
    {
        return $this->lastFailureDetail;
    }

    /**
     * @param  list<int|string>  $pins
     */
    public function repairPins(array $pins, int $days = 3): bool
    {
        $pins = array_values(array_unique(array_filter(
            array_map('intval', $pins),
            fn (int $pin) => $pin > 0
        )));

        if ($pins === []) {
            return true;
        }

        return $this->run([
            '--force' => true,
            '--skip-master-sync' => true,
            '--skip-enrich' => true,
            '--days' => max(1, $days),
            '--employee-id' => implode(',', $pins),
        ]);
    }

    public function repairBeforeDelete(bool $enrich = false): bool
    {
        $days = max(1, (int) config('zkteco.attendance_repair.days', 14));
        $params = [
            '--force' => true,
            '--skip-master-sync' => true,
            '--days' => $days,
        ];
        if (! $enrich) {
            $params['--skip-enrich'] = true;
        }

        return $this->run($params);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function run(array $params): bool
    {
        $this->lastFailureDetail = null;

        try {
            $exit = Artisan::call('zkteco:repair-attendance-requests', $params);
            if ($exit !== 0) {
                $output = trim(Artisan::output());
                $this->lastFailureDetail = $output !== '' ? $output : 'exit '.$exit;
                Log::warning('ZKTeco attendance repair gate failed', [
                    'exit' => $exit,
                    'output' => $output,
                ]);

                return false;
            }

            return true;
        } catch (\Throwable $exception) {
            $this->lastFailureDetail = $exception->getMessage();
            Log::warning('ZKTeco attendance repair gate exception', [
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }
}
