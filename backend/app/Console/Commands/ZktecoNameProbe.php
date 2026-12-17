<?php

namespace App\Console\Commands;

use App\Models\AttendanceDevice;
use App\Models\ErpEmployee;
use App\Models\ZktecoDeviceCommand;
use App\Models\ZktecoDeviceUser;
use App\Services\ZKTeco\DeviceCommandQueue;
use Illuminate\Console\Command;

/**
 * Settle the "does this firmware honour DATA UPDATE user … Name=" question for
 * one PIN, on one terminal, before committing 617 users to a syntax change.
 *
 * Push the name, ask the terminal to report that user back, then compare. The
 * comparison is what the roster panel shows too, so a PASS here means the whole
 * pipeline works for that employee.
 *
 * This command is read-mostly: it queues one name write and one query for a
 * single PIN. It never touches other employees.
 */
class ZktecoNameProbe extends Command
{
    protected $signature = 'zkteco:name-probe
        {pin : Employee PIN on the terminal}
        {--device= : Device serial (defaults to the only approved ZKTeco device)}
        {--name= : Name to push (defaults to the stored name of an ERP employee)}
        {--syntax=user : Person-write form to test: user or userinfo (or both)}
        {--timeout=90 : Seconds to wait for the terminal to report back}
        {--dry-run : Show what would be queued without queueing it}';

    protected $description = 'Push one employee name and verify the terminal stored it';

    public function handle(DeviceCommandQueue $queue): int
    {
        $pin = (int) $this->argument('pin');
        if ($pin <= 0) {
            $this->error('A positive PIN is required.');

            return self::FAILURE;
        }

        $syntaxes = $this->resolveSyntaxes();
        if ($syntaxes === null) {
            return self::FAILURE;
        }

        // Both forms: run them in sequence and report which one actually landed.
        // The two writes use the same value and the same PIN, so the comparison
        // is honest — nothing else changes between them.
        if (count($syntaxes) > 1) {
            $results = [];

            foreach ($syntaxes as $syntax) {
                $this->newLine();
                $this->line("=== syntax: {$syntax} ===");
                $results[$syntax] = $this->runProbe($queue, $pin, $syntax);
            }

            $this->newLine();
            $this->line('=== summary ===');

            $applied = [];
            foreach ($results as $syntax => $ok) {
                $this->line(sprintf('%-9s %s', $syntax, $ok ? 'APPLIED' : 'not applied'));
                if ($ok) {
                    $applied[] = $syntax;
                }
            }

            if ($applied === []) {
                $this->error('Neither form changed the name. Do not re-sync the roster yet.');
                $this->line('Report this result before changing anything.');

                return self::FAILURE;
            }

            $this->info('Use --syntax='.$applied[0].' (this form works on this firmware).');

            return self::SUCCESS;
        }

        return $this->runProbe($queue, $pin, $syntaxes[0]) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return list<string>|null
     */
    private function resolveSyntaxes(): ?array
    {
        $raw = strtolower(trim((string) $this->option('syntax')));

        if ($raw === 'both') {
            return ['user', 'userinfo'];
        }

        if (! in_array($raw, ['user', 'userinfo'], true)) {
            $this->error('Unsupported --syntax. Use user, userinfo, or both.');

            return null;
        }

        return [$raw];
    }

    private function runProbe(DeviceCommandQueue $queue, int $pin, string $syntax): bool
    {
        $sn = $this->resolveDeviceSerial();
        if ($sn === null) {
            return false;
        }

        $targetName = $this->resolveTargetName($pin);
        if ($targetName === null) {
            return false;
        }

        $before = ZktecoDeviceUser::query()->where('device_sn', $sn)->where('pin', $pin)->first();

        $this->line("Device:  {$sn}");
        $this->line("PIN:     {$pin}");
        $this->line('Syntax:  '.$syntax);
        $this->line('Before:  '.($before?->name ?? '(not on this terminal)'));
        $this->line("Pushing: {$targetName} (".strlen($targetName).' bytes)');

        if ((bool) $this->option('dry-run')) {
            $this->info('Dry run: would queue one user write and one user query. Nothing changed.');

            return false;
        }

        $queue->queueUserRegistration([
            'device_sn' => $sn,
            'pin' => $pin,
            'employeeId' => $pin,
            'name' => $targetName,
            'write_syntax' => $syntax,
        ]);

        // Ask the terminal to report the user back, so the answer comes from the
        // device rather than from our optimistic local write.
        $beforeQuery = ZktecoDeviceCommand::query()->where('device_sn', $sn)->where('pin', $pin)->max('id') ?? 0;
        $queue->queueUsersQuery($sn);

        $this->line('Waiting for the terminal to report back…');
        $reported = $this->waitForReportedName($sn, $pin, (int) $this->option('timeout'));

        $pending = ZktecoDeviceCommand::query()
            ->where('device_sn', $sn)
            ->where('pin', $pin)
            ->where('id', '>', $beforeQuery)
            ->whereIn('status', ['failed'])
            ->value('result_message');

        if ($reported === null) {
            $this->newLine();
            $this->warn('INCONCLUSIVE: the terminal did not report this user back in time.');
            $this->line('Check that the device is polling Raw Logs, then re-run.');
            $this->line('A queued command failed with: '.($pending ?? '(none)'));
            $this->line('Local sent_name: '.($before?->fresh()?->sent_name ?? '(none)'));

            return false;
        }

        $this->newLine();
        $this->line("Reported: {$reported}");

        if (trim($reported) === trim($targetName)) {
            $this->info('PASS — the terminal stored the name we sent.');

            return true;
        }

        $this->error('FAIL — the terminal kept a different name.');

        return false;
    }

    private function resolveDeviceSerial(): ?string
    {
        $sn = trim((string) $this->option('device'));

        if ($sn !== '') {
            return $sn;
        }

        $serials = AttendanceDevice::query()
            ->where('device_type', 'zkteco')
            ->where('status', 'approved')
            ->pluck('device_sn')
            ->filter()
            ->values();

        if ($serials->count() === 1) {
            return (string) $serials->first();
        }

        $this->error($serials->isEmpty()
            ? 'No approved ZKTeco device found; pass --device=<serial>.'
            : 'More than one ZKTeco device; pass --device=<serial>.');

        return null;
    }

    private function resolveTargetName(int $pin): ?string
    {
        $explicit = trim((string) $this->option('name'));
        if ($explicit !== '') {
            return $explicit;
        }

        $employee = ErpEmployee::query()
            ->where('erp_employee_id', $pin)
            ->orWhere('pin', $pin)
            ->first();

        if ($employee === null) {
            $this->error("No ERP employee matches PIN {$pin}; pass --name=\"First Last (123)\".");

            return null;
        }

        return $employee->deviceDisplayName();
    }

    private function waitForReportedName(string $sn, int $pin, int $timeoutSeconds): ?string
    {
        $deadline = now()->addSeconds(max(10, $timeoutSeconds));
        $original = ZktecoDeviceUser::query()->where('device_sn', $sn)->where('pin', $pin)->value('name');

        while (now()->lessThan($deadline)) {
            sleep(5);

            $row = ZktecoDeviceUser::query()->where('device_sn', $sn)->where('pin', $pin)->first();

            // The import overwrites `name` from the device; `name_confirmed_at`
            // is stamped only when the device echoed exactly what we sent.
            if ($row !== null && $row->name_confirmed_at !== null) {
                return (string) $row->name;
            }

            // A name change away from our optimistic write also means the
            // terminal spoke; report whatever it said.
            if ($row !== null && $row->name !== $original) {
                return (string) $row->name;
            }
        }

        return null;
    }
}
