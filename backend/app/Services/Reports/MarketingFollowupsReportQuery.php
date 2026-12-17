<?php

namespace App\Services\Reports;

use App\Models\Marketing\MktFollowup;
use App\Models\Marketing\MktParty;
use App\Services\Erp\ErpLocalMasterDataReader;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class MarketingFollowupsReportQuery
{
    public function __construct(private ErpLocalMasterDataReader $localMaster) {}

    /**
     * @param  array{
     *     date_from?: string,
     *     date_to?: string,
     *     employee_id?: int,
     *     party_id?: int,
     *     status?: string,
     *     priority?: string,
     *     q?: string,
     *     max_rows?: int
     * }  $filters
     * @return array{
     *     kpis: array<string, int>,
     *     rows: Collection<int, array<string, mixed>>,
     *     parties: Collection<int, array{id: int, name: string}>,
     *     priorities: Collection<int, string>,
     *     statuses: Collection<int, string>,
     *     total_matched: int
     * }
     */
    public function build(array $filters): array
    {
        $query = $this->filteredQuery($filters);
        $maxRows = $this->maxRows($filters);

        $followups = (clone $query)
            ->with(['party:id,name,party_type', 'attachments'])
            ->orderByDesc('due_date')
            ->orderByDesc('id')
            ->limit($maxRows)
            ->get();

        $pins = $followups->flatMap(fn (MktFollowup $followup) => [
            (int) ($followup->employee_id ?? 0),
            (int) ($followup->assigned_to_employee_id ?? 0),
        ])->filter()->unique()->values()->all();
        $profiles = $this->localMaster->profilesByPins($pins);

        $enriched = $followups->map(function (MktFollowup $followup) use ($profiles) {
            $pin = (int) ($followup->employee_id ?? 0);
            $employeeName = $pin > 0
                ? ($profiles[$pin]['name'] ?? "Employee #{$pin}")
                : '—';

            $assignedPin = (int) ($followup->assigned_to_employee_id ?? 0);
            $assignedName = $assignedPin > 0
                ? ($profiles[$assignedPin]['name'] ?? "Employee #{$assignedPin}")
                : '—';

            return [
                'id' => (int) $followup->id,
                'due_date' => optional($followup->due_date)?->format('Y-m-d') ?? '—',
                'title' => (string) ($followup->title ?? '—'),
                'party_name' => (string) ($followup->party?->name ?? '—'),
                'party_type' => (string) ($followup->party?->party_type ?? '—'),
                'employee_id' => $pin,
                'employee_name' => $employeeName,
                'assigned_name' => $assignedName,
                'priority' => (string) ($followup->priority ?? '—'),
                'status' => (string) ($followup->status ?? '—'),
                'description' => (string) ($followup->description ?? ''),
                'notes' => (string) ($followup->notes ?? ''),
                'completed_at' => optional($followup->completed_at)?->toDateTimeString(),
                'photos' => MarketingReportSupport::photos($followup->attachments),
            ];
        });

        $today = Carbon::today();
        $open = $enriched->filter(fn (array $row) => in_array($row['status'], ['open', 'in_progress'], true))->count();
        $completed = $enriched->where('status', 'completed')->count();
        $overdue = $followups->filter(function (MktFollowup $followup) use ($today) {
            return $followup->due_date !== null
                && $followup->due_date->lt($today)
                && ! in_array((string) $followup->status, ['completed', 'cancelled'], true);
        })->count();

        return [
            'kpis' => [
                'total' => $enriched->count(),
                'open' => $open,
                'completed' => $completed,
                'overdue' => $overdue,
            ],
            'rows' => $enriched,
            'parties' => MktParty::query()
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (MktParty $party) => [
                    'id' => (int) $party->id,
                    'name' => (string) $party->name,
                ]),
            'priorities' => $enriched->pluck('priority')->unique()->sort()->values(),
            'statuses' => $enriched->pluck('status')->unique()->sort()->values(),
            'total_matched' => $enriched->count(),
        ];
    }

    /**
     * @param  array{
     *     date_from?: string,
     *     date_to?: string,
     *     employee_id?: int,
     *     party_id?: int,
     *     status?: string,
     *     priority?: string,
     *     q?: string
     * }  $filters
     */
    private function filteredQuery(array $filters): Builder
    {
        $query = MktFollowup::query();

        $from = trim((string) ($filters['date_from'] ?? ''));
        if ($from !== '') {
            try {
                $query->whereDate('due_date', '>=', Carbon::parse($from)->toDateString());
            } catch (\Throwable) {
                // ignore invalid date
            }
        }

        $to = trim((string) ($filters['date_to'] ?? ''));
        if ($to !== '') {
            try {
                $query->whereDate('due_date', '<=', Carbon::parse($to)->toDateString());
            } catch (\Throwable) {
                // ignore invalid date
            }
        }

        $employeeId = (int) ($filters['employee_id'] ?? 0);
        if ($employeeId > 0) {
            $query->where('employee_id', $employeeId);
        }

        $partyId = (int) ($filters['party_id'] ?? 0);
        if ($partyId > 0) {
            $query->where('party_id', $partyId);
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        $priority = trim((string) ($filters['priority'] ?? ''));
        if ($priority !== '' && $priority !== 'all') {
            $query->where('priority', $priority);
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%'.$q.'%';
            $query->where(function (Builder $inner) use ($like) {
                $inner->where('title', 'like', $like)
                    ->orWhere('description', 'like', $like)
                    ->orWhere('notes', 'like', $like)
                    ->orWhereHas('party', fn (Builder $party) => $party->where('name', 'like', $like));
            });
        }

        return $query;
    }

    private function maxRows(array $filters): int
    {
        $maxRows = (int) ($filters['max_rows'] ?? 0);

        return $maxRows > 0 ? min($maxRows, 5000) : 5000;
    }
}