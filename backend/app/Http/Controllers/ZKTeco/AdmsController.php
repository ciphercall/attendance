<?php

namespace App\Http\Controllers\ZKTeco;

use App\Http\Controllers\Controller;
use App\Models\ZktecoAccessEvent;
use App\Models\ZktecoDeviceCommand;
use App\Models\ZktecoRawLog;
use App\Services\ZKTeco\AttendanceRepairGate;
use App\Services\ZKTeco\DeviceCommandQueue;
use App\Services\ZKTeco\ZktecoAnalyticsIngestionService;
use App\Services\ZKTeco\ZktecoDeviceUserImportService;
use App\Services\ZKTeco\ZktecoRawLogLifecycleService;
use App\Support\Zkteco\AdmsPlainResponse;
use App\Support\Zkteco\ZktecoDeviceSession;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class AdmsController extends Controller
{
    private $commandQueue;

    private $analyticsIngestionService;

    private $deviceUserImportService;

    private $rawLogLifecycle;

    public function __construct(
        DeviceCommandQueue $commandQueue,
        ZktecoAnalyticsIngestionService $analyticsIngestionService,
        ZktecoDeviceUserImportService $deviceUserImportService,
        ZktecoRawLogLifecycleService $rawLogLifecycle
    ) {
        $this->commandQueue = $commandQueue;
        $this->analyticsIngestionService = $analyticsIngestionService;
        $this->deviceUserImportService = $deviceUserImportService;
        $this->rawLogLifecycle = $rawLogLifecycle;
    }

    /**
     * Monotonically incrementing command ID for Security PUSH protocol.
     * In production, persist this in DB/cache. For now, use timestamp-based IDs.
     */
    private function nextCmdId(): int
    {
        return (int) (microtime(true) * 10) % 100000;
    }

    /**
     * @return array<string, string>
     */
    private function sessionCookieHeaders(Request $request, string $sn): array
    {
        if ($sn === 'UNKNOWN') {
            return [];
        }

        return ['Set-Cookie' => ZktecoDeviceSession::cookieHeader($request, $sn)];
    }

    /**
     * @param  array<string, string>  $extraHeaders
     */
    private function plain(string $body, array $extraHeaders = [], ?Request $request = null): Response
    {
        return AdmsPlainResponse::make($body, 200, $extraHeaders, $request?->header('Accept'));
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Section 7.1 — Initialize Information Interaction
    //  GET /iclock/cdata?SN=...&options=all&pushver=...
    //  → If device is NOT registered: respond "OK"
    //  → If device IS registered: respond with registry=ok + config params
    //
    //  Section 10 — Upload
    //  POST /iclock/cdata?SN=...&table=rtlog|rtstate|tabledata|options
    // ─────────────────────────────────────────────────────────────────────────
    public function cdata(Request $request)
    {
        $rawLog = $this->rawLogLifecycle->record($request, '/iclock/cdata');

        if ($request->isMethod('get')) {
            return $this->handleCdataGet($request);
        }

        // POST — device is uploading data
        try {
            return $this->handleCdataPost($request, $rawLog);
        } catch (\Throwable $e) {
            // Last resort. A 5xx is the one response that guarantees the terminal
            // retries the same batch forever, so an unexpected failure is logged
            // and acknowledged. Safe because the raw body was recorded above and
            // is only purged after a successful ingest, so it can be replayed.
            $sn = (string) ($request->query('SN') ?? $request->query('sn') ?? 'UNKNOWN');

            Log::error('zkteco.cdata_unhandled_exception', [
                'device_sn' => $sn,
                'table' => $request->query('table'),
                'tablename' => $request->query('tablename'),
                'raw_log_id' => $rawLog?->id,
                'error' => $e->getMessage(),
            ]);

            return $this->plain('OK', $this->sessionCookieHeaders($request, $sn), $request);
        }
    }

    /**
     * GET /iclock/cdata — Initialization exchange (Section 7.1).
     *
     * Per the Security PUSH Communication Protocol doc:
     * - If device is registered, return "registry=ok", RegistryCode, and config params.
     * - If device is NOT registered, return "OK" so device proceeds to POST /iclock/registry.
     *
     * We always treat the device as "registered" and return full config so the
     * device can immediately start uploading data and polling getrequest.
     */
    private function handleCdataGet(Request $request)
    {
        $sn = (string) ($request->query('SN') ?? $request->query('sn') ?? 'UNKNOWN');
        $pushver = (string) ($request->query('pushver') ?? '');

        Log::info('ZKTeco: GET /iclock/cdata (init)', [
            'device_sn' => $sn,
            'pushver' => $pushver,
            'all_query' => $request->query(),
        ]);

        $lines = $this->buildCdataInitLines($request, $sn);
        $body = implode("\r\n", $lines)."\r\n";

        Log::info('ZKTeco: sending init response (registered)', [
            'device_sn' => $sn,
            'line_count' => count($lines),
        ]);

        return $this->plain($body, array_merge([
            'Date' => gmdate('D, d M Y H:i:s').' GMT',
        ], $this->sessionCookieHeaders($request, $sn)), $request);
    }

    /**
     * Warn loudly when the device is being told NOT to upload attendance.
     * "Transaction" in TransTables is what carries punches; if it is missing
     * the device only syncs users and attendance silently stops.
     */
    private function warnIfTransactionUploadDisabled(string $sn): void
    {
        $transTables = (string) config('zkteco.iclock.init_options.TransTables', '');

        if (stripos($transTables, 'Transaction') === false) {
            Log::warning('ZKTeco: TransTables excludes "Transaction" - device will NOT upload attendance (set ZKTECO_TRANS_TABLES="User Transaction")', [
                'device_sn' => $sn,
                'trans_tables' => $transTables,
            ]);
        }
    }

    /**
     * @return array<int, string>
     */
    private function buildCdataInitLines(Request $request, string $sn): array
    {
        $this->warnIfTransactionUploadDisabled($sn);

        $registryCode = ZktecoDeviceSession::registryCode($sn);
        $sessionId = ZktecoDeviceSession::sessionId($sn);

        $lines = [
            'registry=ok',
            "RegistryCode={$registryCode}",
        ];

        foreach (config('zkteco.iclock.init_options', []) as $key => $value) {
            $lines[] = "{$key}={$value}";
        }

        $lines[] = "SessionID={$sessionId}";

        if ((string) $request->query('PushOptionsFlag') === '1') {
            $pushOptions = (string) config('zkteco.iclock.push_options', '');
            if ($pushOptions !== '') {
                $lines[] = "PushOptions={$pushOptions}";
            }
        }

        return $lines;
    }

    /**
     * @return array<int, string>
     */
    private function buildPushConfigLines(string $sn, Request $request): array
    {
        $this->warnIfTransactionUploadDisabled($sn);

        $sessionId = ZktecoDeviceSession::sessionId($sn);

        $lines = [
            'ServerVersion='.(config('zkteco.iclock.init_options.ServerVersion') ?? '3.0.1'),
            'ServerName='.(config('zkteco.iclock.init_options.ServerName') ?? 'LaravelADMS'),
            'PushVersion=3.1.2',
        ];

        foreach (config('zkteco.iclock.init_options', []) as $key => $value) {
            if (in_array($key, ['ServerVersion', 'ServerName', 'PushProtVer'], true)) {
                continue;
            }
            $lines[] = "{$key}={$value}";
        }

        $lines[] = "SessionID={$sessionId}";

        if ((string) $request->query('PushOptionsFlag') === '1') {
            $pushOptions = (string) config('zkteco.iclock.push_options', '');
            if ($pushOptions !== '') {
                $lines[] = "PushOptions={$pushOptions}";
            }
        }

        return $lines;
    }

    /**
     * POST /iclock/cdata — Device uploads data (Sections 10.2–10.12).
     *
     * Tables: rtlog, rtstate, tabledata (user, biophoto, biodata, userpic, etc.), options.
     * Response format depends on the table type.
     */
    private function handleCdataPost(Request $request, ?ZktecoRawLog $rawLog = null)
    {
        $sn = (string) ($request->query('SN') ?? $request->query('sn') ?? 'UNKNOWN');
        $table = strtolower((string) ($request->query('table') ?? ''));
        $tablename = strtolower((string) ($request->query('tablename') ?? ''));
        $count = (string) ($request->query('count') ?? '');
        $body = $request->getContent();

        Log::info('ZKTeco: POST /iclock/cdata data upload', [
            'device_sn' => $sn,
            'table' => $table,
            'tablename' => $tablename,
            'count' => $count,
            'body_length' => strlen($body),
            'body_preview' => substr($body, 0, 500),
        ]);

        if ($sn !== 'UNKNOWN') {
            ZktecoDeviceSession::resolveTokenFromRequest($request, $sn);
        }

        $synced = 0;
        $removed = 0;
        $userRows = [];
        $ingestedEvents = 0;
        $ingestedStatuses = 0;
        $ingestedTransactions = 0;
        $isUserTabledata = $table === 'tabledata' && in_array($tablename, ['user', ''], true) && $this->looksLikeUserTabledata($body);
        $isBiometricTabledata = $table === 'tabledata' && in_array($tablename, ['biodata', 'biophoto'], true) && $body !== '';
        $isUserInfoTable = in_array($table, ['userinfo', ''], true) && $this->looksLikeUserInfoPayload($body);

        if ($isUserTabledata && $sn !== 'UNKNOWN' && $body !== '') {
            $synced = $this->deviceUserImportService->upsertFromTabledata($sn, $body);
            $userRows = $this->deviceUserImportService->parseUserTabledata($body);
            if ($synced > 0) {
                Log::info('ZKTeco: cdata user sync upserted', [
                    'device_sn' => $sn,
                    'count' => $synced,
                ]);
            }
        } elseif ($isBiometricTabledata && $sn !== 'UNKNOWN' && $body !== '') {
            // Response to queueBiometricQuery(): the terminal dumps its fingerprint
            // templates (biodata) or face photos (biophoto).
            $biometricRows = $this->deviceUserImportService->parseBiometricTabledata($body);
            $synced = $this->deviceUserImportService->ingestBiometricRows($sn, $tablename, $biometricRows);

            // Harvest outcome, always: a firmware that serves nothing (empty
            // dump) used to be acked silently, which is exactly how "faces are
            // not syncing" stayed undiagnosable. The reason names the failing
            // layer — no rows served, rows without a template field, or store
            // validation rejecting every row.
            $harvestReason = $synced > 0
                ? 'stored'
                : ($biometricRows === [] ? 'no-rows-served' : 'rows-without-template');
            Log::info('ZKTeco: cdata biometric harvest outcome', [
                'device_sn' => $sn,
                'tablename' => $tablename,
                'rows' => count($biometricRows),
                'stored' => $synced,
                'reason' => $harvestReason,
            ]);

            if ($synced > 0) {
                Log::info('ZKTeco: cdata biometric templates harvested', [
                    'device_sn' => $sn,
                    'tablename' => $tablename,
                    'count' => $synced,
                ]);
            }
        } elseif ($isUserInfoTable && $sn !== 'UNKNOWN' && $body !== '') {
            $synced = $this->deviceUserImportService->upsertFromUserInfo($sn, $body);
            $userRows = $this->deviceUserImportService->parseUserInfoPayload($body);
            if ($synced > 0) {
                Log::info('ZKTeco: cdata USERINFO sync upserted', [
                    'device_sn' => $sn,
                    'count' => $synced,
                ]);
            }
        } elseif ($table === 'tabledata' && $tablename === 'userpic' && $body !== '') {
            // A user photo is not an enrolment image: storing it as a `face`
            // template would make same-model propagation push the wrong picture.
            // It is acknowledged and marked handled so the FIFO queue behind it
            // (which carries the punches) can finally drain.
            $synced = $this->deviceUserImportService->ingestUserPic($sn, $body);
        } elseif ($body !== '' && $sn !== 'UNKNOWN' && ! in_array($table, ['rtlog', 'rtstate', 'options'], true)) {
            Log::warning('ZKTeco: cdata upload with unrecognized user-import shape', [
                'device_sn' => $sn,
                'table' => $table,
                'tablename' => $tablename,
                'body_preview' => substr($body, 0, 300),
            ]);
        }

        if ($synced > 0 && $sn !== 'UNKNOWN') {
            $this->commandQueue->acknowledgeUserQueryOnImport($sn);

            if ($this->commandQueue->hasRecentSentUserQuery($sn) && ! empty($userRows)) {
                $this->deviceUserImportService->recordObservedRosterSize($sn, $this->distinctPinCount($userRows));
                $removed = $this->deviceUserImportService->reconcileToPins($sn, $userRows);
            }
        }

        if ($table === 'rtlog' && $rawLog) {
            // An ingestion failure must never become a 5xx: the device treats a
            // failed ack as "re-send", so one exception here wedges the terminal
            // into replaying the same batch forever. The raw body is retained and
            // purge only runs on success, so acknowledging a stored batch is safe.
            try {
                $ingestedEvents = $this->analyticsIngestionService->ingestRtlog($rawLog);
            } catch (\Throwable $e) {
                Log::error('zkteco.rtlog_ingest_failed', [
                    'device_sn' => $sn,
                    'raw_log_id' => $rawLog->id,
                    'error' => $e->getMessage(),
                ]);
            }

            if ($ingestedEvents > 0) {
                Log::info('ZKTeco: parsed access events upserted from rtlog', [
                    'device_sn' => $sn,
                    'count' => $ingestedEvents,
                ]);
            }
            // Attendance is created only via recordFromAccessEvent inside analytics ingest
            // (avoids dual-write / wrong-day rows from submitDeviceRtlog when time is missing).
        }

        if ($table === 'rtstate' && $rawLog) {
            try {
                $ingestedStatuses = $this->analyticsIngestionService->ingestRtstate($rawLog);
            } catch (\Throwable $e) {
                Log::error('zkteco.rtstate_ingest_failed', [
                    'device_sn' => $sn,
                    'raw_log_id' => $rawLog->id,
                    'error' => $e->getMessage(),
                ]);
            }

            if ($ingestedStatuses > 0) {
                Log::info('ZKTeco: parsed device status rows upserted from rtstate', [
                    'device_sn' => $sn,
                    'count' => $ingestedStatuses,
                ]);
            }
        }

        if ($table === 'tabledata' && $tablename === 'transaction' && $rawLog && $sn !== 'UNKNOWN' && $body !== '') {
            try {
                $ingestedTransactions = $this->analyticsIngestionService->ingestTransactionQuery($rawLog);
            } catch (\Throwable $e) {
                Log::error('zkteco.transaction_ingest_failed', [
                    'device_sn' => $sn,
                    'raw_log_id' => $rawLog->id,
                    'error' => $e->getMessage(),
                ]);
            }

            if ($ingestedTransactions > 0) {
                Log::info('ZKTeco: parsed access events upserted from transaction tabledata', [
                    'device_sn' => $sn,
                    'count' => $ingestedTransactions,
                ]);
            }
        }

        if ($rawLog) {
            if ($table === 'rtlog' && $ingestedEvents > 0) {
                $this->purgeAfterSuccessfulRepair($rawLog);
            } elseif ($table === 'rtstate' && $ingestedStatuses > 0) {
                $this->rawLogLifecycle->markProcessed($rawLog);
            } elseif ($table === 'tabledata' && $tablename === 'transaction' && $ingestedTransactions > 0) {
                $this->purgeAfterSuccessfulRepair($rawLog);
            } elseif ($synced > 0) {
                $this->rawLogLifecycle->markProcessed($rawLog);
            } elseif (in_array($table, ['options'], true)) {
                $this->rawLogLifecycle->markProcessed($rawLog);
            }
        }

        // Return proper acknowledgment per table type (Section 10).
        // rtlog → "OK" (Section 10.2)
        // rtstate → "OK" (Section 10.3)
        // tabledata → "<tablename>=<count>" (Sections 10.5–10.12)
        // options → "OK" (Section 7.6)

        if ($table === 'tabledata' && ($tablename !== '' || $isUserTabledata)) {
            $ackCount = $count !== '' ? $count : (string) max(1, count(preg_split('/\r?\n/', trim($body))));
            $ackName = $tablename !== '' ? $tablename : 'user';

            // Only `user` and `transaction` keep the ERROR contract: they are the
            // two tables whose content is real data loss if dropped, and whose
            // payload the device can legitimately re-send. Every other table is
            // deterministic — an ERROR there is an infinite resend loop that
            // blocks the punches behind it in the terminal's FIFO queue.
            // (VGU6251500098: user rows, then biodata, then userpic — each one
            // cost a day of attendance.)
            $expectsStorage = in_array($tablename, ['user', 'transaction'], true)
                || $isUserTabledata;

            if (in_array($tablename, ['biodata', 'biophoto', 'userpic'], true) && $synced === 0 && $body !== '') {
                Log::warning('zkteco.biometric_upload_stored_nothing', [
                    'device_sn' => $sn,
                    'table' => $tablename,
                    'bytes' => strlen($body),
                    'body_preview' => substr($body, 0, 300),
                ]);
            }

            if ($expectsStorage && $synced === 0 && $body !== '') {
                Log::warning('ZKTeco: tabledata parsed zero rows; asking device to re-send', [
                    'device_sn' => $sn,
                    'table' => $tablename,
                    'declared_count' => $count,
                ]);

                return $this->plain('ERROR', $this->sessionCookieHeaders($request, $sn), $request);
            }

            $ack = "{$ackName}={$ackCount}";

            $extraHeaders = $this->sessionCookieHeaders($request, $sn);

            return $this->plain($ack, $extraHeaders, $request);
        }

        if ($table === 'userinfo' || $isUserInfoTable) {
            $ackCount = $count !== '' ? $count : (string) max(1, $synced);

            $extraHeaders = $this->sessionCookieHeaders($request, $sn);

            return $this->plain('USERINFO='.$ackCount, $extraHeaders, $request);
        }

        // rtlog / rtstate / options uploads. This ack MUST echo the token cookie
        // like every branch above: without it SenseFace rejects the ack and
        // re-uploads the same transaction rows indefinitely instead of polling
        // getrequest, so attendance silently stops right after one upload.
        // (See docs/ZKTECO_ACCESS_CONTROL.md — "echo the device token cookie".)
        return $this->plain('OK', $this->sessionCookieHeaders($request, $sn), $request);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Section 7.4 — Registration
    //  POST /iclock/registry?SN=... with device capabilities in body
    //  → Return RegistryCode=<random>
    // ─────────────────────────────────────────────────────────────────────────
    public function registry(Request $request)
    {
        $this->rawLogLifecycle->record($request, '/iclock/registry');

        $sn = (string) ($request->query('SN') ?? $request->input('SN') ?? 'UNKNOWN');
        $body = $request->getContent();

        Log::info('ZKTeco: POST /iclock/registry', [
            'device_sn' => $sn,
            'body_length' => strlen($body),
            'body_preview' => substr($body, 0, 500),
        ]);

        // Generate stable RegistryCode (up to 32 bytes).
        $registryCode = ZktecoDeviceSession::registryCode($sn);

        if ($sn !== 'UNKNOWN') {
            ZktecoDeviceSession::resolveTokenFromRequest($request, $sn);
        }

        return $this->plain("RegistryCode={$registryCode}\r\n", $this->sessionCookieHeaders($request, $sn), $request);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Section 7.5 — Download Configuration Parameters
    //  POST /iclock/push?SN=...
    //  → Return ServerVersion, Realtime, TransInterval, SessionID, etc.
    // ─────────────────────────────────────────────────────────────────────────
    public function push(Request $request)
    {
        $this->rawLogLifecycle->record($request, '/iclock/push');

        $sn = (string) ($request->query('SN') ?? $request->query('sn') ?? 'UNKNOWN');

        Log::info('ZKTeco: /iclock/push (download config)', [
            'device_sn' => $sn,
        ]);

        $lines = $this->buildPushConfigLines($sn, $request);

        return $this->plain(implode("\r\n", $lines)."\r\n", $this->sessionCookieHeaders($request, $sn), $request);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Section 9 — Heartbeat
    //  GET /iclock/ping?SN=...
    //  → Return "OK"
    // ─────────────────────────────────────────────────────────────────────────
    public function ping(Request $request)
    {
        $this->rawLogLifecycle->record($request, '/iclock/ping');

        Log::debug('ZKTeco: ping (heartbeat)', [
            'device_sn' => $request->query('SN'),
        ]);

        return $this->plain('OK', [], $request);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Section 11.1 — Download Cache Command
    //  GET /iclock/getrequest?SN=...
    //  → Return "OK" if no pending commands, or "C:<CmdID>:<CmdDesc> <CmdDetail>"
    // ─────────────────────────────────────────────────────────────────────────
    public function getRequest(Request $request)
    {
        $this->rawLogLifecycle->record($request, '/iclock/getrequest');

        $sn = (string) ($request->query('SN') ?? $request->query('sn') ?? 'UNKNOWN');

        if ($sn !== 'UNKNOWN') {
            $this->commandQueue->queueUsersQueryIfStale($sn);
            if (! $this->commandQueue->shouldSkipTransactionAutoQueue($sn)) {
                $this->commandQueue->queueTransactionsQueryIfRtlogStale($sn);
            }
        }

        $queued = $this->commandQueue->deliverPendingCommandsForPoll($sn, 'getrequest');
        if (! empty($queued)) {
            Log::info('ZKTeco: sending queued commands via getrequest', [
                'device_sn' => $sn,
                'commands' => $queued,
            ]);

            return $this->plain(implode("\n", $queued)."\n", [], $request);
        }

        // Check for pending commands in config (or future: database queue).
        $commands = config('zkteco.iclock.getrequest_commands', []);

        if (! empty($commands)) {
            $lines = [];
            foreach ($commands as $cmd) {
                $line = str_replace('{SN}', $sn, $cmd);
                $line = str_replace('{CMDID}', (string) $this->nextCmdId(), $line);
                $lines[] = $line;
            }

            Log::info('ZKTeco: sending commands via getrequest', [
                'device_sn' => $sn,
                'commands' => $lines,
            ]);

            return $this->plain(implode("\n", $lines)."\n", [], $request);
        }

        // No pending commands — return OK.
        return $this->plain('OK', [], $request);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Section 10.4 — Upload Returned Result of Command
    //  POST /iclock/devicecmd?SN=...
    //  Body: ID=<CmdID>&Return=<code>&CMD=<type>
    // ─────────────────────────────────────────────────────────────────────────
    public function deviceCmd(Request $request)
    {
        $this->rawLogLifecycle->record($request, '/iclock/devicecmd');

        $body = $request->getContent();
        $cmdId = $this->extractCmdIdFromPayload($body);
        $this->commandQueue->markAcknowledgedPayload($body);

        Log::info('ZKTeco: devicecmd (command result)', [
            'device_sn' => $request->query('SN'),
            'cmd_id' => $cmdId,
            'body' => $body,
        ]);

        return $this->plain('OK', [], $request);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Security PUSH: /iclock/service/control — heartbeat + commands
    //  (Some devices use this instead of /iclock/getrequest)
    // ─────────────────────────────────────────────────────────────────────────
    public function serviceControl(Request $request)
    {
        $this->rawLogLifecycle->record($request, '/iclock/service/control');

        $sn = (string) ($request->query('SN') ?? $request->query('sn') ?? 'UNKNOWN');

        if ($request->isMethod('post')) {
            $body = $request->getContent();
            $cmdId = $this->extractCmdIdFromPayload($body);
            $this->commandQueue->markAcknowledgedPayload($body);

            Log::info('ZKTeco: service/control POST (command result)', [
                'device_sn' => $sn,
                'cmd_id' => $cmdId,
                'body' => $body,
            ]);

            return $this->plain('OK', [], $request);
        }

        // GET — heartbeat / poll for commands.
        // Use same command queue as getrequest.
        if ($sn !== 'UNKNOWN') {
            $this->commandQueue->queueUsersQueryIfStale($sn);
            if (! $this->commandQueue->shouldSkipTransactionAutoQueue($sn)) {
                $this->commandQueue->queueTransactionsQueryIfRtlogStale($sn);
            }
        }

        $queued = $this->commandQueue->deliverPendingCommandsForPoll($sn, 'service_control');

        if (! empty($queued)) {
            Log::info('ZKTeco: sending queued commands via service/control', [
                'device_sn' => $sn,
                'commands' => $queued,
            ]);

            return $this->plain(implode("\n", $queued)."\n", [], $request);
        }

        $commands = config('zkteco.iclock.security_push_commands', []);

        if (! empty($commands)) {
            $lines = [];
            foreach ($commands as $cmd) {
                $line = str_replace('{SN}', $sn, $cmd);
                $line = str_replace('{CMDID}', (string) $this->nextCmdId(), $line);
                $lines[] = $line;
            }

            Log::info('ZKTeco: sending commands via service/control', [
                'device_sn' => $sn,
                'commands' => $lines,
            ]);

            return $this->plain(implode("\n", $lines)."\n", [], $request);
        }

        return $this->plain('OK', [], $request);
    }

    /**
     * GET/POST /iclock/querydata — query results after DATA QUERY command.
     */
    public function queryData(Request $request)
    {
        $rawLog = $this->rawLogLifecycle->record($request, '/iclock/querydata');

        $sn = (string) ($request->query('SN') ?? $request->query('sn') ?? 'UNKNOWN');
        $body = $request->getContent();
        $synced = 0;
        $removed = 0;
        $ingested = 0;
        $cmdId = (int) ($request->query('cmdid') ?? 0);
        $type = strtolower((string) $request->query('type', ''));
        $tablename = strtolower((string) $request->query('tablename', ''));
        $countRaw = $request->query('count');
        $expectedCount = is_numeric($countRaw) ? (int) $countRaw : null;
        $packCnt = (int) ($request->query('packcnt') ?? 1);
        $packIdx = (int) ($request->query('packidx') ?? 1);
        $isLastPacket = $packCnt <= 1 || $packIdx === $packCnt;
        $isExplicitUserTableResponse = $type === 'tabledata' && $tablename === 'user' && $isLastPacket;
        $looksLikeTransactionPayload = $this->looksLikeTransactionPayload($body);
        $isExplicitTransactionResponse = $tablename === 'transaction';
        $isTransactionQueryResponse = $isExplicitTransactionResponse
            || ($looksLikeTransactionPayload && $this->isTransactionQueryResponse($cmdId > 0 ? $cmdId : null, $sn));
        $isUserImportResponse = false;

        if ($sn !== 'UNKNOWN' && $body !== '') {
            $synced = $this->deviceUserImportService->upsertFromTabledata($sn, $body);

            if ($synced === 0 && $this->looksLikeUserInfoPayload($body)) {
                $synced = $this->deviceUserImportService->upsertFromUserInfo($sn, $body);
            }

            $isUserImportResponse = $isExplicitUserTableResponse
                || $this->isUserQueryResponse($cmdId > 0 ? $cmdId : null, $sn)
                || ($synced > 0 && $this->looksLikeUserPayload($body));
            $shouldReconcile = $isLastPacket && $isUserImportResponse;

            if ($shouldReconcile) {
                $rows = $packCnt > 1
                    ? $this->deviceUserImportService->accumulatePacketRows($sn, $cmdId > 0 ? $cmdId : 0, $packCnt, $packIdx, $body)
                    : $this->deviceUserImportService->parseUserTabledata($body);
                // High-water comes from what we actually parsed, not the upload's
                // declared `count` (one packet's size, not a roster size).
                $this->deviceUserImportService->recordObservedRosterSize($sn, $this->distinctPinCount($rows));
                $removed = $this->deviceUserImportService->reconcileToPins($sn, $rows);
            } elseif ($packCnt > 1 && $isUserImportResponse) {
                $this->deviceUserImportService->accumulatePacketRows($sn, $cmdId > 0 ? $cmdId : 0, $packCnt, $packIdx, $body);
            }

            if ($synced > 0) {
                $this->commandQueue->acknowledgeUserQueryOnImport($sn, $cmdId > 0 ? $cmdId : null);
            }

            if ($isTransactionQueryResponse && $rawLog) {
                $ingested = $this->analyticsIngestionService->ingestTransactionQuery($rawLog);
            }
        }

        if ($rawLog) {
            $shouldPurgeBody = false;
            if ($isTransactionQueryResponse) {
                $shouldPurgeBody = $ingested > 0 && $this->purgeAfterSuccessfulRepair($rawLog);
            } elseif ($synced > 0 || $isUserImportResponse) {
                $this->rawLogLifecycle->markProcessed($rawLog);
                $shouldPurgeBody = true;
            }
            if ($isLastPacket && $shouldPurgeBody && $sn !== 'UNKNOWN') {
                $this->rawLogLifecycle->purgeQuerydataDump($sn, $cmdId > 0 ? $cmdId : null);
            }
        }

        Log::info('ZKTeco: querydata', [
            'device_sn' => $request->query('SN'),
            'type' => $request->query('type'),
            'cmdid' => $request->query('cmdid'),
            'synced_users' => $synced,
            'reconciled_removed' => $removed,
            'ingested_transactions' => $ingested,
            'body_length' => strlen($body),
            'body_preview' => substr($body, 0, 1000),
        ]);

        if ($isTransactionQueryResponse) {
            $ackCount = $expectedCount !== null && $expectedCount > 0
                ? (string) $expectedCount
                : (string) max(1, count(preg_split('/\r?\n/', trim($body))));

            return $this->plain(
                "transaction={$ackCount}",
                $this->sessionCookieHeaders($request, $sn),
                $request
            );
        }

        return $this->plain('OK', $this->sessionCookieHeaders($request, $sn), $request);
    }

    /**
     * GET/POST /iclock/fdata — File/photo data
     */
    public function fdata(Request $request)
    {
        $this->rawLogLifecycle->record($request, '/iclock/fdata');

        $sn = (string) ($request->query('SN') ?? $request->query('sn') ?? 'UNKNOWN');

        Log::info('ZKTeco: fdata', [
            'device_sn' => $sn,
            'body_length' => strlen($request->getContent()),
        ]);

        // Same rule as every other upload ack: echo the device token cookie or
        // SenseFace rejects the ack and re-sends.
        return $this->plain('OK', $this->sessionCookieHeaders($request, $sn), $request);
    }

    /**
     * Section 7.2/7.3 — Key exchange for communication encryption.
     * POST /iclock/exchange?SN=...&type=publickey|factors
     */
    public function exchange(Request $request)
    {
        $this->rawLogLifecycle->record($request, '/iclock/exchange');

        Log::info('ZKTeco: exchange', [
            'device_sn' => $request->query('SN'),
            'type' => $request->query('type'),
        ]);

        // We don't implement encryption; acknowledge the request.
        return $this->plain('OK', [], $request);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Fallback — handles double-path bugs and unrecognized endpoints
    // ─────────────────────────────────────────────────────────────────────────
    public function fallback(Request $request, string $any)
    {
        $endpoint = '/iclock/'.ltrim($any, '/');

        $lower = strtolower($endpoint);

        // Route double-path hits to correct handlers.
        if (str_contains($lower, '/push') && ! str_contains($lower, '/cdata')) {
            return $this->push($request);
        }
        if (str_contains($lower, '/cdata')) {
            return $this->cdata($request);
        }
        if (str_contains($lower, '/service/control')) {
            return $this->serviceControl($request);
        }
        if (str_contains($lower, '/querydata')) {
            return $this->queryData($request);
        }
        if (str_contains($lower, '/getrequest') || str_contains($lower, '/getreq')) {
            return $this->getRequest($request);
        }
        if (str_contains($lower, '/devicecmd')) {
            return $this->deviceCmd($request);
        }
        if (str_contains($lower, '/ping')) {
            return $this->ping($request);
        }
        if (str_contains($lower, '/registry')) {
            return $this->registry($request);
        }
        if (str_contains($lower, '/exchange')) {
            return $this->exchange($request);
        }
        if (str_contains($lower, '/fdata')) {
            return $this->fdata($request);
        }

        Log::info('ZKTeco: unhandled fallback', [
            'endpoint' => $endpoint,
            'method' => $request->method(),
            'ip' => $request->ip(),
        ]);

        $this->rawLogLifecycle->record($request, $endpoint);

        return $this->plain('OK', [], $request);
    }

    private function extractCmdIdFromPayload(string $payload): ?int
    {
        if (preg_match('/(?:^|[&\s])ID=(\d+)/i', $payload, $matches)) {
            return (int) $matches[1];
        }

        if (preg_match('/\bcmdid=(\d+)\b/i', $payload, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    private function isUserQueryResponse(?int $cmdId, string $deviceSn): bool
    {
        if (! $cmdId) {
            return false;
        }

        return ZktecoDeviceCommand::query()
            ->where('cmd_id', $cmdId)
            ->where('device_sn', $deviceSn)
            ->where(function ($query) {
                $query->where('command_template', 'like', '%DATA QUERY tablename=user%')
                    ->orWhere('command_template', 'like', '%DATA QUERY USERINFO%');
            })
            ->exists();
    }

    private function isTransactionQueryResponse(?int $cmdId, string $deviceSn): bool
    {
        if (! $cmdId) {
            return false;
        }

        return ZktecoDeviceCommand::query()
            ->where('cmd_id', $cmdId)
            ->where('device_sn', $deviceSn)
            ->where('command_template', 'like', '%DATA QUERY tablename=transaction%')
            ->exists();
    }

    private function looksLikeTransactionPayload(string $body): bool
    {
        $firstLine = trim((string) strtok($body, "\r\n"));
        if ($firstLine === '') {
            return false;
        }

        if (preg_match('/^transaction\s+/i', $firstLine) === 1) {
            return true;
        }

        return str_contains(strtolower($firstLine), 'time_second=')
            || str_contains(strtolower($firstLine), 'eventtype=')
            || str_contains(strtolower($firstLine), 'verified=');
    }

    private function looksLikeUserPayload(string $body): bool
    {
        return $this->looksLikeUserTabledata($body) || $this->looksLikeUserInfoPayload($body);
    }

    /**
     * Distinct PINs in a parsed reply.
     *
     * This — not the upload's declared `count` — is what the observed roster
     * high-water mark is built from: `count` describes one packet, so using it
     * made a 128-row page look like the terminal's whole roster.
     *
     * @param  array<int, array<string, string>>  $rows
     */
    private function distinctPinCount(array $rows): int
    {
        $pins = [];

        foreach ($rows as $row) {
            $pin = isset($row['pin']) ? (int) $row['pin'] : 0;
            if ($pin > 0) {
                $pins[$pin] = true;
            }
        }

        return count($pins);
    }

    private function looksLikeUserTabledata(string $body): bool
    {
        // SenseFace 3A leads a user row with uid=, not pin=:
        // "user uid=941 cardno= pin=2344 ...". The parser already splits on
        // uid=; the detector must match it too, or the upload is never
        // imported, tabledata expects storage, we reply ERROR, and the
        // terminal re-sends the same batch forever — wedging its upload
        // queue (pin=2344 loop on VGU6251500098, 2026-12-09).
        return preg_match('/\buser\s+(?:pin|uid)\s*=/i', $body) === 1;
    }

    private function looksLikeUserInfoPayload(string $body): bool
    {
        return preg_match('/\bPIN\s*=/i', $body) === 1;
    }

    private function purgeAfterSuccessfulRepair(ZktecoRawLog $rawLog): bool
    {
        $pins = ZktecoAccessEvent::query()
            ->where('raw_log_id', $rawLog->id)
            ->where('pin', '>', 0)
            ->distinct()
            ->pluck('pin')
            ->map(fn ($pin) => (int) $pin)
            ->all();

        if (! app(AttendanceRepairGate::class)->repairPins($pins, 3)) {
            Log::warning('ZKTeco: keeping raw_body until attendance repair succeeds', [
                'raw_log_id' => $rawLog->id,
                'device_sn' => $rawLog->device_sn,
                'pins' => $pins,
            ]);

            return false;
        }

        $this->rawLogLifecycle->markProcessed($rawLog);

        return true;
    }
}
