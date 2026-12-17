<?php

namespace App\Services\Reports;

use App\Models\Marketing\MktAttachment;
use App\Models\Marketing\MktFarmSurvey;
use App\Models\Marketing\MktFollowup;
use App\Models\Marketing\MktMarket;
use App\Models\Marketing\MktVisit;
use App\Services\Erp\ErpLocalMasterDataReader;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class MarketingFieldReportQuery
{
    public function __construct(private ErpLocalMasterDataReader $localMaster) {}

    /**
     * @param  array{
     *     date_from?: string,
     *     date_to?: string,
     *     market_id?: int,
     *     party_type?: string,
     *     employee_id?: int
     * }  $filters
     * @return array{
     *     kpis: array<string, int>,
     *     visits_over_time: array{labels: array<int, string>, values: array<int, int>},
     *     outcomes: array{labels: array<int, string>, values: array<int, int>},
     *     visits: Collection<int, array<string, mixed>>,
     *     followups: Collection<int, array<string, mixed>>,
     *     markets: Collection<int, array{id: int, name: string}>
     * }
     */
    public function build(array $filters): array
    {
        $from = $this->parseDate($filters['date_from'] ?? null) ?? Carbon::now()->subDays(13)->toDateString();
        $to = $this->parseDate($filters['date_to'] ?? null) ?? Carbon::now()->toDateString();

        $visitsQuery = $this->visitsQuery($filters, $from, $to);
        $visits = (clone $visitsQuery)
            ->with(['party:id,name,party_type', 'market:id,name'])
            ->orderByDesc('visit_date')
            ->orderByDesc('id')
            ->limit(300)
            ->get();

        $pins = $visits->pluck('employee_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $profiles = $this->localMaster->profilesByPins($pins);

        $enrichedVisits = $visits->map(function (MktVisit $visit) use ($profiles) {
            $pin = (int) $visit->employee_id;

            return [
                'id' => (int) $visit->id,
                'visit_no' => (string) ($visit->visit_no ?? ''),
                'visit_date' => optional($visit->visit_date)->toDateString(),
                'employee_id' => $pin,
                'employee_name' => $profiles[$pin]['name'] ?? "Employee #{$pin}",
                'party_name' => (string) ($visit->party?->name ?? '—'),
                'party_type' => (string) ($visit->party?->party_type ?? '—'),
                'market_name' => (string) ($visit->market?->name ?? '—'),
                'check_in_at' => optional($visit->check_in_at)?->format('Y-m-d H:i'),
                'check_out_at' => optional($visit->check_out_at)?->format('Y-m-d H:i'),
                'outcome' => (string) ($visit->outcome ?: $visit->result ?: '—'),
                'status' => (string) ($visit->status ?? '—'),
            ];
        });

        $visitIds = $visits->pluck('id')->all();

        $surveysCount = MktFarmSurvey::query()
            ->whereDate('survey_date', '>=', $from)
            ->whereDate('survey_date', '<=', $to)
            ->when((int) ($filters['employee_id'] ?? 0) > 0, fn (Builder $q) => $q->where('employee_id', (int) $filters['employee_id']))
            ->count();

        $followupsQuery = MktFollowup::query()
            ->with(['party:id,name'])
            ->where(function (Builder $query) use ($from, $to, $visitIds) {
                $query->whereBetween('due_date', [$from, $to]);
                if ($visitIds !== []) {
                    $query->orWhereIn('visit_id', $visitIds);
                }
            })
            ->when((int) ($filters['employee_id'] ?? 0) > 0, fn (Builder $q) => $q->where('employee_id', (int) $filters['employee_id']));

        $openFollowups = (clone $followupsQuery)
            ->whereIn('status', ['open', 'pending', 'in_progress'])
            ->orderBy('due_date')
            ->limit(100)
            ->get()
            ->map(fn (MktFollowup $row) => [
                'id' => (int) $row->id,
                'title' => (string) ($row->title ?? 'Follow-up'),
                'party_name' => (string) ($row->party?->name ?? '—'),
                'due_date' => optional($row->due_date)->toDateString() ?? '—',
                'priority' => (string) ($row->priority ?? 'medium'),
                'status' => (string) ($row->status ?? 'open'),
            ]);

        $attachmentsCount = MktAttachment::query()
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to)
            ->count();

        $checkedIn = (clone $visitsQuery)->whereNotNull('check_in_at')->count();
        $checkedOut = (clone $visitsQuery)->whereNotNull('check_out_at')->count();

        $daily = (clone $visitsQuery)
            ->selectRaw('DATE(visit_date) as day, count(*) as total')
            ->groupBy('day')
            ->orderBy('day')
            ->pluck('total', 'day')
            ->all();

        $outcomes = (clone $visitsQuery)
            ->selectRaw("coalesce(nullif(trim(coalesce(outcome, result)), ''), 'unspecified') as outcome_key, count(*) as total")
            ->groupBy('outcome_key')
            ->orderByDesc('total')
            ->pluck('total', 'outcome_key')
            ->all();

        $markets = MktMarket::query()
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (MktMarket $market) => [
                'id' => (int) $market->id,
                'name' => (string) $market->name,
            ]);

        return [
            'kpis' => [
                'visits' => (clone $visitsQuery)->count(),
                'check_ins' => $checkedIn,
                'check_outs' => $checkedOut,
                'surveys' => $surveysCount,
                'open_followups' => $openFollowups->count(),
                'attachments' => $attachmentsCount,
            ],
            'visits_over_time' => [
                'labels' => array_map('strval', array_keys($daily)),
                'values' => array_map('intval', array_values($daily)),
            ],
            'outcomes' => [
                'labels' => array_map('strval', array_keys($outcomes)),
                'values' => array_map('intval', array_values($outcomes)),
            ],
            'visits' => $enrichedVisits,
            'total_matched' => $enrichedVisits->count(),
            'followups' => $openFollowups,
            'markets' => $markets,
        ];
    }

    /**
     * @param  array{
     *     date_from?: string,
     *     date_to?: string,
     *     market_id?: int,
     *     party_type?: string,
     *     employee_id?: int
     * }  $filters
     */
    private function visitsQuery(array $filters, string $from, string $to): Builder
    {
        $query = MktVisit::query()
            ->whereDate('visit_date', '>=', $from)
            ->whereDate('visit_date', '<=', $to);

        $marketId = (int) ($filters['market_id'] ?? 0);
        if ($marketId > 0) {
            $query->where('market_id', $marketId);
        }

        $employeeId = (int) ($filters['employee_id'] ?? 0);
        if ($employeeId > 0) {
            $query->where('employee_id', $employeeId);
        }

        $partyType = trim((string) ($filters['party_type'] ?? ''));
        if ($partyType !== '' && $partyType !== 'all') {
            $query->whereHas('party', fn (Builder $partyQuery) => $partyQuery->where('party_type', $partyType));
        }

        return $query;
    }

    private function parseDate(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
