<?php

namespace App\Services\ZKTeco;

use App\Models\ZktecoAccessEvent;
use App\Models\ZktecoDeviceCommand;
use App\Models\ZktecoDeviceUser;
use App\Models\ZktecoRawLog;
use App\Support\Devices\DeviceSafeName;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DeviceCommandQueue
{
    public const USER_TABLE_QUERY = 'DATA QUERY tablename=user,fielddesc=*,filter=*';

    public const USER_INFO_QUERY = 'DATA QUERY USERINFO';

    public const BIODATA_QUERY = 'DATA QUERY tablename=biodata,fielddesc=*,filter=*';

    public const BIOPHOTO_QUERY = 'DATA QUERY tablename=biophoto,fielddesc=*,filter=*';

    /**
     * Ask the terminal to dump its fingerprint templates (`biodata`) and face
     * photos (`biophoto`). The device answers with a `tabledata` upload named
     * after the table, parsed by ZktecoDeviceUserImportService.
     */
    public function queueBiometricQuery(string $deviceSn, ?int $pin = null): void
    {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '') {
            return;
        }

        $filter = $pin !== null && $pin > 0 ? ',filter=pin='.$pin : '';

        foreach ([
            'DATA QUERY tablename=biodata,fielddesc=*'.$filter,
            'DATA QUERY tablename=biophoto,fielddesc=*'.$filter,
        ] as $command) {
            $this->queueQueryCommand($deviceSn, 'getrequest', $command);
            $this->queueQueryCommand($deviceSn, 'service_control', $command);
        }
    }

    public function queueUserRegistration(array $payload): ZktecoDeviceUser
    {
        $deviceSn = trim((string) $payload['device_sn']);
        $pin = (int) $payload['pin'];

        $this->settleSupersededDeleteCommands($deviceSn, $pin, 'superseded-by-user-registration');

        $user = ZktecoDeviceUser::withTrashed()->firstOrNew([
            'device_sn' => $deviceSn,
            'pin' => $pin,
        ]);

        if ($user->trashed()) {
            $user->restore();
        }

        $user->status = 'active';

        // Store exactly what is sent. The terminal reports back whatever it
        // managed to persist, so a raw display name here would never match the
        // roster import and every sync would re-queue the same rename.
        $user->name = DeviceSafeName::forZkteco((string) $payload['name']);

        // Record the intent separately: `name` above is seeded as an optimistic
        // mirror of the send, and the roster import will later overwrite it with
        // whatever the device reports. Comparing the two is how the panel shows
        // "applied" versus "the terminal kept its old name".
        $user->sent_name = $user->name;
        $user->name_confirmed_at = null;
        $user->employeeId = isset($payload['employeeId']) && is_numeric($payload['employeeId'])
            ? (int) $payload['employeeId']
            : $user->employeeId;
        $user->privilege = (int) ($payload['privilege'] ?? 0);
        $user->card_no = $payload['card_no'] ?? null;
        $user->group_id = (int) ($payload['group_id'] ?? 1);
        $user->disabled = (bool) ($payload['disabled'] ?? false);

        if (array_key_exists('sector_id', $payload) && is_numeric($payload['sector_id'])) {
            $sectorId = (int) $payload['sector_id'];
            if ($sectorId > 0) {
                $user->sector_id = $sectorId;
            }
        }

        if (array_key_exists('device_password', $payload)) {
            $password = trim((string) ($payload['device_password'] ?? ''));
            if ($password !== '') {
                $user->device_password = $password;
            } elseif (! $user->exists) {
                $user->device_password = null;
            }
        }

        if (array_key_exists('face_template', $payload)) {
            $user->face_template = $payload['face_template'];
        }
        if (array_key_exists('fingerprint_template', $payload)) {
            $user->fingerprint_template = $payload['fingerprint_template'];
        }

        $user->save();

        $syntax = isset($payload['write_syntax']) && is_string($payload['write_syntax'])
            ? $payload['write_syntax']
            : null;

        DB::transaction(function () use ($user, $pin, $syntax) {
            // Collapse any still-pending write for this employee first. A rename
            // sweep re-queues every employee, so without this the terminal would
            // receive one DATA UPDATE per run per employee and drain a backlog of
            // stale names instead of the newest one.
            $this->supersedePendingUserSync((string) $user->device_sn, $pin);

            $this->queueCommand($user->device_sn, 'getrequest', $this->buildUserCommand($user, $syntax), $pin);
            $this->queueCommand($user->device_sn, 'service_control', $this->buildUserCommand($user, $syntax), $pin);

            if (! empty($user->face_template)) {
                $this->queueCommand($user->device_sn, 'getrequest', $this->buildFaceCommand($user), $pin);
                $this->queueCommand($user->device_sn, 'service_control', $this->buildFaceCommand($user), $pin);
            }

            if (! empty($user->fingerprint_template)) {
                $this->queueCommand($user->device_sn, 'getrequest', $this->buildFingerprintCommand($user), $pin);
                $this->queueCommand($user->device_sn, 'service_control', $this->buildFingerprintCommand($user), $pin);
            }

            $this->queueUsersQuery($user->device_sn);
        });

        return $user;
    }

    public function queueUserDeletion(ZktecoDeviceUser $user): void
    {
        DB::transaction(function () use ($user) {
            $deleteCommands = $this->buildDeleteUserCommands((int) $user->pin);

            foreach ($deleteCommands as $deleteCommand) {
                $this->queueCommand($user->device_sn, 'getrequest', $deleteCommand, (int) $user->pin);
                $this->queueCommand($user->device_sn, 'service_control', $deleteCommand, (int) $user->pin);
            }
        });
    }

    public function queueUserDeletionAndRemoveFromDatabase(ZktecoDeviceUser $user): void
    {
        DB::transaction(function () use ($user) {
            $this->queueUserDeletion($user);
            $user->status = 'deleted';
            $user->save();
            $user->delete();
        });
    }

    public function hasDeleteCommandsForPin(string $deviceSn, int $pin): bool
    {
        if ($deviceSn === '' || $pin <= 0) {
            return false;
        }

        return ZktecoDeviceCommand::query()
            ->where('device_sn', $deviceSn)
            ->where('pin', $pin)
            ->get()
            ->contains(fn (ZktecoDeviceCommand $command) => $this->isUserDeleteCommand((string) $command->command_template));
    }

    public function queueUsersQuery(string $deviceSn): void
    {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '') {
            return;
        }

        DB::transaction(function () use ($deviceSn) {
            $this->queueUserQueryCommands($deviceSn, force: false);
        });
    }

    public function forceQueueUsersQuery(string $deviceSn): bool
    {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '') {
            return false;
        }

        $queued = 0;

        DB::transaction(function () use ($deviceSn, &$queued) {
            $this->reopenFallbackSentCommands($deviceSn);
            $this->supersedeActiveUserQueryCommands($deviceSn);
            $queued = $this->queueUserQueryCommands($deviceSn, force: true);
        });

        return $queued > 0;
    }

    public function acknowledgeUserQueryOnImport(string $deviceSn, ?int $cmdId = null): void
    {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '') {
            return;
        }

        $query = ZktecoDeviceCommand::query()
            ->where('device_sn', $deviceSn)
            ->where('status', 'sent')
            ->where(function ($builder) {
                $builder->where('command_template', 'like', '%DATA QUERY tablename=user%')
                    ->orWhere('command_template', 'like', '%DATA QUERY USERINFO%');
            });

        if ($cmdId) {
            $query->where('cmd_id', $cmdId);
        }

        $query->update([
            'status' => 'acked',
            'ack_payload' => '[import-received] user data ingested',
            'acknowledged_at' => now(),
        ]);
    }

    public function hasRecentSentUserQuery(string $deviceSn, ?int $withinSeconds = null): bool
    {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '') {
            return false;
        }

        $withinSeconds = $withinSeconds ?? (int) config('zkteco.dashboard.user_import_reconcile_window_seconds', 300);
        $cutoff = now()->subSeconds(max(1, $withinSeconds));

        return ZktecoDeviceCommand::query()
            ->where('device_sn', $deviceSn)
            ->whereIn('status', ['sent', 'acked'])
            ->where(function ($builder) {
                $builder->where('command_template', 'like', '%DATA QUERY tablename=user%')
                    ->orWhere('command_template', 'like', '%DATA QUERY USERINFO%');
            })
            ->where(function ($builder) use ($cutoff) {
                $builder->where('sent_at', '>=', $cutoff)
                    ->orWhere('acknowledged_at', '>=', $cutoff)
                    ->orWhere('created_at', '>=', $cutoff);
            })
            ->exists();
    }

    public function lastUserQueryStatusForDevice(string $deviceSn): ?string
    {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '') {
            return null;
        }

        $command = $this->latestUserQueryCommand($deviceSn, 'getrequest')
            ?? $this->latestUserQueryCommand($deviceSn, 'service_control');

        if (! $command) {
            return null;
        }

        $channel = (string) $command->channel;
        $status = (string) $command->status;

        if ($status === 'pending') {
            return 'queued (awaiting getrequest poll)';
        }

        if (in_array($status, ['sent', 'acked'], true)) {
            $pollEndpoint = $channel === 'service_control' ? '/iclock/service/control' : '/iclock/getrequest';
            $delivered = $command->sent_at && $this->hasEndpointPollAfter($deviceSn, $pollEndpoint, $command->sent_at);

            if (! $delivered) {
                return 'queued (awaiting getrequest poll)';
            }

            return $status.' ('.$channel.')';
        }

        return $status.' ('.$channel.')';
    }

    public function reopenFallbackSentCommands(string $deviceSn): int
    {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '') {
            return 0;
        }

        $commands = ZktecoDeviceCommand::query()
            ->where('device_sn', $deviceSn)
            ->where('channel', 'getrequest')
            ->where('status', 'sent')
            ->whereNotNull('sent_at')
            ->where(function ($builder) {
                $builder->where('command_template', 'like', '%DATA QUERY tablename=user%')
                    ->orWhere('command_template', 'like', '%DATA QUERY USERINFO%');
            })
            ->get();

        $reopened = 0;

        foreach ($commands as $command) {
            if ($this->hasEndpointPollAfter($deviceSn, '/iclock/getrequest', $command->sent_at)) {
                continue;
            }

            $command->update([
                'status' => 'pending',
                'cmd_id' => null,
                'sent_at' => null,
            ]);
            $reopened++;
        }

        return $reopened;
    }

    public function hasPendingUserQuery(string $deviceSn): bool
    {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '') {
            return false;
        }

        return ZktecoDeviceCommand::query()
            ->where('device_sn', $deviceSn)
            ->where('status', 'pending')
            ->where(function ($builder) {
                $builder->where('command_template', 'like', '%DATA QUERY tablename=user%')
                    ->orWhere('command_template', 'like', '%DATA QUERY USERINFO%');
            })
            ->exists();
    }

    public function hasRecentCommandChannelPoll(string $deviceSn, ?int $withinSeconds = null): bool
    {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '') {
            return false;
        }

        $withinSeconds = $withinSeconds ?? (int) config('zkteco.command_poll_fallback_seconds', 90);
        $cutoff = now()->subSeconds(max(1, $withinSeconds));

        return ZktecoRawLog::query()
            ->where('device_sn', $deviceSn)
            ->where('method', 'GET')
            ->where('created_at', '>=', $cutoff)
            ->where(function ($query) {
                $query->where('endpoint', '/iclock/getrequest')
                    ->orWhere('endpoint', '/iclock/service/control');
            })
            ->exists();
    }

    public function shouldSkipTransactionAutoQueue(string $deviceSn): bool
    {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '') {
            return false;
        }

        if ($this->hasPendingUserQuery($deviceSn)) {
            return true;
        }

        $window = (int) config('zkteco.dashboard.user_import_reconcile_window_seconds', 300);

        return $this->hasRecentSentUserQuery($deviceSn, $window);
    }

    /**
     * @return array<int, string>
     */
    public function deliverPendingCommandsForPoll(string $deviceSn, string $channel, int $limit = 3): array
    {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '' || $limit <= 0) {
            return [];
        }

        // A poll is the only moment this device is known to be alive, so it is
        // the right place to bound the outbox: writes it never collected stop
        // counting as pending instead of accumulating without limit.
        $this->expireStaleUserSyncCommands($deviceSn);

        $commands = ZktecoDeviceCommand::query()
            ->where('device_sn', $deviceSn)
            ->where('channel', $channel)
            ->where('status', 'pending')
            ->orderByRaw($this->userQueryPriorityOrderSql())
            ->orderBy('id')
            ->limit($limit)
            ->get();

        return $this->markCommandsSent($commands);
    }

    /**
     * Deliver pending user-query commands via ping/cdata when device skips getrequest.
     *
     * @return array<int, string>
     */
    public function deliverFallbackCommandsForPoll(string $deviceSn, int $limit = 3): array
    {
        if (! config('zkteco.command_poll_fallback_enabled', true)) {
            return [];
        }

        $deviceSn = trim($deviceSn);
        if ($deviceSn === '' || ! $this->hasPendingUserQuery($deviceSn)) {
            return [];
        }

        if ($this->hasRecentCommandChannelPoll($deviceSn)) {
            return [];
        }

        $lines = $this->deliverPendingCommandsForPoll($deviceSn, 'getrequest', $limit);

        if (count($lines) < $limit) {
            $remaining = $limit - count($lines);
            $more = $this->deliverPendingCommandsForPoll($deviceSn, 'service_control', $remaining);
            $lines = array_merge($lines, $more);
        }

        return $lines;
    }

    public function queueTransactionsQuery(string $deviceSn): void
    {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '') {
            return;
        }

        DB::transaction(function () use ($deviceSn) {
            $query = 'DATA QUERY tablename=transaction,fielddesc=*,filter=*';
            $this->queueQueryCommand($deviceSn, 'getrequest', $query);
        });
    }

    public function queueUsersQueryIfStale(string $deviceSn, ?int $cooldownSeconds = null): void
    {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '') {
            return;
        }

        if (! config('zkteco.dashboard.auto_queue_user_queries', false)) {
            return;
        }

        $cooldownSeconds = $cooldownSeconds ?? (int) config('zkteco.dashboard.user_query_cooldown_seconds', 3600);

        $cutoff = now()->subSeconds(max(1, $cooldownSeconds));

        if (! $this->hasRecentQueryCommand($deviceSn, self::USER_TABLE_QUERY, $cutoff)) {
            $this->queueUsersQuery($deviceSn);
        }
    }

    public function queueTransactionsQueryIfRtlogStale(
        string $deviceSn,
        ?int $rtlogStaleSeconds = null,
        ?int $cooldownSeconds = null
    ): void {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '') {
            return;
        }

        $rtlogStaleSeconds = $rtlogStaleSeconds ?? (int) config('zkteco.dashboard.transaction_query_stale_seconds', 300);
        $cooldownSeconds = $cooldownSeconds ?? (int) config('zkteco.dashboard.transaction_query_cooldown_seconds', 900);
        $recentActivityCutoff = now()->subSeconds(max(1, $rtlogStaleSeconds));

        $hasRecentCredentialRtlog = ZktecoAccessEvent::query()
            ->where('device_sn', $deviceSn)
            ->where('source', 'rtlog')
            ->where('event_category', 'access')
            ->whereNotNull('pin')
            ->where('pin', '>', 0)
            ->where('event_time', '>=', $recentActivityCutoff)
            ->exists();

        $hasRecentTransactionUpload = ZktecoRawLog::query()
            ->where('device_sn', $deviceSn)
            ->where('endpoint', '/iclock/querydata')
            ->where('method', 'POST')
            ->where('ip', '!=', '127.0.0.1')
            ->where('created_at', '>=', $recentActivityCutoff)
            ->where(function ($query) {
                $tableNameExpression = $this->jsonTextExtractSql('query_params', 'tablename');

                $query
                    ->whereRaw("{$tableNameExpression} = 'transaction'")
                    ->orWhere(function ($inner) {
                        $tableNameExpression = $this->jsonTextExtractSql('query_params', 'tablename');
                        $typeExpression = $this->jsonTextExtractSql('query_params', 'type');

                        $inner
                            ->whereRaw("{$typeExpression} = 'tabledata'")
                            ->whereRaw("{$tableNameExpression} = 'transaction'");
                    });
            })
            ->exists();

        if ($hasRecentCredentialRtlog || $hasRecentTransactionUpload) {
            return;
        }

        $cutoff = now()->subSeconds(max(1, $cooldownSeconds));

        if (! $this->hasRecentQueryCommand($deviceSn, 'DATA QUERY tablename=transaction,fielddesc=*,filter=*', $cutoff)) {
            $this->queueTransactionsQuery($deviceSn);
        }
    }

    public function pullPendingCommands(string $deviceSn, string $channel, int $limit = 3): array
    {
        return $this->deliverPendingCommandsForPoll($deviceSn, $channel, $limit);
    }

    public function markAcknowledgedPayload(string $rawPayload): void
    {
        $acknowledgements = $this->parseAcknowledgementPayload($rawPayload);

        if (empty($acknowledgements)) {
            return;
        }

        foreach ($acknowledgements as $acknowledgement) {
            $this->markAcknowledgedResult(
                (int) $acknowledgement['cmd_id'],
                (bool) $acknowledgement['is_success'],
                (string) $acknowledgement['payload']
            );
        }
    }

    private function markAcknowledgedResult(int $cmdId, bool $isSuccess, string $rawPayload): void
    {
        if (! $cmdId) {
            return;
        }

        ZktecoDeviceCommand::query()
            ->where('cmd_id', $cmdId)
            ->where('status', 'sent')
            ->update([
                'status' => $isSuccess ? 'acked' : 'failed',
                'ack_payload' => $rawPayload,
                'acknowledged_at' => now(),
            ]);

        $processedCommands = ZktecoDeviceCommand::query()
            ->where('cmd_id', $cmdId)
            ->whereIn('status', ['acked', 'failed'])
            ->get();

        $devicesToReconcile = $processedCommands
            ->filter(function ($command) {
                $template = (string) $command->command_template;
                return str_contains($template, 'DATA UPDATE user') || $this->isUserDeleteCommand($template);
            })
            ->pluck('device_sn')
            ->filter(fn ($sn) => is_string($sn) && trim($sn) !== '')
            ->unique()
            ->values();

        if (! $isSuccess) {
            foreach ($devicesToReconcile as $deviceSn) {
                $this->queueUsersQuery((string) $deviceSn);
            }
            return;
        }

        $ackedCommands = $processedCommands->where('status', 'acked');

        foreach ($ackedCommands as $ackedCommand) {
            ZktecoDeviceCommand::query()
                ->where('device_sn', $ackedCommand->device_sn)
                ->where('pin', $ackedCommand->pin)
                ->where('command_template', $ackedCommand->command_template)
                ->where('id', '!=', $ackedCommand->id)
                ->whereIn('status', ['pending', 'sent'])
                ->update([
                    'status' => 'acked',
                    'ack_payload' => '[cross-channel-acked] ' . $rawPayload,
                    'acknowledged_at' => now(),
                ]);

            if ($this->isUserDeleteCommand((string) $ackedCommand->command_template)) {
                $this->settleRelatedDeleteCommands(
                    (string) $ackedCommand->device_sn,
                    (int) $ackedCommand->pin,
                    $rawPayload
                );
                $this->queueUsersQuery((string) $ackedCommand->device_sn);
            }
        }

        foreach ($devicesToReconcile as $deviceSn) {
            $this->queueUsersQuery((string) $deviceSn);
        }
    }

    /**
     * Get all commands for a specific user on a device, with enriched metadata.
     */
    public function getCommandsForUser(string $deviceSn, int $pin): Collection
    {
        return ZktecoDeviceCommand::where('device_sn', $deviceSn)
            ->where('pin', $pin)
            ->orderBy('id')
            ->get()
            ->map(function ($cmd) {
                return [
                    'id' => $cmd->id,
                    'channel' => $cmd->channel,
                    'command' => $this->summarizeCommand($cmd->command_template),
                    'type' => $this->classifyCommand($cmd->command_template),
                    'cmd_id' => $cmd->cmd_id,
                    'status' => $cmd->status,
                    'sent_at' => $cmd->sent_at?->toDateTimeString(),
                    'acknowledged_at' => $cmd->acknowledged_at?->toDateTimeString(),
                    'created_at' => $cmd->created_at->toDateTimeString(),
                ];
            });
    }

    private function queueCommand(string $deviceSn, string $channel, string $commandBody, ?int $pin = null): void
    {
        ZktecoDeviceCommand::create([
            'device_sn' => $deviceSn,
            'pin' => $pin,
            'channel' => $channel,
            'command_template' => 'C:{CMDID}:' . $commandBody,
            'status' => 'pending',
        ]);
    }

    private function queueQueryCommand(string $deviceSn, string $channel, string $commandBody): void
    {
        $this->expireStaleActiveCommands($deviceSn, $channel, $commandBody);

        if ($this->hasActiveCommand($deviceSn, $channel, $commandBody)) {
            return;
        }

        $this->queueCommand($deviceSn, $channel, $commandBody, null);
    }

    private function buildUserCommand(ZktecoDeviceUser $user, ?string $syntax = null): string
    {
        $name = $this->sanitizeTabValue(DeviceSafeName::forZkteco((string) $user->name));
        $card = $this->sanitizeTabValue((string) ($user->card_no ?? ''));
        $password = trim((string) ($user->device_password ?? ''));
        $passwordSegment = $password !== ''
            ? "\tPassword=" . $this->sanitizeTabValue($password)
            : '';

        // ZKTeco documents USERINFO as the person-record form, but this firmware
        // family accepts "user" for most operations. Which one a given terminal
        // honours decides whether a rename lands at all, so the form is
        // selectable and settled by `zkteco:name-probe`, never by guessing.
        $syntax = $syntax ?? (string) config('zkteco.user_write_syntax', 'user');

        if (strtolower($syntax) === 'userinfo') {
            return "DATA UPDATE USERINFO\tPIN={$user->pin}\tName={$name}\tPri={$user->privilege}\tCard={$card}{$passwordSegment}";
        }

        return "DATA UPDATE user\tPin={$user->pin}\tName={$name}\tPrivilege={$user->privilege}\tCardNo={$card}{$passwordSegment}\tGroup={$user->group_id}\tDisable=" . ($user->disabled ? '1' : '0');
    }

    private function buildFaceCommand(ZktecoDeviceUser $user): string
    {
        $face = $this->sanitizeTabValue((string) $user->face_template);

        return "DATA UPDATE biophoto\tPin={$user->pin}\tContent={$face}";
    }

    private function buildFingerprintCommand(ZktecoDeviceUser $user): string
    {
        $template = $this->sanitizeTabValue((string) $user->fingerprint_template);

        return "DATA UPDATE biodata\tPin={$user->pin}\tFingerID=0\tTemplate={$template}";
    }

    private function buildDeleteUserCommands(int $pin): array
    {
        return [
            "DATA DELETE tablename=user,filter=pin={$pin}",
            "DATA DELETE tablename=user,filter=Pin={$pin}",
            "DATA DELETE user\tPin={$pin}",
            "DELETE USER\tPin={$pin}",
            "DeleteUser\tPin={$pin}",
        ];
    }

    private function sanitizeTabValue(string $value): string
    {
        return trim(str_replace(["\t", "\r", "\n"], ' ', $value));
    }

    private function parseAcknowledgementPayload(string $rawPayload): array
    {
        $payload = trim($rawPayload);
        if ($payload === '') {
            return [];
        }

        $results = [];
        $lines = preg_split('/\r?\n/', $payload) ?: [];

        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ($line === '') {
                continue;
            }

            if (! preg_match('/(?:^|[&\s])ID=(\d+)/i', $line, $idMatch)) {
                continue;
            }

            preg_match('/(?:^|[&\s])Return=(-?\d+)/i', $line, $returnMatch);
            preg_match('/(?:^|[&\s])CMD=([^\r\n]+)/i', $line, $commandMatch);

            $returnCode = isset($returnMatch[1]) ? (int) $returnMatch[1] : null;
            $commandName = strtoupper(trim((string) ($commandMatch[1] ?? '')));

            $results[] = [
                'cmd_id' => (int) $idMatch[1],
                'is_success' => $this->isSuccessfulAcknowledgement($commandName, $returnCode),
                'payload' => $line,
            ];
        }

        return $results;
    }

    private function isSuccessfulAcknowledgement(string $commandName, ?int $returnCode): bool
    {
        if ($returnCode === null) {
            return false;
        }

        if ($commandName === 'DATA QUERY') {
            return $returnCode >= 0;
        }

        return $returnCode === 0;
    }

    private function nextCmdId(int $commandRowId): int
    {
        $timeComponent = (int) now()->format('His');
        $suffix = $commandRowId % 1000;

        return ($timeComponent * 1000) + $suffix;
    }

    private function summarizeCommand(string $template): string
    {
        $cmd = preg_replace('/^C:\{CMDID\}:/', '', $template);
        if (strlen($cmd) > 100) {
            return substr($cmd, 0, 100) . '…';
        }
        return $cmd;
    }

    private function classifyCommand(string $template): string
    {
        if (str_contains($template, 'DATA UPDATE user')) return 'user_sync';
        if (str_contains($template, 'DATA QUERY tablename=user')) return 'user_query';
        if (str_contains($template, 'DATA QUERY USERINFO')) return 'user_query';
        if (str_contains($template, 'DATA QUERY tablename=transaction')) return 'transaction_query';
        if (str_contains($template, 'DATA UPDATE biophoto')) return 'face_push';
        if (str_contains($template, 'DATA UPDATE biodata')) return 'fingerprint_push';
        if ($this->isUserDeleteCommand($template)) return 'user_delete';
        return 'other';
    }

    private function hasRecentQueryCommand(string $deviceSn, string $commandBody, $cutoff): bool
    {
        return ZktecoDeviceCommand::query()
            ->where('device_sn', $deviceSn)
            ->where('command_template', 'like', '%' . $commandBody . '%')
            ->where(function ($query) use ($cutoff) {
                $query->where('created_at', '>=', $cutoff)
                    ->orWhere('sent_at', '>=', $cutoff)
                    ->orWhere('acknowledged_at', '>=', $cutoff);
            })
            ->exists();
    }

    /**
     * Drop still-pending user writes for one employee so only the newest name
     * reaches the terminal. Query commands are deduped by hasActiveCommand();
     * user writes had no such guard, so a rename sweep stacked one per run.
     */
    private function supersedePendingUserSync(string $deviceSn, int $pin): void
    {
        ZktecoDeviceCommand::query()
            ->where('device_sn', $deviceSn)
            ->where('pin', $pin)
            ->where('status', 'pending')
            ->where(function ($builder): void {
                $builder->where('command_template', 'like', 'C:{CMDID}:DATA UPDATE user%')
                    ->orWhere('command_template', 'like', 'C:{CMDID}:DATA UPDATE biophoto%')
                    ->orWhere('command_template', 'like', 'C:{CMDID}:DATA UPDATE biodata%');
            })
            ->update([
                'status' => 'failed',
                'ack_payload' => '[superseded-by-newer-write]',
                'acknowledged_at' => now(),
            ]);
    }

    /**
     * Expire user writes the terminal never collected. Query commands already
     * expire; without the same bound for DATA UPDATE, a device that stops
     * polling keeps thousands of stale writes "pending" forever and the backlog
     * counter never recovers.
     *
     * @return int rows expired
     */
    public function expireStaleUserSyncCommands(string $deviceSn, ?int $ttlMinutes = null): int
    {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '') {
            return 0;
        }

        $ttl = max(1, $ttlMinutes ?? (int) config('zkteco.dashboard.user_sync_expire_minutes', 60));

        return ZktecoDeviceCommand::query()
            ->where('device_sn', $deviceSn)
            ->whereIn('status', ['pending', 'sent'])
            ->where(function ($builder): void {
                $builder->where('command_template', 'like', 'C:{CMDID}:DATA UPDATE user%')
                    ->orWhere('command_template', 'like', 'C:{CMDID}:DATA UPDATE biophoto%')
                    ->orWhere('command_template', 'like', 'C:{CMDID}:DATA UPDATE biodata%');
            })
            ->where('created_at', '<', now()->subMinutes($ttl))
            ->update([
                'status' => 'failed',
                'ack_payload' => '[expired-not-delivered] user write timed out',
                'acknowledged_at' => now(),
            ]);
    }

    private function hasActiveCommand(string $deviceSn, string $channel, string $commandBody): bool
    {
        return ZktecoDeviceCommand::query()
            ->where('device_sn', $deviceSn)
            ->where('channel', $channel)
            ->where('command_template', 'C:{CMDID}:' . $commandBody)
            ->whereIn('status', ['pending', 'sent'])
            ->exists();
    }

    private function expireStaleActiveCommands(string $deviceSn, string $channel, string $commandBody): void
    {
        $expireAfterSeconds = (int) config('zkteco.dashboard.query_command_expire_seconds', 120);
        $cutoff = now()->subSeconds(max(1, $expireAfterSeconds));

        ZktecoDeviceCommand::query()
            ->where('device_sn', $deviceSn)
            ->where('channel', $channel)
            ->where('command_template', 'C:{CMDID}:' . $commandBody)
            ->whereIn('status', ['pending', 'sent'])
            ->where(function ($query) use ($cutoff) {
                $query->where(function ($inner) use ($cutoff) {
                    $inner->where('status', 'pending')
                        ->where('created_at', '<', $cutoff);
                })->orWhere(function ($inner) use ($cutoff) {
                    $inner->where('status', 'sent')
                        ->where(function ($sentQuery) use ($cutoff) {
                            $sentQuery->where('sent_at', '<', $cutoff)
                                ->orWhere(function ($fallback) use ($cutoff) {
                                    $fallback->whereNull('sent_at')
                                        ->where('created_at', '<', $cutoff);
                                });
                        });
                });
            })
            ->get()
            ->each(function (ZktecoDeviceCommand $command) {
                $reason = $command->status === 'sent'
                    ? '[expired-no-ack] query command timed out'
                    : '[expired-unsent] query command timed out';

                $command->update([
                    'status' => 'failed',
                    'ack_payload' => $reason,
                    'acknowledged_at' => now(),
                ]);
            });
    }

    private function settleSupersededDeleteCommands(string $deviceSn, int $pin, string $reason): void
    {
        if ($deviceSn === '' || $pin <= 0) {
            return;
        }

        $this->settleRelatedDeleteCommands($deviceSn, $pin, $reason, ['pending', 'sent', 'failed']);
    }

    private function settleRelatedDeleteCommands(string $deviceSn, int $pin, string $payload, array $statuses = ['pending', 'sent']): void
    {
        if ($deviceSn === '' || $pin <= 0) {
            return;
        }

        ZktecoDeviceCommand::query()
            ->where('device_sn', $deviceSn)
            ->where('pin', $pin)
            ->whereIn('status', $statuses)
            ->get()
            ->filter(fn ($command) => $this->isUserDeleteCommand((string) $command->command_template))
            ->each(function (ZktecoDeviceCommand $command) use ($payload) {
                $command->update([
                    'status' => 'acked',
                    'ack_payload' => '[delete-settled] ' . $payload,
                    'acknowledged_at' => now(),
                ]);
            });
    }

    private function isUserDeleteCommand(string $template): bool
    {
        $needleSet = [
            'DATA DELETE tablename=user',
            'DATA DELETE user',
            'DELETE USER',
            'DeleteUser',
        ];

        foreach ($needleSet as $needle) {
            if (str_contains($template, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function queueUserQueryCommands(string $deviceSn, bool $force): int
    {
        $commands = [self::USER_TABLE_QUERY];

        if (config('zkteco.dashboard.user_sync_include_userinfo_query', true)) {
            $commands[] = self::USER_INFO_QUERY;
        }

        $queued = 0;

        foreach ($commands as $commandBody) {
            foreach (['getrequest', 'service_control'] as $channel) {
                if ($force) {
                    $this->queueCommand($deviceSn, $channel, $commandBody, null);
                    $queued++;
                } else {
                    $this->queueQueryCommand($deviceSn, $channel, $commandBody);
                    $queued++;
                }
            }
        }

        return $queued;
    }

    private function supersedeActiveUserQueryCommands(string $deviceSn): void
    {
        ZktecoDeviceCommand::query()
            ->where('device_sn', $deviceSn)
            ->whereIn('status', ['pending', 'sent'])
            ->where(function ($builder) {
                $builder->where('command_template', 'like', '%DATA QUERY tablename=user%')
                    ->orWhere('command_template', 'like', '%DATA QUERY USERINFO%');
            })
            ->update([
                'status' => 'failed',
                'ack_payload' => '[superseded-by-manual-sync]',
                'acknowledged_at' => now(),
            ]);
    }

    private function jsonTextExtractSql(string $column, string $key): string
    {
        $driver = DB::connection()->getDriverName();

        return match ($driver) {
            'pgsql' => "({$column}->>'{$key}')",
            'sqlite' => "json_extract({$column}, '$.{$key}')",
            default => "JSON_UNQUOTE(JSON_EXTRACT({$column}, '$.{$key}'))",
        };
    }

    private function latestUserQueryCommand(string $deviceSn, string $channel): ?ZktecoDeviceCommand
    {
        return ZktecoDeviceCommand::query()
            ->where('device_sn', $deviceSn)
            ->where('channel', $channel)
            ->where(function ($builder) {
                $builder->where('command_template', 'like', '%DATA QUERY tablename=user%')
                    ->orWhere('command_template', 'like', '%DATA QUERY USERINFO%');
            })
            ->latest()
            ->first();
    }

    private function hasEndpointPollAfter(string $deviceSn, string $endpoint, $since): bool
    {
        return ZktecoRawLog::query()
            ->where('device_sn', $deviceSn)
            ->where('endpoint', $endpoint)
            ->where('method', 'GET')
            ->where('created_at', '>=', $since)
            ->exists();
    }

    private function latestUserQueryStatusOnChannel(string $deviceSn, string $channel): ?string
    {
        $status = ZktecoDeviceCommand::query()
            ->where('device_sn', $deviceSn)
            ->where('channel', $channel)
            ->where(function ($builder) {
                $builder->where('command_template', 'like', '%DATA QUERY tablename=user%')
                    ->orWhere('command_template', 'like', '%DATA QUERY USERINFO%');
            })
            ->latest()
            ->value('status');

        return is_string($status) ? $status : null;
    }

    private function userQueryPriorityOrderSql(): string
    {
        $driver = DB::connection()->getDriverName();

        $userCase = "CASE WHEN command_template LIKE '%DATA QUERY tablename=user%' OR command_template LIKE '%DATA QUERY USERINFO%' THEN 0 ELSE 1 END";

        return match ($driver) {
            'sqlite' => $userCase,
            default => $userCase,
        };
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ZktecoDeviceCommand>  $commands
     * @return array<int, string>
     */
    private function markCommandsSent(Collection $commands): array
    {
        $lines = [];

        foreach ($commands as $command) {
            $cmdId = $this->nextCmdId((int) $command->id);
            $line = str_replace('{CMDID}', (string) $cmdId, $command->command_template);

            $command->update([
                'cmd_id' => $cmdId,
                'status' => 'sent',
                'sent_at' => now(),
            ]);

            $lines[] = $line;
        }

        return $lines;
    }
}
