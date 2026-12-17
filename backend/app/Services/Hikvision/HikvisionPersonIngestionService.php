<?php

namespace App\Services\Hikvision;

use App\Models\ErpEmployee;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use App\Models\HikvisionDeviceUser;
use App\Services\Devices\BiometricTemplatePropagationService;
use App\Services\Devices\DeviceUserSyncService;
use App\Services\Devices\DeviceUserTemplateService;
use Illuminate\Support\Facades\Log;

class HikvisionPersonIngestionService
{
    public function __construct(
        private DeviceUserTemplateService $templates,
        private DeviceUserSyncService $sync,
        private HikvisionDeviceRegistryService $registry,
        private HikvisionPayloadDecoder $decoder,
        private HikvisionDeviceResolver $resolver,
        private HikvisionCommandQueue $commands,
    ) {}

    /**
     * Ingest one page of a UserInfo/Search reply, then chain the sweep.
     *
     * The terminal pages its roster: one reply carries at most the requested
     * `maxResults` rows, so a single position-0 search only ever saw the first
     * page (30 users) of a bigger roster. While the reply says more rows remain,
     * queue the next page at position += rows returned — the same chaining the
     * AcsEvent pull uses in queueNextEventPage(). Page numbers are not carried
     * on the reply reliably, so the position/page-size are read back from the
     * command that asked (see HikvisionCommandQueue::searchRequestFor()).
     *
     * @param  array<string, mixed>  $data
     */
    public function ingestUserSearch(HikvisionDevice $device, array $data, ?HikvisionDeviceCommand $command = null): int
    {
        $search = $data['UserInfoSearch'] ?? $data;
        $matches = is_array($search) ? ($search['MatchList'] ?? []) : [];
        if (! is_array($matches)) {
            return 0;
        }

        $count = 0;
        foreach ($matches as $userInfo) {
            if (is_array($userInfo) && $this->ingestUserInfo($device, $userInfo) !== null) {
                $count++;
            }
        }

        $this->registry->refreshUserCount($device);

        // A search aimed at one employee carries exactly that person; paging it
        // would re-read the same roster by accident. Only roster-wide searches
        // chain, and an empty page ends any sweep.
        $returned = count($matches);
        $targeted = $command !== null && trim((string) $command->employee_no) !== '';
        if ($targeted || $returned === 0) {
            return $count;
        }

        $request = $command !== null ? $this->commands->searchRequestFor($command) : null;
        $position = $request['position'] ?? (is_array($search) ? (int) $this->value($search, ['searchResultPosition'], 0) : 0);
        $pageSize = $request['maxResults'] ?? max(1, (int) config('hikvision.sync.user_query_limit', 30));

        $this->advanceUserSearchSweep($device, is_array($search) ? $search : [], $position, $returned, $pageSize);

        return $count;
    }

    /**
     * Decide whether a roster-wide search has another page, queue it if so, and
     * — when this page provably completes the sweep — record the observed roster
     * size.
     *
     * "More remains" is decided in firmware order: an explicit `totalMatches`
     * (rows still ahead of position + this page), else `responseStatusStrg =
     * MORE`, else the short-page rule (a full page may have a successor; a short
     * one cannot). The sweep is bounded by hikvision.sync.user_search_max_pages
     * (default 50) pages' worth of rows — a terminal that never reports the end
     * cannot loop forever, and short pages cannot stretch the bound either.
     *
     * High-water note: employee numbers are not accumulated across the per-page
     * HTTP requests that make up one sweep, so a distinct count cannot be built
     * here. When `totalMatches` is known, the final page reaching it proves a
     * complete sweep of that many distinct employees, and that total is recorded
     * (high-water semantics: it only ever rises — see
     * ZktecoDeviceUserImportService::recordObservedRosterSize()). Without a
     * proven total, nothing is recorded: a short last page may be a truncated
     * reply, and treating it as a roster size would understate the truth.
     *
     * @param  array<string, mixed>  $search
     */
    private function advanceUserSearchSweep(HikvisionDevice $device, array $search, int $position, int $returned, int $pageSize): void
    {
        $total = $this->value($search, ['totalMatches']);
        $total = is_numeric($total) ? (int) $total : null;

        $hasMore = $total !== null
            ? $position + $returned < $total
            : (strtoupper($this->stringValue($search, ['responseStatusStrg'])) === 'MORE' || $returned >= $pageSize);

        if ($hasMore) {
            $maxPages = max(1, (int) config('hikvision.sync.user_search_max_pages', 50));
            $nextPosition = $position + $returned;

            // Bound rows walked, not hops: a firmware answering one row per
            // page must not stretch a "50 page" cap into thousands of
            // sequential round-trips.
            if ($nextPosition > $maxPages * max(1, $pageSize)) {
                Log::warning('hikvision.user_search_page_cap', [
                    'device_id' => $device->device_id,
                    'position' => $position,
                    'returned' => $returned,
                    'max_pages' => $maxPages,
                ]);

                return;
            }

            $this->commands->queueUserSearch($device, $nextPosition, $pageSize);

            return;
        }

        if ($total !== null && $total > 0 && $position + $returned >= $total) {
            $this->recordObservedRosterSize($device, $total);
        }
    }

    /**
     * Record the largest roster a complete sweep has ever observed for this
     * terminal. High-water semantics, mirroring
     * ZktecoDeviceUserImportService::recordObservedRosterSize(): a smaller
     * verified total says nothing new, so the mark only rises.
     */
    private function recordObservedRosterSize(HikvisionDevice $device, int $distinctEmployees): void
    {
        if ($distinctEmployees <= 0) {
            return;
        }

        $attendance = $this->resolver->attendanceDevice($device);
        if ($attendance === null || (int) $attendance->observed_user_high_water >= $distinctEmployees) {
            return;
        }

        $attendance->forceFill([
            'observed_user_high_water' => $distinctEmployees,
            'observed_user_high_water_at' => now(),
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function ingestCardSearch(HikvisionDevice $device, array $data): int
    {
        $matches = $data['CardInfoSearch']['MatchList'] ?? $data['MatchList'] ?? [];
        if (! is_array($matches)) {
            return 0;
        }

        $count = 0;
        foreach ($matches as $card) {
            if (! is_array($card)) {
                continue;
            }

            $employeeNo = $this->stringValue($card, ['employeeNo', 'employeeNoString']);
            $cardNo = $this->stringValue($card, ['cardNo', 'cardNoString']);
            if ($employeeNo === '' || $cardNo === '') {
                continue;
            }

            $user = HikvisionDeviceUser::query()->firstOrNew([
                'device_id' => $device->device_id,
                'employee_no' => $employeeNo,
            ]);
            $user->card_no = $cardNo;
            $user->employee_id = $this->resolveEmployeeId($employeeNo, is_numeric($user->employee_id) ? (int) $user->employee_id : null);
            $user->synced_at = now();
            $user->save();

            $this->storeTemplate($device, $user, 'card', $cardNo, 'digits', 0);
            $count++;
        }

        return $count;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function ingestFingerprintUpload(HikvisionDevice $device, array $data): int
    {
        $records = $this->collectFingerprints($data);
        $count = 0;

        foreach ($records as $record) {
            $employeeNo = $record['employeeNo'];
            if ($employeeNo === '' || $record['template'] === '') {
                continue;
            }

            $user = HikvisionDeviceUser::query()->firstOrNew([
                'device_id' => $device->device_id,
                'employee_no' => $employeeNo,
            ]);
            $user->employee_id = $this->resolveEmployeeId($employeeNo, is_numeric($user->employee_id) ? (int) $user->employee_id : null);
            $user->synced_at = now();

            $templates = (array) ($user->fingerprint_templates ?? []);
            $templates[$record['fingerId']] = [
                'finger_id' => $record['fingerId'],
                'template' => $record['template'],
                'format' => $record['format'],
            ];
            ksort($templates);
            $user->fingerprint_templates = array_values($templates);
            $user->save();

            $this->storeTemplate(
                $device,
                $user,
                'fingerprint',
                $record['template'],
                $record['format'],
                $record['fingerId']
            );
            $count++;
        }

        return $count;
    }

    /**
     * Store the face pictures a device reports from an FDSearch reply.
     *
     * Two reply shapes exist in the field: newer firmware returns the JPEG
     * inline (`faceData`), older firmware returns only a `faceURL` pointing at
     * the picture on the device. The old guard treated any value under 200
     * bytes as junk, which silently rejected every URL — and a URL is what the
     * documented FDSearch response carries — so harvest captured nothing, ever.
     *
     * A URL is now recognised as a URL and reported as such rather than being
     * mistaken for data, and the size check applies to actual image bytes.
     *
     * @param  array<string, mixed>  $data
     * @return array{captured: int, reasons: list<string>}
     */
    public function ingestFaceSearchWithReasons(HikvisionDevice $device, array $data): array
    {
        // Three shapes in the field: a MatchList array, a wrapped FDSearchResult,
        // or a single bare match object with no wrapper at all.
        if (isset($data['MatchList']) && is_array($data['MatchList'])) {
            $matches = $data['MatchList'];
        } elseif (isset($data['FDSearchResult']['MatchList']) && is_array($data['FDSearchResult']['MatchList'])) {
            $matches = $data['FDSearchResult']['MatchList'];
        } elseif (isset($data['FDSearch']) && is_array($data['FDSearch'])) {
            $matches = $data['FDSearch'];
        } elseif (isset($data['FPID']) || isset($data['faceURL']) || isset($data['faceData'])) {
            $matches = [$data];
        } else {
            return ['captured' => 0, 'reasons' => ['no-match-list']];
        }

        if (isset($matches['FPID']) || isset($matches['faceURL']) || isset($matches['faceData'])) {
            $matches = [$matches];
        }

        $count = 0;
        $reasons = [];

        foreach ($matches as $match) {
            if (! is_array($match)) {
                continue;
            }

            $employeeNo = $this->stringValue($match, ['FPID', 'employeeNo', 'employeeNoString']);
            if ($employeeNo === '') {
                $reasons[] = 'no-employee-no';
                continue;
            }

            $inline = $this->stringValue($match, ['faceData', 'img']);
            $url = $this->stringValue($match, ['faceURL']);

            // Prefer the inline image. Only fall back to the URL, and say so:
            // downloading it needs an outbound call this app cannot make yet.
            $face = $inline !== '' ? $inline : $url;

            if ($face === '') {
                $reasons[] = 'no-face-data';
                continue;
            }

            if ($inline === '' && $this->looksLikeUrl($url)) {
                // The picture lives on the terminal, not in this reply.
                $reasons[] = 'face-url-only';
                Log::info('hikvision.face_search.url_only', [
                    'device_id' => $device->device_id,
                    'employee_no' => $employeeNo,
                    'face_url' => $url,
                ]);
                continue;
            }

            if (strlen($face) < 200) {
                $reasons[] = 'face-too-small';
                continue;
            }

            $user = HikvisionDeviceUser::query()->firstOrNew([
                'device_id' => $device->device_id,
                'employee_no' => $employeeNo,
            ]);
            $user->employee_id = $this->resolveEmployeeId($employeeNo, is_numeric($user->employee_id) ? (int) $user->employee_id : null);
            $user->face_template = $face;
            $user->face_template_format = 'jpeg';
            $user->synced_at = now();
            $user->save();

            $this->storeTemplate($device, $user, 'face', $face, 'jpeg', 0);
            $count++;
        }

        if ($matches === []) {
            $reasons[] = 'no-match-list';
        }

        return ['captured' => $count, 'reasons' => array_values(array_unique($reasons))];
    }

    /**
     * Whether the value is a reference to a picture rather than the picture.
     * Checked explicitly instead of by length, which is what broke harvest.
     */
    private function looksLikeUrl(string $value): bool
    {
        return str_starts_with($value, '/')
            || str_starts_with($value, 'http://')
            || str_starts_with($value, 'https://');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function ingestFaceSearch(HikvisionDevice $device, array $data): int
    {
        return $this->ingestFaceSearchWithReasons($device, $data)['captured'];
    }

    public function handleCommandResult(HikvisionDevice $device, HikvisionDeviceCommand $command): void
    {
        // A user_setup ack usually carries no result body, so it must be handled
        // before the payload guard below.
        if ($command->command_type === 'user_setup') {
            $this->recordAckedUserSetup($device, $command);

            return;
        }

        $payload = $this->decoder->decodeData($command->data_format, $command->result_data);
        if ($payload === null) {
            return;
        }

        match ($command->command_type) {
            'user_search' => $this->ingestUserSearch($device, $payload, $command),
            'card_search' => $this->ingestCardSearch($device, $payload),
            'fingerprint_upload' => $this->ingestFingerprintUpload($device, $payload),
            'face_search' => $this->handleFaceSearchResult($device, $command, $payload),
            'acs_event' => $this->ingestAcsEvent($device, $payload),
            'device_info' => $this->ingestDeviceInfo($device, $payload),
            default => null,
        };
    }

    /**
     * Ingest a face search and record why nothing was captured.
     *
     * The reply used to be parsed with every failure swallowed, so a harvest
     * that captured zero faces still looked successful. Storing the reasons on
     * the command row is what makes the first production run diagnostic:
     * `face-url-only` means the firmware hands back a link, `no-match-list`
     * means the search matched nobody, and no row at all means it never ran.
     *
     * @param  array<string, mixed>  $payload
     */
    private function handleFaceSearchResult(HikvisionDevice $device, HikvisionDeviceCommand $command, array $payload): int
    {
        $result = $this->ingestFaceSearchWithReasons($device, $payload);

        if ($result['reasons'] !== []) {
            $command->forceFill([
                'result_message' => 'face harvest: captured '.$result['captured'].'; skipped: '.implode(', ', $result['reasons']),
            ])->save();

            Log::info('hikvision.face_search.skipped', [
                'device_id' => $device->device_id,
                'command_id' => $command->id,
                'captured' => $result['captured'],
                'reasons' => $result['reasons'],
            ]);
        }

        return $result['captured'];
    }

    /**
     * The terminal's identity reply. Persisting the model is what enables
     * same-model biometric propagation for Hikvision at all.
     *
     * @param  array<string, mixed>  $data
     */
    public function ingestDeviceInfo(HikvisionDevice $device, array $data): int
    {
        $info = $data['DeviceInfo'] ?? $data;
        if (! is_array($info)) {
            return 0;
        }

        $this->registry->recordDeviceInfo($device, $info);

        return 1;
    }

    /**
     * A user_setup command that the device acknowledged means the person now
     * exists on the terminal. Record the local row from the command we sent, so
     * the Register Users list reflects the enrolment without waiting for a
     * separate user_search round-trip (which may never be queued).
     */
    private function recordAckedUserSetup(HikvisionDevice $device, HikvisionDeviceCommand $command): void
    {
        $employeeNo = trim((string) $command->employee_no);
        if ($employeeNo === '') {
            return;
        }

        // `command_data` is stored base64-encoded (HikvisionCommandBuilder::
        // jsonCommand), so decode it before reading the JSON. Decoding it
        // straight as JSON silently yielded nothing, so an acked setup never
        // recorded the name that was actually sent.
        $rawCommand = (string) $command->command_data;
        $decoded = base64_decode($rawCommand, true);
        $sent = json_decode(is_string($decoded) && $decoded !== '' ? $decoded : $rawCommand, true);
        $userInfo = is_array($sent) ? ($sent['UserInfo'] ?? []) : [];
        $name = is_array($userInfo) ? trim((string) ($userInfo['name'] ?? '')) : '';

        $user = HikvisionDeviceUser::query()->firstOrNew([
            'device_id' => $device->device_id,
            'employee_no' => $employeeNo,
        ]);

        // A late ack for a user_setup we superseded with a delete must not
        // resurrect the row.
        if ($user->exists && $user->status === 'deleted' && $this->commands->hasOpenDelete($device, $employeeNo)) {
            return;
        }

        $user->employee_id = $this->resolveEmployeeId(
            $employeeNo,
            is_numeric($user->employee_id) ? (int) $user->employee_id : null
        );
        if ($name !== '') {
            $user->name = $name;
            if (filled($user->sent_name) && trim($name) === trim((string) $user->sent_name)) {
                $user->name_confirmed_at = now();
            }
        }
        $user->status = 'active';
        $user->synced_at = now();
        $user->save();

        $this->registry->refreshUserCount($device);
    }

    /**
     * Normalises the device's own event log (POST /ISAPI/AccessControl/AcsEvent)
     * into the same payload shape the push path produces, then hands each item to
     * the shared ingestion service. One normaliser, two transports: push and pull
     * can never disagree about classification or attendance.
     *
     * @param  array<string, mixed>  $data
     */
    public function ingestAcsEvent(HikvisionDevice $device, array $data): int
    {
        $acs = $data['AcsEvent'] ?? $data;
        if (! is_array($acs)) {
            return 0;
        }

        $items = $acs['InfoList'] ?? [];
        if (! is_array($items)) {
            return 0;
        }

        $events = app(HikvisionEventIngestionService::class);
        $count = 0;

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $payload = $this->acsItemToPayload($item);
            if ($payload === null) {
                continue;
            }

            if ($events->ingestPayload($device, $payload) !== null) {
                $count++;
            }
        }

        $this->queueNextEventPage($device, $acs, count($items));

        return $count;
    }

    /**
     * Maps one AcsEvent.InfoList entry onto the AccessControllerEvent shape the
     * ingestion service already understands. Field names differ between the two
     * transports (major/minor/time vs majorEventType/subEventType/dateTime).
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    private function acsItemToPayload(array $item): ?array
    {
        $time = $this->stringValue($item, ['time', 'dateTime', 'eventTime']);
        if ($time === '') {
            return null;
        }

        return [
            'dateTime' => $time,
            'eventType' => 'AccessControllerEvent',
            'AccessControllerEvent' => [
                'majorEventType' => (int) $this->value($item, ['major', 'majorEventType'], 0),
                'subEventType' => (int) $this->value($item, ['minor', 'subEventType'], 0),
                'employeeNoString' => $this->stringValue($item, ['employeeNoString', 'employeeNo']),
                'cardNo' => $this->stringValue($item, ['cardNo', 'cardNoString']),
                'serialNo' => $this->value($item, ['serialNo', 'serial'], null),
                'doorNo' => $this->value($item, ['doorNo', 'door'], null),
                'currentVerifyMode' => $this->stringValue($item, ['currentVerifyMode', 'verifyMode']),
                'attendanceStatus' => $this->stringValue($item, ['attendanceStatus']),
                'name' => $this->stringValue($item, ['name']),
            ],
        ];
    }

    /**
     * The device pages its log with responseStatusStrg = MORE. Queue the next page
     * at the position after the items just returned, capped so a device that never
     * reports OK cannot loop forever.
     *
     * @param  array<string, mixed>  $acs
     */
    private function queueNextEventPage(HikvisionDevice $device, array $acs, int $returned): void
    {
        $status = strtoupper($this->stringValue($acs, ['responseStatusStrg']));
        if ($status !== 'MORE' || $returned === 0) {
            return;
        }

        $position = (int) $this->value($acs, ['searchResultPosition'], 0) + $returned;
        $maxPages = max(1, (int) config('hikvision.events.pull_max_pages', 10));

        if ($position > $maxPages * 100) {
            Log::warning('hikvision.event_pull_page_cap', [
                'device_id' => $device->device_id,
                'position' => $position,
            ]);

            return;
        }

        $start = (string) config('hikvision.events.pull_start_time', '');
        $end = (string) config('hikvision.events.pull_end_time', '');

        app(HikvisionCommandQueue::class)->queueEventQuery(
            $device,
            $start !== '' ? $start : now()->subDay()->toIso8601String(),
            $end !== '' ? $end : now()->toIso8601String(),
            $position
        );
    }

    /**
     * @param  array<string, mixed>  $userInfo
     */
    public function ingestUserInfo(HikvisionDevice $device, array $userInfo): ?HikvisionDeviceUser
    {
        $employeeNo = $this->stringValue($userInfo, ['employeeNo', 'employeeNoString', 'EmployeeNo']);
        if ($employeeNo === '') {
            return null;
        }

        $user = HikvisionDeviceUser::query()->firstOrNew([
            'device_id' => $device->device_id,
            'employee_no' => $employeeNo,
        ]);

        // A reply that still lists a user we are deleting must not flip the row
        // back to active; the terminal simply has not applied the delete yet.
        if ($user->exists && $user->status === 'deleted' && $this->commands->hasOpenDelete($device, $employeeNo)) {
            return $user;
        }

        $user->employee_id = $this->resolveEmployeeId(
            $employeeNo,
            is_numeric($user->employee_id) ? (int) $user->employee_id : null
        );
        $reportedName = $this->stringValue($userInfo, ['name', 'personName']);
        $user->name = $reportedName ?: $user->name;

        if ($reportedName !== '' && filled($user->sent_name) && trim($reportedName) === trim((string) $user->sent_name)) {
            $user->name_confirmed_at = now();
        }
        $user->password = $this->stringValue($userInfo, ['password']) ?: $user->password;
        $user->card_no = $this->stringValue($userInfo, ['cardNo', 'cardNoString']) ?: $user->card_no;
        $user->disabled = $this->isDisabled($userInfo);
        $user->status = 'active';
        $user->synced_at = now();
        $user->save();

        if (is_string($user->card_no) && $user->card_no !== '') {
            $this->storeTemplate($device, $user, 'card', $user->card_no, 'digits', 0);
        }

        if (is_string($user->password) && $user->password !== '') {
            $this->storeTemplate($device, $user, 'password', $user->password, 'plain', 0);
        }

        return $user;
    }

    private function storeTemplate(
        HikvisionDevice $device,
        HikvisionDeviceUser $user,
        string $type,
        string $value,
        string $format,
        int $fingerId
    ): void {
        if (! is_numeric($user->employee_id) || (int) $user->employee_id <= 0) {
            return;
        }

        $attendance = $this->resolver->attendanceDevice($device);
        $attendanceDeviceId = (int) ($attendance?->id ?? 0);

        $template = $this->templates->store(
            (int) $user->employee_id,
            'hikvision',
            $type,
            $value,
            $format,
            $fingerId,
            $attendanceDeviceId > 0 ? $attendanceDeviceId : null
        );

        if ($template === null || (! $template->wasRecentlyCreated && ! $template->wasChanged('template_hash'))) {
            return;
        }

        try {
            $this->sync->fanOutFromDevice(
                (int) $user->employee_id,
                'hikvision',
                $attendanceDeviceId
            );
        } catch (\Throwable $e) {
            // Fan-out is best effort; inbound ingestion must not fail.
            Log::warning('hikvision.fanout_failed', [
                'device' => $device->device_id,
                'employee' => $user->employee_id,
                'error' => $e->getMessage(),
            ]);
        }

        // The fan-out above pushes the person record (and portable credentials)
        // within the sector. It does not carry face/fingerprint to the other
        // same-model terminals: only this propagation service does, and it was
        // never invoked for Hikvision. Without this, a template harvested from
        // one terminal never reached its identical siblings.
        try {
            app(BiometricTemplatePropagationService::class)->propagate(
                (int) $user->employee_id,
                'hikvision',
                $attendanceDeviceId > 0 ? $attendanceDeviceId : null
            );
        } catch (\Throwable $e) {
            Log::warning('hikvision.biometric_propagation_failed', [
                'device' => $device->device_id,
                'employee' => $user->employee_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, array{employeeNo: string, fingerId: int, template: string, format: string}>
     */
    private function collectFingerprints(array $data): array
    {
        $records = [];

        $candidates = $data['FingerPrintUpload']['MatchList']
            ?? $data['FingerPrintCfg']
            ?? $data['MatchList']
            ?? $data;

        if (! is_array($candidates)) {
            return [];
        }

        if (isset($candidates['employeeNo'])) {
            $candidates = [$candidates];
        }

        foreach ($candidates as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }

            $employeeNo = $this->stringValue($candidate, ['employeeNo', 'employeeNoString']);
            $template = $this->stringValue($candidate, ['fingerData', 'fingerPrintData', 'template']);

            if ($employeeNo === '' || $template === '') {
                continue;
            }

            $records[] = [
                'employeeNo' => $employeeNo,
                'fingerId' => (int) ($candidate['fingerPrintID'] ?? $candidate['fingerID'] ?? 1),
                'template' => $template,
                'format' => (string) ($candidate['fingerType'] ?? 'normalFP'),
            ];
        }

        return $records;
    }

    /**
     * @param  array<string, mixed>  $userInfo
     */
    private function isDisabled(array $userInfo): bool
    {
        $valid = $userInfo['Valid'] ?? $userInfo['valid'] ?? null;
        if (is_array($valid) && array_key_exists('enable', $valid)) {
            return ! (bool) $valid['enable'];
        }

        return false;
    }

    private function resolveEmployeeId(string $employeeNo, ?int $fallback): ?int
    {
        $employeeNo = trim($employeeNo);

        if ($employeeNo === '') {
            return $fallback;
        }

        if (ctype_digit($employeeNo)) {
            $id = (int) $employeeNo;

            return $id > 0 ? $id : $fallback;
        }

        $id = ErpEmployee::query()->where('emp_id', $employeeNo)->value('erp_employee_id');

        return is_numeric($id) ? (int) $id : $fallback;
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  list<string>  $keys
     */
    private function stringValue(array $source, array $keys): string
    {
        foreach ($keys as $key) {
            if (isset($source[$key]) && is_scalar($source[$key])) {
                return trim((string) $source[$key]);
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  list<string>  $keys
     */
    private function value(array $source, array $keys, mixed $default = null): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $source) && $source[$key] !== null) {
                return $source[$key];
            }
        }

        return $default;
    }
}
