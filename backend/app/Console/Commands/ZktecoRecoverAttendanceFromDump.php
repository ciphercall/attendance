<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ZktecoRecoverAttendanceFromDump extends Command
{
    protected $signature = 'zkteco:recover-attendance-from-dump
        {--dump= : Absolute path to a PostgreSQL custom-format .dump}
        {--from= : Y-m-d lower bound (default: 30 days back)}
        {--to= : Y-m-d upper bound (default: today)}
        {--pin= : Comma-separated device PINs}
        {--pretend : Print recovery candidates without writing}
        {--force : Apply changes (required when not --pretend)}
        {--keep-scratch : Keep recovery_dump schema after run}';

    protected $description = 'Recover null requested_in_time/out_time on new_attendance_requests from a prior PostgreSQL dump';

    private const SCRATCH_SCHEMA = 'recovery_dump';
    private const LIVE_TABLE = 'public.new_attendance_requests';
    private const SCRATCH_TABLE = '"recovery_dump".new_attendance_requests';
    private const DUMP_MAGIC = 'PGDMP';

    /** @var array<string, mixed> */
    private array $stats = [
        'scanned' => 0,
        'eligible' => 0,
        'recovered_in' => 0,
        'recovered_out' => 0,
        'skipped_have_value' => 0,
        'skipped_holiday' => 0,
        'skipped_invalid_dump' => 0,
    ];

    public function handle(): int
    {
        Log::info('zkteco:recover-attendance-from-dump started', [
            'pretend' => $this->option('pretend'),
            'force' => $this->option('force'),
            'dump' => $this->option('dump'),
            'validate_time_format' => config('zkteco.recovery_from_dump.validate_time_format'),
        ]);

        if (! $this->option('pretend') && ! $this->option('force')) {
            $this->error('Refusing to write without --force. Use --pretend to preview.');

            return self::FAILURE;
        }

        $dumpPath = $this->resolveDumpPath();
        if ($dumpPath === null) {
            $this->error('Dump file not found.');
            Log::warning('zkteco:recover-attendance-from-dump dump file not found', [
                'path' => $this->option('dump') ?? config('zkteco.recovery_from_dump.dump_path'),
            ]);

            return self::FAILURE;
        }

        if (! $this->isPgCustomDump($dumpPath)) {
            $this->error('Dump file is not a PostgreSQL custom-format dump (missing PGDMP magic).');

            return self::FAILURE;
        }

        $timezone = (string) config('app.timezone');
        $today = Carbon::now($timezone)->toDateString();
        $from = $this->option('from')
            ? Carbon::parse((string) $this->option('from'), $timezone)->toDateString()
            : Carbon::now($timezone)->subDays(30)->toDateString();
        $to = $this->option('to')
            ? Carbon::parse((string) $this->option('to'), $timezone)->toDateString()
            : $today;

        $pins = $this->resolvePins();
        $pretend = (bool) $this->option('pretend');

        $scratchSchema = self::SCRATCH_SCHEMA;
        $createdScratch = false;

        try {
            $createdScratch = $this->createScratchSchema($scratchSchema);
            $this->restoreAttendanceTable($scratchSchema, $dumpPath);

            $rows = $this->fetchEligibleRows(self::SCRATCH_TABLE, $from, $to, $pins);
            $this->stats['scanned'] = count($rows);
            $this->info(sprintf(
                'Found %d candidate rows in %s..%s%s',
                $this->stats['scanned'],
                $from,
                $to,
                $pins === [] ? '' : ' (pin filter: '.implode(',', $pins).')'
            ));

            if ($this->stats['scanned'] === 0) {
                $this->line('Nothing to recover.');

                return self::SUCCESS;
            }

            $this->processRows($rows, $pretend);
        } finally {
            if ($createdScratch && ! $this->option('keep-scratch')) {
                $this->dropScratchSchema($scratchSchema);
            } elseif ($createdScratch) {
                $this->warn("Scratch schema kept for inspection: $scratchSchema");
            }
        }

        $mode = $pretend ? 'Pretend' : 'Applied';
        $summary = sprintf(
            '%s: scanned=%d eligible=%d recovered_in=%d recovered_out=%d skipped_have_value=%d skipped_holiday=%d skipped_invalid_dump=%d',
            $mode,
            $this->stats['scanned'],
            $this->stats['eligible'],
            $this->stats['recovered_in'],
            $this->stats['recovered_out'],
            $this->stats['skipped_have_value'],
            $this->stats['skipped_holiday'],
            $this->stats['skipped_invalid_dump']
        );
        $this->info($summary);

        Log::info('zkteco:recover-attendance-from-dump finished', array_merge($this->stats, [
            'pretend' => $pretend,
            'dump' => $dumpPath,
            'from' => $from,
            'to' => $to,
            'pins' => $pins,
        ]));

        return self::SUCCESS;
    }

    private function resolveDumpPath(): ?string
    {
        $path = $this->option('dump');
        if (! $path) {
            $path = (string) config('zkteco.recovery_from_dump.dump_path', 'storage/app/dumps/zkteco-latest.dump');
        }

        if ($path === '' || ! is_readable($path)) {
            return null;
        }

        return realpath($path) ?: $path;
    }

    private function isPgCustomDump(string $path): bool
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $magic = fread($handle, strlen(self::DUMP_MAGIC));
        fclose($handle);

        return $magic === self::DUMP_MAGIC;
    }

    private function createScratchSchema(string $schema): bool
    {
        DB::statement('DROP SCHEMA IF EXISTS "'.$schema.'" CASCADE');
        DB::statement('CREATE SCHEMA "'.$schema.'"');

        return true;
    }

    private function dropScratchSchema(string $schema): void
    {
        try {
            DB::statement('DROP SCHEMA IF EXISTS "'.$schema.'" CASCADE');
        } catch (Throwable $exception) {
            $this->warn('Drop scratch schema failed: '.$exception->getMessage());
        }
    }

    private function restoreAttendanceTable(string $schema, string $dumpPath): void
    {
        $dbName = (string) config('database.connections.pgsql.database');

        // 1. Render the archive's COPY block to a SQL script via pg_restore.
        $sql = tempnam(sys_get_temp_dir(), 'zkteco_recovery_');
        $cmd = sprintf(
            'pg_restore --no-owner --no-privileges --data-only --table=new_attendance_requests --file=%s %s 2>&1',
            escapeshellarg($sql),
            escapeshellarg($dumpPath)
        );
        exec($cmd, $output, $exitCode);
        if ($exitCode !== 0) {
            @unlink($sql);
            $this->warn('pg_restore data-only exit='.$exitCode.': '.implode(' | ', array_slice($output, -5)));

            return;
        }

        $raw = (string) file_get_contents($sql);
        @unlink($sql);

        // 2. Extract just the COPY block for new_attendance_requests. The block is
        // `COPY ... FROM stdin;\n<rows>\n\.` followed by other statements.
        $block = $this->extractCopyBlock($raw, 'public.new_attendance_requests');
        if ($block === null) {
            $this->warn('Did not find a COPY block for public.new_attendance_requests in pg_restore output.');

            return;
        }

        [$columns, $rows] = $block;

        // 3. Recreate the recovery_dump schema and its staging table, then load
        // the COPY data via PDO's pg_copy_from.
        DB::statement('DROP SCHEMA IF EXISTS "'.$schema.'" CASCADE');
        DB::statement('CREATE SCHEMA "'.$schema.'"');
        DB::statement('CREATE TABLE "'.$schema.'".new_attendance_requests (LIKE public.new_attendance_requests INCLUDING ALL EXCLUDING INDEXES)');
        DB::statement('ALTER TABLE "'.$schema.'".new_attendance_requests ADD CONSTRAINT __nar_pkey PRIMARY KEY (id)');

        // Commit + reopen so subsequent SELECTs observe the freshly created
        // schema catalog. PDO can cache metadata across the same session.
        DB::connection('pgsql')->commit();
        DB::purge('pgsql');
        DB::connection('pgsql')->reconnect();

        $pdo = DB::connection('pgsql')->getPdo();
        $quotedTable = '"'.$schema.'".new_attendance_requests';

        $columnsString = implode(',', array_map(static fn ($c) => '"'.$c.'"', $columns));
        $copyOk = $pdo->pgsqlCopyFromArray($quotedTable, $rows, "\t", '\\\\N', $columnsString);

        // Commit the COPY rows so the SELECT after this can observe them in
        // this same PHP process when running under `--pretend` rows queries.
        DB::connection('pgsql')->commit();

        if ($copyOk === false) {
            $this->warn('pg_copy_from_array to '.$quotedTable.' failed.');

            return;
        }

        $this->info(sprintf('Loaded %d dump rows into %s.', count($rows), $quotedTable));
    }

    /**
     * @return array{0: list<string>, 1: list<string>}|null
     */
    private function extractCopyBlock(string $sql, string $tableName): ?array
    {
        $pattern = '/COPY\s+'.preg_quote($tableName, '/').'\s*\(([^)]+)\)\s*FROM\s+stdin;\\n(.*?)\\n\\\\\\./s';
        if (! preg_match($pattern, $sql, $matches)) {
            return null;
        }

        $columns = array_map(static function (string $c): string {
            $c = trim($c);

            return trim($c, '"');
        }, preg_split('/\\s*,\\s*/', $matches[1]));

        $rows = preg_split('/\\n/', $matches[2]);
        $rows = array_values(array_filter($rows, static fn ($r) => $r !== '' && $r !== false));

        return [$columns, $rows];
    }

    /**
     * @return list<array{
     *     id: int,
     *     employee_id: int,
     *     request_date: string,
     *     workflow_stage: string|null,
     *     live_in: string|null,
     *     live_out: string|null,
     *     dump_in: string|null,
     *     dump_out: string|null
     * }>
     */
    private function fetchEligibleRows(string $scratchTable, string $from, string $to, array $pins): array
    {
        $params = [$from, $to];
        $pinClause = '';
        if ($pins !== []) {
            $placeholders = implode(',', array_fill(0, count($pins), '?'));
            $pinClause = "AND live.employee_id IN ($placeholders)";
            $params = array_merge($params, $pins);
        }

        $sql = "
            SELECT live.id,
                   live.employee_id,
                   live.request_date::text AS request_date,
                   live.workflow_stage,
                   live.requested_in_time::text AS live_in,
                   live.requested_out_time::text AS live_out,
                   dump.requested_in_time::text AS dump_in,
                   dump.requested_out_time::text AS dump_out
            FROM ".self::LIVE_TABLE." live
            JOIN $scratchTable dump
              ON dump.employee_id = live.employee_id
             AND dump.request_date = live.request_date
            WHERE live.device_type IN ('zkteco', 'mixed')
              AND live.request_date BETWEEN ? AND ?
              AND (live.requested_in_time IS NULL OR live.requested_out_time IS NULL)
              $pinClause
        ";

        return array_map(function (object $row): array {
            return [
                'id' => (int) $row->id,
                'employee_id' => (int) $row->employee_id,
                'request_date' => (string) $row->request_date,
                'workflow_stage' => $row->workflow_stage !== null ? (string) $row->workflow_stage : null,
                'live_in' => $this->normalizeTime($row->live_in),
                'live_out' => $this->normalizeTime($row->live_out),
                'dump_in' => $this->normalizeTime($row->dump_in),
                'dump_out' => $this->normalizeTime($row->dump_out),
            ];
        }, DB::select($sql, $params));
    }

    private function normalizeTime(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }
        try {
            return Carbon::parse($trimmed)->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  list<array{id: int, employee_id: int, request_date: string, workflow_stage: string|null, live_in: string|null, live_out: string|null, dump_in: string|null, dump_out: string|null}>  $rows
     */
    private function processRows(array $rows, bool $pretend): void
    {
        foreach ($rows as $row) {
            if (in_array(strtolower(trim((string) ($row['workflow_stage'] ?? ''))), ['holiday', 'leave'], true)) {
                $this->stats['skipped_holiday']++;

                continue;
            }

            $hasDumpIn = $row['dump_in'] !== null;
            $hasDumpOut = $row['dump_out'] !== null;
            if (! $hasDumpIn && ! $hasDumpOut) {
                continue;
            }

            // Safety check: validate dump time format and chronology
            if ($hasDumpIn && !$this->isValidTimeFormat($row['dump_in'])) {
                $this->stats['skipped_invalid_dump']++;
                $this->line(sprintf(
                    '[reject] pin=%d date=%s invalid dump_in format (%s)',
                    $row['employee_id'],
                    $row['request_date'],
                    $row['dump_in']
                ));
                continue;
            }

            if ($hasDumpOut && !$this->isValidTimeFormat($row['dump_out'])) {
                $this->stats['skipped_invalid_dump']++;
                $this->line(sprintf(
                    '[reject] pin=%d date=%s invalid dump_out format (%s)',
                    $row['employee_id'],
                    $row['request_date'],
                    $row['dump_out']
                ));
                continue;
            }

            if ($hasDumpIn && $hasDumpOut && strcmp($row['dump_in'], $row['dump_out']) >= 0) {
                $this->stats['skipped_invalid_dump']++;
                $this->line(sprintf(
                    '[reject] pin=%d date=%s dump_in>=dump_out (%s / %s)',
                    $row['employee_id'],
                    $row['request_date'],
                    $row['dump_in'] ?? 'null',
                    $row['dump_out'] ?? 'null'
                ));

                continue;
            }

            $this->stats['eligible']++;
            $newIn = $row['live_in'];
            $newOut = $row['live_out'];

            // Safety check: only recover if live value is null or invalid
            if ($newIn === null && $hasDumpIn) {
                $newIn = $row['dump_in'];
            }
            if ($newOut === null && $hasDumpOut) {
                $newOut = $row['dump_out'];
            }
            if ($newOut !== null && $newIn !== null && strcmp($newOut, $newIn) <= 0) {
                $newOut = null;
            }

            $changes = [];
            if ($newIn !== $row['live_in']) {
                $changes['requested_in_time'] = $newIn;
            }
            if ($newOut !== $row['live_out']) {
                $changes['requested_out_time'] = $newOut;
            }

            if ($changes === []) {
                $this->stats['skipped_have_value']++;

                continue;
            }

            $this->line(sprintf(
                '%s request #%d pin=%d date=%s live=(%s,%s) -> (%s,%s)',
                $pretend ? '[pretend]' : '[apply]',
                $row['id'],
                $row['employee_id'],
                $row['request_date'],
                $row['live_in'] ?? 'null',
                $row['live_out'] ?? 'null',
                $newIn ?? 'null',
                $newOut ?? 'null'
            ));

            if ($pretend) {
                if (array_key_exists('requested_in_time', $changes)) {
                    $this->stats['recovered_in']++;
                }
                if (array_key_exists('requested_out_time', $changes)) {
                    $this->stats['recovered_out']++;
                }

                continue;
            }

            DB::transaction(function () use ($row, $changes): void {
                $update = [];
                $bindings = [];
                foreach ($changes as $column => $value) {
                    $update[] = "$column = ?";
                    $bindings[] = $value;
                }
                $update[] = 'updated_at = NOW()';
                $bindings[] = $row['id'];

                $sql = 'UPDATE '.self::LIVE_TABLE.' SET '.implode(', ', $update).' WHERE id = ?';
                $count = DB::update($sql, $bindings);

                if ($count === 0) {
                    Log::warning('zkteco:recover-attendance-from-dump no-op update', [
                        'id' => $row['id'],
                        'changes' => array_keys($changes),
                    ]);
                } else {
                    Log::info('zkteco:recover-attendance-from-dump applied changes', [
                        'id' => $row['id'],
                        'employee_id' => $row['employee_id'],
                        'request_date' => $row['request_date'],
                        'changes' => $changes,
                    ]);
                }
            });

            if (array_key_exists('requested_in_time', $changes)) {
                $this->stats['recovered_in']++;
            }
            if (array_key_exists('requested_out_time', $changes)) {
                $this->stats['recovered_out']++;
            }
        }
    }

    /**
     * @return list<int>
     */
    private function resolvePins(): array
    {
        $raw = (string) ($this->option('pin') ?? '');
        if ($raw === '') {
            return [];
        }

        return collect(preg_split('/[,\s]+/', $raw, -1, PREG_SPLIT_NO_EMPTY))
            ->map(fn ($value) => (int) $value)
            ->filter(fn (int $pin) => $pin > 0)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Validate that a time string is in proper datetime format (Y-m-d H:i:s or ISO format)
     */
    private function isValidTimeFormat(?string $time): bool
    {
        if (! (bool) config('zkteco.recovery_from_dump.validate_time_format', true)) {
            // Skip validation if disabled in config
            return $time !== null && trim($time) !== '';
        }

        if ($time === null || trim($time) === '') {
            return false;
        }

        // Try parsing as datetime
        try {
            $parsed = Carbon::parse($time);
            // Check if it's a reasonable date using config ranges
            $minYear = (int) config('zkteco.recovery_from_dump.min_year', 2000);
            $maxYear = (int) config('zkteco.recovery_from_dump.max_year', 2100);
            $year = $parsed->year;
            if ($year < $minYear || $year > $maxYear) {
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
